<?php

namespace App\Jobs;

use App\Models\SupportConversation;
use App\Services\Support\SupportAgent;
use App\Services\Support\SupportInbox;
use App\Services\Support\SupportSettings;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * The AI's turn on one conversation. One job per conversation at a time (lock), one try, and it does nothing when the latest customer
 * message already has an answer or a draft, so a customer never gets two replies to one message. A person owning the conversation
 * (ai_paused) always wins: the job stops.
 *
 * Mode of the channel (Support → Settings): auto = send, suggest = keep the draft for a person to approve, manual = no AI.
 * Whatever the mode, an answer the rules reject (SupportAgent::check) becomes a draft and the conversation goes to a person.
 */
class SupportReplyJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 120;

    public function __construct(public int $conversationId) {}

    public function handle(SupportAgent $agent, SupportInbox $inbox): void
    {
        $lock = Cache::lock('support:conversation:'.$this->conversationId, 150);
        if (! $lock->get()) {
            return;   // the running job reads the newest messages itself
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
            if (! $s['enabled'] || $mode === 'manual' || $c->ai_paused || $c->status !== 'open' || ! $lastIn
                || $c->messages()->where('direction', 'out')->where('id', '>', $lastIn)->whereIn('status', ['sent', 'suggested'])->exists()) {
                return;
            }
            try {
                $r = $agent->decide($c);
            } catch (Throwable $e) {
                $this->handover($c, 'ai_unavailable', mb_substr($e->getMessage(), 0, 300));

                return;
            }
            $c->update(['intent' => $r['intent'], 'confidence' => $r['confidence']]);
            $meta = array_intersect_key($r, array_flip(['intent', 'confidence', 'reason', 'provider', 'tokens', 'rule']));
            if ($r['intent'] === 'spam' && ! $r['needs_human']) {
                $c->update(['status' => 'closed', 'unread' => 0]);
                $c->messages()->create(['platform' => $c->platform, 'direction' => 'note', 'author' => 'ai', 'body' => 'spam', 'status' => 'received', 'meta' => $meta]);

                return;
            }
            $c->messages()->where('status', 'suggested')->update(['status' => 'discarded']);   // an older draft answered an older message
            if ($r['needs_human'] || $mode === 'suggest') {
                if ($r['reply'] !== '') {
                    $c->messages()->create(['platform' => $c->platform, 'direction' => 'out', 'author' => 'ai', 'body' => $r['reply'], 'status' => 'suggested', 'meta' => $meta]);
                }
                if ($r['needs_human']) {
                    $this->handover($c, $r['rule'] ?? 'ai_asked', $r['reason']);
                }

                return;
            }
            $sent = $inbox->reply($c, $r['reply'], 'ai', null, null, $meta);
            if ($sent->status === 'failed') {
                $this->handover($c, 'send_failed', (string) $sent->error);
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
