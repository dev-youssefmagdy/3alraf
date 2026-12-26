<?php

namespace App\Services\Support;

use App\Jobs\SupportReplyJob;
use App\Models\SocialAccount;
use App\Models\SupportConversation;
use App\Models\SupportMessage;
use App\Services\Social\SocialConnections;
use App\Services\Social\SocialException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * The support inbox: turns Meta webhook payloads (and the TikTok comments of support:tiktok-comments) into conversations / messages (once: the unique platform message id drops redeliveries),
 * sends replies through the official Graph API with the tokens of Social → Accounts, and records every delivery.
 *
 * Platform rules enforced here: a DM is answered only inside 24 h of the customer's last message; a comment inside 7 days; a link never goes into
 * a comment (privately()).
 */
class SupportInbox
{
    /** Comes back in Facebook's echo of our own messages, so that what the team writes in Messenger itself can be told apart. */
    private const MARK = 'support';

    public function __construct(private SocialConnections $c, private SupportReplies $replies, private TiktokComments $tiktok) {}

    /** A Meta webhook body (object `page` or `instagram`). Returns how many new customer messages were stored. */
    public function ingest(array $payload): int
    {
        $platform = match ($payload['object'] ?? null) {
            'page' => 'facebook', 'instagram' => 'instagram', default => null
        };
        if (! $platform) {
            return 0;
        }
        $own = (string) SocialAccount::for($platform)->account_id;
        $n = 0;
        foreach ((array) ($payload['entry'] ?? []) as $entry) {
            foreach ((array) ($entry['messaging'] ?? []) as $e) {
                $m = $e['message'] ?? null;
                if (! is_array($m) || ! isset($m['mid'], $e['sender']['id'])) {
                    continue;   // delivery / read receipts, postbacks
                }
                if (($m['is_echo'] ?? false) || (string) $e['sender']['id'] === $own) {
                    $this->echoed($platform, $e);

                    continue;
                }
                $n += (int) $this->receive($platform, 'dm', (string) $e['sender']['id'], null, (string) $m['mid'], (string) ($m['text'] ?? ''), null, $e['timestamp'] ?? null, $this->refs($m, (array) ($e['referral'] ?? [])));
            }
            foreach ((array) ($entry['changes'] ?? []) as $ch) {
                $v = (array) ($ch['value'] ?? []);
                $refs = [];
                if ($platform === 'facebook' && ($ch['field'] ?? '') === 'feed' && ($v['item'] ?? '') === 'comment' && ($v['verb'] ?? '') === 'add' && isset($v['comment_id'], $v['from']['id'])) {
                    [$from, $name, $id, $text, $post, $ts] = [(string) $v['from']['id'], $v['from']['name'] ?? null, (string) $v['comment_id'], (string) ($v['message'] ?? ''), (string) ($v['post_id'] ?? ''), ($v['created_time'] ?? 0) * 1000];
                    preg_match_all('/\d{6,}/', (string) ($v['post']['permalink_url'] ?? ''), $ids);
                    $refs = array_filter(['posts' => array_values(array_filter([$v['photo_id'] ?? null, $v['video_id'] ?? null, ...$ids[0]])), 'files' => isset($v['photo']) || isset($v['video'])]);
                } elseif ($platform === 'instagram' && ($ch['field'] ?? '') === 'comments' && isset($v['id'], $v['from']['id'])) {
                    [$from, $name, $id, $text, $post, $ts] = [(string) $v['from']['id'], isset($v['from']['username']) ? '@'.$v['from']['username'] : null, (string) $v['id'], (string) ($v['text'] ?? ''), (string) ($v['media']['id'] ?? ''), null];
                } else {
                    continue;
                }
                if ($from !== $own) {
                    $n += (int) $this->receive($platform, 'comment', $from, $name, $id, $text, $post, $ts, $refs);
                }
            }
        }

        return $n;
    }

    /**
     * Stores one customer message; false when it was already stored (webhook redelivery). Queues the automatic reply, which waits a moment: people
     * write one question in several messages.
     *
     * @param  array{posts?: list<string>, links?: string, files?: bool}  $refs  what came with the text (SupportReplies::decide)
     */
    public function receive(string $platform, string $kind, string $customerId, ?string $name, string $externalId, string $text, ?string $postId, mixed $ms, array $refs = []): bool
    {
        $at = is_numeric($ms) && $ms > 0 ? Carbon::createFromTimestampMs((int) $ms) : now();
        $c = $this->thread($platform, $kind, $customerId, $postId, ['customer_name' => $name]);
        $text = trim($text) ?: ($refs['links'] ?? '') ?: '[attachment]';
        try {
            $message = $c->messages()->create(['platform' => $platform, 'external_id' => $externalId, 'direction' => 'in', 'author' => 'customer',
                'body' => mb_substr($text, 0, 5000), 'status' => 'received', 'meta' => $refs ?: null, 'created_at' => $at]);
        } catch (UniqueConstraintViolationException) {
            return false;
        }
        $latest = $c->last_customer_at?->gt($at) ? $c->last_customer_at : $at;   // a late delivery does not turn the reply window back
        $c->fill(['unread' => $c->unread + 1, 'last_customer_at' => $latest, 'last_message_at' => $latest, 'customer_name' => $c->customer_name ?: $name]);
        if ($c->status === 'closed') {
            $c->fill(['status' => 'open', 'ai_paused' => false]);
        }
        if ($text === '[attachment]') {
            $c->fill(['status' => 'human']);   // an image / voice note: only a person can look at it, the reply job says so
        }
        $c->save();
        SupportReplyJob::dispatch($c->id, $message->id)->delay((int) config('support.wait_seconds'))->afterCommit();

        return true;
    }

    /**
     * Sends $text to the customer and records it. $draft = the suggestion being approved (updated in place instead of a new row). For a comment, a text
     * with a link goes out as a private message (privately()), whoever wrote it.
     */
    public function reply(SupportConversation $c, string $text, string $author, ?int $by = null, ?SupportMessage $draft = null, array $meta = []): SupportMessage
    {
        $msg = $draft ?? new SupportMessage(['conversation_id' => $c->id, 'platform' => $c->platform, 'direction' => 'out', 'meta' => $meta]);
        $msg->fill(['author' => $author, 'body' => $text, 'sent_by' => $by]);
        try {
            if ($c->platform === 'tiktok' && preg_match('~https?://~i', $text)) {
                throw new SocialException(__('support.tiktok.errors.link'));
            }
            if ($c->kind === 'comment' && preg_match('~https?://~i', $text)) {
                $text = $this->privately($c, $msg);
            }
            $msg->fill(['external_id' => $text !== '' ? ($this->send($c, $text) ?: null) : null, 'status' => 'sent', 'error' => null]);
        } catch (Throwable $e) {
            // with the private message delivered the customer has the answer, only the public sentence is missing
            $msg->fill(['status' => ($msg->meta['private'] ?? '') === 'sent' ? 'sent' : 'failed', 'error' => mb_substr($e->getMessage(), 0, 1000)]);
        }
        $msg->save();
        $c->update(['last_message_at' => now()]);

        return $msg;
    }

    /** The platform call. Returns the platform id of the sent message / comment. */
    public function send(SupportConversation $c, string $text): string
    {
        if ($c->kind === 'dm') {
            if (! $c->last_customer_at || $c->last_customer_at->lt(now()->subHours((int) config('support.reply_window_hours')))) {
                throw new SocialException(__('support.errors.window'));
            }

            return (string) ($this->message($c, ['id' => $c->customer_id], $text, ['messaging_type' => 'RESPONSE'])['message_id'] ?? '');
        }
        if ($c->platform === 'tiktok') {
            return $this->tiktok->reply((string) $c->post_id, (string) $this->comment($c)->external_id, $text);
        }
        $r = $this->c->graph($this->comment($c)->external_id.($c->platform === 'instagram' ? '/replies' : '/comments'), ['message' => $this->fit($c, $text)], 'post', $this->token($c));

        return (string) ($r['id'] ?? '');
    }

    /**
     * Facebook counts the links in a Page's posts and comments (about 8 a month without a paid plan), so a comment never gets one: the text goes to
     * the commenter as a private message, once per comment, and the comment gets one sentence without a link. That sentence speaks of a message only
     * when there is one.
     *
     * @return string the public sentence, '' when this person has it already
     */
    private function privately(SupportConversation $c, SupportMessage $msg): string
    {
        [$text, $meta] = [$msg->body, (array) $msg->meta];
        $comment = $this->comment($c);
        try {
            $r = $this->message($c, ['comment_id' => $comment->external_id], $text);
            $meta['private'] = 'sent';
        } catch (Throwable $e) {
            $meta['private'] = mb_substr($e->getMessage(), 0, 300);
        }
        $sent = $meta['private'] === 'sent';
        if ($sent) {
            // the message is the beginning of a private thread: kept there, for the team and for what the customer answers to it
            $dm = $this->thread($c->platform, 'dm', (string) ($r['recipient_id'] ?? $c->customer_id), null, ['customer_name' => $c->customer_name, 'status' => 'closed']);
            $dm->messages()->create(['platform' => $c->platform, 'external_id' => $r['message_id'] ?? null, 'direction' => 'out', 'author' => $msg->author, 'body' => $text, 'status' => 'sent',
                'sent_by' => $msg->sent_by, 'meta' => array_intersect_key($meta, array_flip(['templates', 'target', 'link'])) + ['comment' => $comment->external_id]]);
            $dm->update(['last_message_at' => now()]);
        }
        $key = $sent ? 'comment_sent' : 'comment_site';
        $lang = preg_match('/\p{Arabic}/u', $text) ? 'ar' : 'en';
        $public = in_array($key, $this->replies->past($c)['templates'], true) ? '' : $this->replies->text($key, $lang, $meta['target']['name'][$lang] ?? '');
        if ($public !== '') {
            $meta['templates'] = [...($meta['templates'] ?? []), $key];
        }
        $msg->fill(['body' => $public ?: $text, 'meta' => $meta]);
        if (! $sent && $public === '') {
            throw new SocialException($meta['private']);   // nothing reached the customer
        }

        return $public;
    }

    /** What the team wrote in Messenger itself: it belongs to the thread, and the automatic replies stay quiet for a while after it (SupportReplyJob). */
    private function echoed(string $platform, array $e): void
    {
        $m = $e['message'];
        if ($platform !== 'facebook' || ($m['metadata'] ?? '') === self::MARK || ! isset($e['recipient']['id'])) {
            return;
        }
        $c = $this->thread($platform, 'dm', (string) $e['recipient']['id'], null, ['status' => 'closed']);
        try {
            $c->messages()->create(['platform' => $platform, 'external_id' => (string) $m['mid'], 'direction' => 'out', 'author' => 'human', 'body' => mb_substr(trim((string) ($m['text'] ?? '')) ?: '[attachment]', 0, 5000), 'status' => 'sent']);
        } catch (UniqueConstraintViolationException) {
            return;
        }
        $c->messages()->where('status', 'suggested')->update(['status' => 'discarded']);
        $c->fill(['unread' => 0, 'last_message_at' => now()]);
        if ($c->status === 'human' && ! $c->assigned_to) {
            $c->fill(['status' => 'open', 'ai_paused' => false]);   // the person it waited for has answered
        }
        $c->save();
    }

    /**
     * What a message carries besides its text: our posts (shared, or the one it was sent from), links, and files that only a person can look at.
     *
     * @return array{posts?: list<string>, links?: string, files?: true}
     */
    private function refs(array $m, array $referral): array
    {
        $referral = (array) ($m['referral'] ?? $referral);
        $posts = [$referral['ads_context_data']['post_id'] ?? null];
        $links = [];
        $files = false;
        foreach ((array) ($m['attachments'] ?? []) as $a) {
            $p = (array) ($a['payload'] ?? []);
            $type = (string) ($a['type'] ?? '');
            if (in_array($type, ['post', 'ig_post', 'reel', 'ig_reel', 'share', 'fallback'], true)) {
                $posts[] = $p['id'] ?? $p['reel_video_id'] ?? null;
                $links[] = $p['url'] ?? $a['url'] ?? null;
            } elseif ($type === 'sticker' || isset($p['sticker_id'])) {
                $links[] = '👍';   // most often Facebook's own Like
            } else {
                $files = $files || $type !== 'template';
            }
        }

        return array_filter(['posts' => array_values(array_map(strval(...), array_filter($posts))), 'links' => implode(' ', array_filter($links)), 'files' => $files]);
    }

    /** One conversation per DM thread, or per customer and post. */
    private function thread(string $platform, string $kind, string $customerId, ?string $postId, array $new = []): SupportConversation
    {
        return SupportConversation::query()->firstOrCreate(['thread_key' => implode(':', array_filter([$platform, $kind, $customerId, $kind === 'comment' ? $postId : null]))],
            $new + ['platform' => $platform, 'kind' => $kind, 'customer_id' => $customerId, 'post_id' => $postId ?: null]);
    }

    /** The comment a reply goes to: the customer's latest one, inside the platform's window. */
    private function comment(SupportConversation $c): SupportMessage
    {
        $comment = $c->messages()->where('direction', 'in')->latest('id')->first();
        if (! $comment || $comment->created_at->lt(now()->subDays((int) config('support.comment_window_days')))) {
            throw new SocialException(__('support.errors.window'));
        }

        return $comment;
    }

    private function message(SupportConversation $c, array $recipient, string $text, array $more = []): array
    {
        $message = ['text' => $this->fit($c, $text)] + ($c->platform === 'facebook' ? ['metadata' => self::MARK] : []);

        return $this->c->graph(SocialAccount::for('facebook')->account_id.'/messages', ['recipient' => json_encode($recipient), 'message' => json_encode($message, JSON_UNESCAPED_UNICODE)] + $more, 'post', $this->token($c));
    }

    private function fit(SupportConversation $c, string $text): string
    {
        return mb_substr($text, 0, $c->platform === 'instagram' ? 1000 : 2000);
    }

    /** The Page token also acts for the linked Instagram account. */
    private function token(SupportConversation $c): string
    {
        $fb = SocialAccount::for('facebook');
        if (! $fb->isConnected() || ($c->platform === 'instagram' && ! SocialAccount::for('instagram')->isConnected())) {
            throw new SocialException(__('marketing.social.errors.not_connected', ['platform' => $c->platform]));
        }

        return (string) $fb->credential('access_token');
    }

    /** The customer's display name for a DM thread (webhooks only carry the id). Best effort. */
    public function resolveName(SupportConversation $c): void
    {
        if ($c->customer_name || $c->kind !== 'dm') {
            return;
        }
        try {
            $u = $this->c->graph($c->customer_id, ['fields' => $c->platform === 'instagram' ? 'name,username' : 'name'], token: SocialAccount::for('facebook')->credential('access_token'));
            $c->update(['customer_name' => mb_substr((string) ($u['name'] ?? (isset($u['username']) ? '@'.$u['username'] : '')), 0, 190) ?: null]);
        } catch (Throwable) {
            // the id is shown instead
        }
    }

    /** Subscribes the connected Page to this app's webhooks (messages + comments). Instagram fields are switched on in the Meta app dashboard. */
    public function subscribePage(): void
    {
        $fb = SocialAccount::for('facebook');
        if (! $fb->isConnected()) {
            throw new SocialException(__('marketing.social.errors.not_connected', ['platform' => 'facebook']));
        }
        $this->c->graph($fb->account_id.'/subscribed_apps', ['subscribed_fields' => 'messages,messaging_postbacks,messaging_referrals,message_echoes,feed'], 'post', $fb->credential('access_token'));
    }
}
