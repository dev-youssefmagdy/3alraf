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
 * The support inbox: turns Meta webhook payloads into conversations / messages (once: the unique platform message id drops redeliveries),
 * sends replies through the official Graph API with the tokens of Social → Accounts, and records every delivery.
 *
 * Platform rules enforced here: a DM is answered only inside 24 h of the customer's last message; a comment inside 7 days.
 */
class SupportInbox
{
    public function __construct(private SocialConnections $c) {}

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
                if (! is_array($m) || ($m['is_echo'] ?? false) || ! isset($m['mid'], $e['sender']['id']) || (string) $e['sender']['id'] === $own) {
                    continue;   // delivery / read receipts, postbacks and our own messages
                }
                $n += (int) $this->receive($platform, 'dm', (string) $e['sender']['id'], null, (string) $m['mid'], (string) ($m['text'] ?? ''), null, $e['timestamp'] ?? null);
            }
            foreach ((array) ($entry['changes'] ?? []) as $ch) {
                $v = (array) ($ch['value'] ?? []);
                if ($platform === 'facebook' && ($ch['field'] ?? '') === 'feed' && ($v['item'] ?? '') === 'comment' && ($v['verb'] ?? '') === 'add' && isset($v['comment_id'], $v['from']['id'])) {
                    [$from, $name, $id, $text, $post, $ts] = [(string) $v['from']['id'], $v['from']['name'] ?? null, (string) $v['comment_id'], (string) ($v['message'] ?? ''), (string) ($v['post_id'] ?? ''), ($v['created_time'] ?? 0) * 1000];
                } elseif ($platform === 'instagram' && ($ch['field'] ?? '') === 'comments' && isset($v['id'], $v['from']['id'])) {
                    [$from, $name, $id, $text, $post, $ts] = [(string) $v['from']['id'], isset($v['from']['username']) ? '@'.$v['from']['username'] : null, (string) $v['id'], (string) ($v['text'] ?? ''), (string) ($v['media']['id'] ?? ''), null];
                } else {
                    continue;
                }
                if ($from !== $own) {
                    $n += (int) $this->receive($platform, 'comment', $from, $name, $id, $text, $post, $ts);
                }
            }
        }

        return $n;
    }

    /** Stores one customer message; false when it was already stored (webhook redelivery). Queues the AI unless a person owns the conversation. */
    public function receive(string $platform, string $kind, string $customerId, ?string $name, string $externalId, string $text, ?string $postId, mixed $ms): bool
    {
        $at = is_numeric($ms) && $ms > 0 ? Carbon::createFromTimestampMs((int) $ms) : now();
        $c = SupportConversation::query()->firstOrCreate(['thread_key' => implode(':', array_filter([$platform, $kind, $customerId, $kind === 'comment' ? $postId : null]))],
            ['platform' => $platform, 'kind' => $kind, 'customer_id' => $customerId, 'customer_name' => $name, 'post_id' => $postId ?: null]);
        try {
            $c->messages()->create(['platform' => $platform, 'external_id' => $externalId, 'direction' => 'in', 'author' => 'customer',
                'body' => trim($text) !== '' ? mb_substr($text, 0, 5000) : '[attachment]', 'status' => 'received', 'created_at' => $at]);
        } catch (UniqueConstraintViolationException) {
            return false;
        }
        $c->fill(['unread' => $c->unread + 1, 'last_customer_at' => $at, 'last_message_at' => $at, 'customer_name' => $c->customer_name ?: $name]);
        if ($c->status === 'closed') {
            $c->fill(['status' => 'open', 'ai_paused' => false]);
        }
        if (trim($text) === '') {
            $c->fill(['status' => 'human', 'ai_paused' => true]);   // an image / voice note: the AI cannot read it
        }
        $c->save();
        SupportReplyJob::dispatch($c->id)->afterCommit();

        return true;
    }

    /** Sends $text to the customer and records it. $draft = the AI suggestion being approved (updated in place instead of a new row). */
    public function reply(SupportConversation $c, string $text, string $author, ?int $by = null, ?SupportMessage $draft = null, array $meta = []): SupportMessage
    {
        $msg = $draft ?? new SupportMessage(['conversation_id' => $c->id, 'platform' => $c->platform, 'direction' => 'out', 'meta' => $meta]);
        $msg->fill(['author' => $author, 'body' => $text, 'sent_by' => $by]);
        try {
            $msg->fill(['external_id' => $this->send($c, $text), 'status' => 'sent', 'error' => null]);
        } catch (Throwable $e) {
            $msg->fill(['status' => 'failed', 'error' => mb_substr($e->getMessage(), 0, 1000)]);
        }
        $msg->save();
        $c->update(['last_message_at' => now()]);

        return $msg;
    }

    /** The platform call. Returns the platform id of the sent message / comment. */
    public function send(SupportConversation $c, string $text): string
    {
        $fb = SocialAccount::for('facebook');
        if (! $fb->isConnected() || ($c->platform === 'instagram' && ! SocialAccount::for('instagram')->isConnected())) {
            throw new SocialException(__('marketing.social.errors.not_connected', ['platform' => $c->platform]));
        }
        $token = $fb->credential('access_token');   // the Page token also acts for the linked Instagram account
        $text = mb_substr($text, 0, $c->platform === 'instagram' ? 1000 : 2000);
        if ($c->kind === 'dm') {
            if (! $c->last_customer_at || $c->last_customer_at->lt(now()->subHours((int) config('support.reply_window_hours')))) {
                throw new SocialException(__('support.errors.window'));
            }
            $r = $this->c->graph($fb->account_id.'/messages', ['recipient' => json_encode(['id' => $c->customer_id]), 'messaging_type' => 'RESPONSE',
                'message' => json_encode(['text' => $text], JSON_UNESCAPED_UNICODE)], 'post', $token);

            return (string) ($r['message_id'] ?? '');
        }
        $comment = $c->messages()->where('direction', 'in')->latest('id')->first();
        if (! $comment || $comment->created_at->lt(now()->subDays((int) config('support.comment_window_days')))) {
            throw new SocialException(__('support.errors.window'));
        }
        $r = $this->c->graph($comment->external_id.($c->platform === 'instagram' ? '/replies' : '/comments'), ['message' => $text], 'post', $token);

        return (string) ($r['id'] ?? '');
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
        $this->c->graph($fb->account_id.'/subscribed_apps', ['subscribed_fields' => 'messages,messaging_postbacks,feed'], 'post', $fb->credential('access_token'));
    }
}
