<?php

namespace App\Services\Support;

use Anthropic\Client;
use App\Services\Llm\FreeLlmClient;
use GuzzleHttp\Client as GuzzleClient;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * One structured answer from the model. Support → Settings picks the provider: Claude (Anthropic SDK), OpenAI, or the FreeLLMAPI gateway the
 * store already has (FreeLlmClient, used only when it is configured). When the chosen one fails, refuses or has no key, the others answer in turn.
 * Throws RuntimeException when none can.
 */
class SupportBrain
{
    public function __construct(private FreeLlmClient $free) {}

    /**
     * @param  array<string,mixed>  $schema  JSON schema of the answer
     * @return array{data:array<string,mixed>,provider:string,tokens:array{in:int,out:int}}
     */
    public function ask(string $system, string $user, array $schema): array
    {
        $s = SupportSettings::all();
        // the chosen provider first, then the others; FreeLLMAPI is the last resort unless it is the chosen one
        foreach ($s['provider'] === 'freellm' ? [] : array_unique([$s['provider'], 'claude', 'openai']) as $provider) {
            if (($key = $s[$provider.'_key']) === '') {
                continue;
            }
            try {
                return $provider === 'claude' ? $this->claude($key, $system, $user, $schema) : $this->openai($key, (string) ($s['openai_model'] ?: config('support.openai_model')), $system, $user, $schema);
            } catch (Throwable $e) {
                Log::warning("support: $provider failed, trying the next provider", ['error' => mb_substr($e->getMessage(), 0, 300)]);
            }
        }
        if (! $this->free->configured()) {
            throw new RuntimeException('ai_unavailable: no AI provider is configured');
        }
        try {
            [$data, $res] = $this->free->chatJson([['role' => 'system', 'content' => $system."\nAnswer with one JSON object with exactly these keys: ".implode(', ', array_keys($schema['properties'])).'.'],
                ['role' => 'user', 'content' => $user]], 'text', fn (array $j) => isset($j['reply'], $j['intent']) ? $j : null, ['budget' => (int) config('support.timeout')]);
        } catch (Throwable $e) {
            throw new RuntimeException('ai_unavailable: '.mb_substr($e->getMessage(), 0, 200));
        }

        return ['data' => $data, 'provider' => 'freellm:'.$res->answeredBy(), 'tokens' => ['in' => 0, 'out' => 0]];
    }

    /** OpenAI Chat Completions with a strict JSON schema answer. */
    private function openai(string $key, string $model, string $system, string $user, array $schema): array
    {
        $r = Http::withToken($key)->timeout((int) config('support.timeout'))->acceptJson()->post(rtrim((string) config('support.openai_url'), '/').'/chat/completions', [
            'model' => $model, 'messages' => [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $user]],
            'response_format' => ['type' => 'json_schema', 'json_schema' => ['name' => 'support_reply', 'strict' => true, 'schema' => $schema]],
        ]);
        $data = json_decode((string) $r->json('choices.0.message.content'), true);
        if ($r->failed() || ! is_array($data)) {
            throw new RuntimeException('openai: '.($r->json('error.message') ?? 'HTTP '.$r->status().' / no JSON'));
        }

        return ['data' => $data, 'provider' => 'openai:'.$model, 'tokens' => ['in' => (int) $r->json('usage.prompt_tokens'), 'out' => (int) $r->json('usage.completion_tokens')]];
    }

    private function claude(string $key, string $system, string $user, array $schema): array
    {
        $client = new Client(apiKey: $key, requestOptions: ['transporter' => new GuzzleClient(['timeout' => (float) config('support.timeout')]), 'maxRetries' => 1]);
        $msg = $client->messages->create(
            model: (string) config('support.model'),
            maxTokens: (int) config('support.max_tokens'),
            // the system prompt (rules, brand voice, knowledge base) is the same for every message: cached; the live facts go in the user turn
            system: [['type' => 'text', 'text' => $system, 'cacheControl' => ['type' => 'ephemeral']]],
            messages: [['role' => 'user', 'content' => $user]],
            outputConfig: ['effort' => (string) config('support.effort'), 'format' => ['type' => 'json_schema', 'schema' => $schema]],
        );
        if ($msg->stopReason !== 'end_turn') {
            throw new RuntimeException('claude stopped: '.$msg->stopReason);   // refusal / max_tokens: no usable JSON
        }
        foreach ($msg->content as $block) {
            if ($block->type === 'text' && is_array($data = json_decode($block->text, true))) {
                return ['data' => $data, 'provider' => 'claude:'.$msg->model, 'tokens' => ['in' => (int) $msg->usage->inputTokens + (int) $msg->usage->cacheReadInputTokens + (int) $msg->usage->cacheCreationInputTokens, 'out' => (int) $msg->usage->outputTokens]];
            }
        }
        throw new RuntimeException('claude returned no JSON');
    }
}
