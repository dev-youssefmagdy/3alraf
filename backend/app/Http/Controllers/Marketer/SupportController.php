<?php

namespace App\Http\Controllers\Marketer;

use App\Http\Controllers\Controller;
use App\Jobs\SupportReplyJob;
use App\Models\Language;
use App\Models\Marketer;
use App\Models\SocialPost;
use App\Models\SupportConversation;
use App\Models\SupportMessage;
use App\Services\Llm\FreeLlmClient;
use App\Services\Social\SocialException;
use App\Services\Support\SupportCatalog;
use App\Services\Support\SupportInbox;
use App\Services\Support\SupportReplies;
use App\Services\Support\SupportSettings;
use App\Services\Support\TiktokComments;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Customer support → Inbox (every Facebook / Instagram message and comment, the drafts, human takeover) and → Settings (webhook, AI key,
 * reply mode per channel, reply templates with a "try it" box, brand voice, knowledge base). Perms: support.view (read), support.reply (answer, take over, assign, notes),
 * support.manage (settings).
 */
class SupportController extends Controller
{
    public function __construct(private SupportInbox $inbox) {}

    public function inbox(Request $r)
    {
        $f = $r->validate(['platform' => ['nullable', Rule::in(['facebook', 'instagram', 'tiktok'])], 'kind' => ['nullable', Rule::in(['dm', 'comment'])],
            'status' => ['nullable', Rule::in(['open', 'human', 'closed', 'mine'])], 'q' => ['nullable', 'string', 'max:100'], 'c' => ['nullable', 'integer']]);
        $me = $r->user('marketer');
        $list = SupportConversation::query()->with('assignee:id,name')
            ->when($f['platform'] ?? null, fn ($q, $v) => $q->where('platform', $v))
            ->when($f['kind'] ?? null, fn ($q, $v) => $q->where('kind', $v))
            ->when($f['status'] ?? null, fn ($q, $v) => $v === 'mine' ? $q->where('assigned_to', $me->id) : $q->where('status', $v))
            ->when(trim((string) ($f['q'] ?? '')), function ($q, $v) {
                $like = '%'.addcslashes($v, '%_\\').'%';
                $q->where(fn ($w) => $w->where('customer_name', 'like', $like)->orWhereHas('messages', fn ($m) => $m->where('body', 'like', $like)));
            })
            ->orderByDesc('last_message_at')->paginate(30)->withQueryString();
        $current = isset($f['c']) ? SupportConversation::with(['messages' => fn ($q) => $q->with('sender:id,name')->orderBy('id'), 'assignee:id,name'])->find($f['c']) : null;
        if ($current && $current->unread) {
            $current->update(['unread' => 0]);
        }
        $today = SupportMessage::query()->where('created_at', '>=', now()->startOfDay());

        return view('marketer.support.inbox', ['list' => $list, 'current' => $current, 'filters' => $f, 'settings' => SupportSettings::all(),
            'team' => Marketer::query()->where('is_active', true)->orderBy('name')->pluck('name', 'id'),
            'stats' => ['incoming' => (clone $today)->where('direction', 'in')->count(), 'ai' => (clone $today)->where(['direction' => 'out', 'author' => 'ai', 'status' => 'sent'])->count(),
                'human' => SupportConversation::where('status', 'human')->count(), 'drafts' => SupportMessage::where('status', 'suggested')->count()]]);
    }

    /** A person answers: the conversation becomes theirs and the AI stops until it is released. */
    public function reply(Request $r, int $id): JsonResponse
    {
        $v = $r->validate(['text' => ['required', 'string', 'max:2000']]);
        $c = SupportConversation::findOrFail($id);
        $c->messages()->where('status', 'suggested')->update(['status' => 'discarded']);
        $this->own($c, $r);

        return $this->sent($this->inbox->reply($c, trim($v['text']), 'human', $r->user('marketer')->id));
    }

    /** Sends the AI draft (optionally edited). The AI keeps the conversation unless the rules had already handed it over. */
    public function approve(Request $r, int $messageId): JsonResponse
    {
        $v = $r->validate(['text' => ['nullable', 'string', 'max:2000']]);
        $m = SupportMessage::where('status', 'suggested')->findOrFail($messageId);

        return $this->sent($this->inbox->reply($m->conversation, trim((string) ($v['text'] ?? '')) ?: $m->body, 'ai', $r->user('marketer')->id, $m));
    }

    public function discard(int $messageId): JsonResponse
    {
        SupportMessage::where('status', 'suggested')->findOrFail($messageId)->update(['status' => 'discarded']);

        return $this->done(__('support.done.discarded'));
    }

    public function takeover(Request $r, int $id): JsonResponse
    {
        $this->own(SupportConversation::findOrFail($id), $r);

        return $this->done(__('support.done.takeover'));
    }

    /** Back to the AI: it answers the waiting customer message (if any) right away. */
    public function release(int $id): JsonResponse
    {
        SupportConversation::findOrFail($id)->update(['status' => 'open', 'ai_paused' => false]);
        SupportReplyJob::dispatch($id);

        return $this->done(__('support.done.released'));
    }

    public function close(int $id): JsonResponse
    {
        $c = SupportConversation::findOrFail($id);
        $c->messages()->where('status', 'suggested')->update(['status' => 'discarded']);
        $c->update(['status' => 'closed', 'unread' => 0]);

        return $this->done(__('support.done.closed'));
    }

    public function assign(Request $r, int $id): JsonResponse
    {
        $v = $r->validate(['marketer_id' => ['nullable', Rule::exists('marketers', 'id')->where('is_active', true)]]);
        SupportConversation::findOrFail($id)->update(['assigned_to' => $v['marketer_id'] ?? null] + (($v['marketer_id'] ?? null) ? ['status' => 'human', 'ai_paused' => true] : []));

        return $this->done(__('support.done.assigned'));
    }

    public function note(Request $r, int $id): JsonResponse
    {
        $v = $r->validate(['note' => ['required', 'string', 'max:2000']]);
        $c = SupportConversation::findOrFail($id);
        $c->messages()->create(['platform' => $c->platform, 'direction' => 'note', 'author' => 'human', 'body' => trim($v['note']), 'status' => 'received', 'sent_by' => $r->user('marketer')->id]);

        return $this->done(__('support.done.noted'));
    }

    public function settings(SupportReplies $replies)
    {
        return view('marketer.support.settings', ['s' => SupportSettings::all(), 'verifyToken' => SupportSettings::verifyToken(), 'tiktok' => TiktokComments::state(), 'webhook' => route('webhooks.meta'),
            'freellm' => app(FreeLlmClient::class)->configured(), 'templates' => $replies->templates(), 'languages' => Language::query()->whereIn('code', ['ar', 'en'])->orderBy('code')->get(),
            'posts' => SocialPost::query()->with('suggestion:id,title')->where('platform', 'facebook')->whereNotNull('external_id')->latest('id')->limit(100)->get()
                ->mapWithKeys(fn (SocialPost $p) => [$p->id => ($p->published_at ?? $p->scheduled_at)?->format('m-d').' · '.($p->suggestion->title ?? $p->external_id)])->all()]);
    }

    public function saveSettings(Request $r): JsonResponse
    {
        $v = $r->validate(['enabled' => ['required', 'boolean'], 'app_secret' => ['nullable', 'string', 'min:16', 'max:200'], 'claude_key' => ['nullable', 'string', 'min:20', 'max:300'], 'openai_key' => ['nullable', 'string', 'min:20', 'max:300'],
            'provider' => ['required', Rule::in(SupportSettings::PROVIDERS)], 'openai_model' => ['nullable', 'string', 'max:80', 'regex:/^[\w.:-]+$/'],
            'min_confidence' => ['required', 'integer', 'between:50,100'], 'voice' => ['nullable', 'string', 'max:2000'], 'knowledge' => ['nullable', 'string', 'max:20000'],
            'modes' => ['required', 'array'], 'modes.*' => [Rule::in(SupportSettings::MODES)], 'tiktok_bio' => ['boolean'],
            'templates' => ['array:'.implode(',', array_keys(SupportReplies::TEMPLATES['private'] + SupportReplies::TEMPLATES['public']))], 'templates.*' => ['array:ar,en'], 'templates.*.*' => ['nullable', 'string', 'max:1000']]);
        // secrets are write-only: an empty field keeps the stored value
        SupportSettings::save(['enabled' => (bool) $v['enabled'], 'provider' => $v['provider'], 'openai_model' => (string) ($v['openai_model'] ?? ''), 'min_confidence' => (int) $v['min_confidence'], 'voice' => (string) ($v['voice'] ?? ''), 'knowledge' => (string) ($v['knowledge'] ?? ''),
            'modes' => array_intersect_key($v['modes'], array_flip(SupportSettings::CHANNELS)), 'tiktok_bio' => (bool) ($v['tiktok_bio'] ?? SupportSettings::get('tiktok_bio')), 'templates' => isset($v['templates']) ? $this->changedTemplates($v['templates']) : SupportSettings::get('templates')]
            + array_filter(['app_secret' => trim((string) ($v['app_secret'] ?? '')), 'claude_key' => trim((string) ($v['claude_key'] ?? '')), 'openai_key' => trim((string) ($v['openai_key'] ?? ''))]));

        return $this->ok(__('support.done.saved'), route('marketer.support.settings'));
    }

    /** "Try it": which templates and link a message would get. Nothing is sent or stored. */
    public function try(Request $r, SupportReplies $replies): JsonResponse
    {
        $v = $r->validate(['message' => ['required', 'string', 'max:1000'], 'kind' => ['required', Rule::in(['dm', 'comment', 'tiktok'])], 'post' => ['nullable', 'integer', Rule::exists('social_posts', 'id')]]);
        $post = isset($v['post']) ? SocialPost::find($v['post']) : null;
        $tiktok = $v['kind'] === 'tiktok';
        $refs = $tiktok && $post && ($target = app(SupportCatalog::class)->ofSuggestion($post)) ? ['links' => app(SupportCatalog::class)->url($target, 'ar')] : ['posts' => array_filter([$post?->external_id])];
        $a = $replies->decide($tiktok ? 'tiktok' : 'facebook', $tiktok ? 'comment' : $v['kind'], $v['message'], $refs);
        $private = $v['kind'] === 'dm' || str_contains($a['reply'], '://');
        $lang = preg_match('/\p{Arabic}/u', $a['reply']) ? 'ar' : 'en';

        return $this->ok('', null, ['templates' => array_map(fn ($key) => __('support.tpl.'.$key.'.0'), $a['templates']), 'rule' => $a['rule'] ? __('support.rule.'.$a['rule']) : null, 'link' => $a['link'],
            'private' => $private ? $a['reply'] : '', 'public' => match (true) {
                $v['kind'] === 'dm' => '',
                $private => $replies->text('comment_sent', $lang),
                default => $a['reply']
            }, 'silent' => $a['reply'] === '']);
    }

    public function subscribe(): JsonResponse
    {
        try {
            $this->inbox->subscribePage();
        } catch (SocialException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        return $this->done(__('support.done.subscribed'));
    }

    /** To TikTok's own consent page; the owner signs in there. */
    public function connectTiktok(Request $r, TiktokComments $tiktok): JsonResponse
    {
        $r->session()->put('support_tiktok', $s = ['state' => Str::random(40), 'verifier' => Str::random(64)]);
        try {
            return $this->ok(null, $tiktok->authorizeUrl(route('marketer.support.settings.tiktok.callback'), $s['state'], $s['verifier']));
        } catch (SocialException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function tiktokCallback(Request $r, TiktokComments $tiktok)
    {
        $s = $r->session()->pull('support_tiktok');
        $back = redirect()->route('marketer.support.settings');
        if (! $s || ! $r->filled('code') || ! hash_equals($s['state'], (string) $r->input('state'))) {
            return $back->with('error', __('support.tiktok.errors.denied'));
        }
        try {
            $tiktok->connect((string) $r->input('code'), $s['verifier']);
        } catch (SocialException $e) {
            return $back->with('error', $e->getMessage());
        }

        return TiktokComments::state()['error'] ? $back->with('error', __('support.tiktok.errors.no_tools')) : $back->with('success', __('support.tiktok.connected'));
    }

    public function disconnectTiktok(TiktokComments $tiktok): JsonResponse
    {
        $tiktok->disconnect();

        return $this->done(__('support.tiktok.disconnected'));
    }

    /** Only the texts that differ from the default are stored; an empty field goes back to the default. */
    private function changedTemplates(array $templates): array
    {
        $changed = $errors = [];
        foreach ($templates as $key => $texts) {
            foreach ($texts as $lang => $text) {
                $text = trim(str_replace("\r\n", "\n", (string) $text));
                if ($text === '' || $text === trim(trans('support_replies.'.$key, [], $lang))) {
                    continue;
                }
                $changed[$key][$lang] = $text;
                if ($problem = SupportReplies::problem($key, $text)) {
                    $errors["templates.$key.$lang"] = __('support.tpl_errors.'.$problem);
                }
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return $changed;
    }

    private function own(SupportConversation $c, Request $r): void
    {
        $c->update(['status' => 'human', 'ai_paused' => true, 'assigned_to' => $c->assigned_to ?: $r->user('marketer')->id]);
    }

    private function sent(SupportMessage $m): JsonResponse
    {
        return $m->status === 'sent' ? $this->done(__('support.done.sent')) : response()->json(['success' => false, 'message' => $m->error ?: __('support.errors.send')], 422);
    }

    /** Success answer that reloads the page the action came from, so it shows the new state. */
    private function done(string $message): JsonResponse
    {
        return $this->ok($message, url()->previous());
    }
}
