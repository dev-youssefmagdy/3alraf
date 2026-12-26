<?php

namespace App\Jobs;

use App\Models\Setting;
use App\Models\SupportConversation;
use App\Models\SupportMessage;
use App\Services\Support\SupportAgent;
use App\Services\Support\SupportInbox;
use App\Services\Support\SupportReplies;
use App\Services\Support\SupportSettings;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * The automatic turn on one conversation. One job per conversation at a time (lock), one try, and it does nothing when the latest customer
 * message already has an answer or a draft, so a customer never gets two replies to one message. A person owning the conversation
 * (ai_paused), or writing to the customer in Messenger itself, always wins: the job stops.
 *
 * Mode of the channel (Support → Settings): auto = send, suggest = keep the draft for a person to approve, manual = no automatic reply.
 * Whatever the mode, an AI answer the rules reject (SupportAgent::check) becomes a draft and the conversation goes to a person. A template is
 * always sent in auto mode, also the one that says that a person will follow.
 */
class SupportReplyJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 120;

    /** @param  ?int  $messageId  the customer message this turn waited for; a newer one has a turn of its own that answers both */
    public function __construct(public int $conversationId, public ?int $messageId = null) {}

    public function handle(SupportAgent $agent, SupportInbox $inbox): void
    {
        Setting::flush();   // a worker lives for an hour and keeps the settings it read first, also "off"
        $lock = Cache::lock('support:conversation:'.$this->conversationId, 150);
        if (! $lock->get()) {
            self::dispatch($this->conversationId, $this->messageId)->delay(30);   // the running turn may have read the thread before this message

            return;
        }
        try {
            $c = SupportConversation::find($this->conversationId);
            if (! $c) {
                return;
            }
            $inbox->resolveName($c);
            $s = SupportSettings::all();
            $mode = $s['modes'][$c->channel()] ?? 'manual';
            $lastIn = $c->messages()->where('direction', 'in')->max('id');
            if (! $s['enabled'] || $mode === 'manual' || $c->ai_paused || $c->status === 'closed' || ! $lastIn || ($this->messageId && $lastIn > $this->messageId)
                || $c->messages()->where('direction', 'out')->where('id', '>', $lastIn)->whereIn('status', ['sent', 'suggested'])->whereNull('meta->comment')->exists()
                || $c->messages()->where('author', 'human')->where('direction', 'out')->whereNull('sent_by')->where('created_at', '>', now()->subHours(SupportReplies::REPEAT_HOURS))->exists()) {
                return;
            }
            try {
                $r = $agent->decide($c, $mode === 'auto');
            } catch (Throwable $e) {
                $this->handover($c, 'ai_unavailable', mb_substr($e->getMessage(), 0, 300));

                return;
            }
            if ($mode === 'auto' && $r['reply'] !== '' && $c->platform === 'tiktok') {
                $sent = SupportMessage::query()->where(['platform' => 'tiktok', 'direction' => 'out', 'author' => 'ai', 'status' => 'sent']);
                if ((clone $sent)->where('created_at', '>', now()->subHour())->count() >= config('support.tiktok.per_hour') || (clone $sent)->where('created_at', '>', now()->subDay())->count() >= config('support.tiktok.per_day')) {
                    [$mode, $r['needs_human'], $r['rule']] = ['suggest', true, 'limit'];   // the rest waits in the inbox for a person
                } elseif ((clone $sent)->where('created_at', '>', now()->subSeconds((int) config('support.tiktok.pause_seconds')))->exists()) {
                    self::dispatch($this->conversationId, $this->messageId)->delay(random_int(60, 240));

                    return;
                }
            }
            $c->update(['intent' => $r['intent'], 'confidence' => $r['confidence']]);
            $meta = array_intersect_key($r, array_flip(['intent', 'confidence', 'reason', 'provider', 'tokens', 'rule', 'templates', 'target', 'link']));
            if ($r['intent'] === 'spam' && ! $r['needs_human']) {
                $c->update(['status' => 'closed', 'unread' => 0]);
                $c->messages()->create(['platform' => $c->platform, 'direction' => 'note', 'author' => 'ai', 'body' => 'spam', 'status' => 'received', 'meta' => $meta]);

                return;
            }
            $c->messages()->where('status', 'suggested')->update(['status' => 'discarded']);   // an older draft answered an older message
            if ($r['reply'] !== '' && ($mode === 'suggest' || ($r['needs_human'] && $r['provider'] !== 'template'))) {
                $c->messages()->create(['platform' => $c->platform, 'direction' => 'out', 'author' => 'ai', 'body' => $r['reply'], 'status' => 'suggested', 'meta' => $meta]);
            } elseif ($r['reply'] !== '') {
                $sent = $inbox->reply($c, $r['reply'], 'ai', null, null, $meta);
                if ($sent->status === 'failed') {
                    $this->handover($c, 'send_failed', (string) $sent->error);

                    return;
                }
            }
            if ($r['needs_human']) {
                $this->handover($c, $r['rule'] ?? 'ai_asked', $r['reason']);
            }
        } finally {
            $lock->release();
        }
    }

    private function handover(SupportConversation $c, string $rule, string $reason): void
    {
        $c->update(['status' => 'human', 'ai_paused' => true]);
        $c->messages()->create(['platform' => $c->platform, 'direction' => 'note', 'author' => 'ai', 'body' => $reason !== '' ? $reason : $rule, 'status' => 'received', 'meta' => ['rule' => $rule]]);
    }
}
