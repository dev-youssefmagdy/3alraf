<?php

namespace App\Services\Support;

use App\Models\Setting;
use Illuminate\Support\Str;

/**
 * The `support` setting (one encrypted row): on / off, the Meta app secret + webhook verify token, the AI provider (Claude or OpenAI) and its keys, the reply mode of each
 * channel (auto | suggest | manual), the confidence the AI needs to answer alone, the brand voice and the knowledge base text.
 * New installs start supervised: every channel on `suggest`.
 */
final class SupportSettings
{
    public const CHANNELS = ['facebook_dm', 'facebook_comment', 'instagram_dm', 'instagram_comment'];

    public const MODES = ['auto', 'suggest', 'manual'];

    /** Which model writes the replies; the other one (when it has a key) and then the free gateway are the backups. */
    public const PROVIDERS = ['claude', 'openai', 'freellm'];   // freellm = the FreeLLMAPI gateway the store already uses (only when it is configured)

    public static function all(): array
    {
        $s = (array) Setting::get('support', []);

        return ['enabled' => (bool) ($s['enabled'] ?? false), 'app_secret' => (string) ($s['app_secret'] ?? ''), 'verify_token' => (string) ($s['verify_token'] ?? ''),
            'claude_key' => (string) ($s['claude_key'] ?? ''), 'openai_key' => (string) ($s['openai_key'] ?? ''), 'openai_model' => (string) ($s['openai_model'] ?? ''),
            'provider' => in_array($s['provider'] ?? null, self::PROVIDERS, true) ? $s['provider'] : 'claude', 'min_confidence' => (int) ($s['min_confidence'] ?? 80),
            'voice' => (string) ($s['voice'] ?? ''), 'knowledge' => (string) ($s['knowledge'] ?? ''),
            'modes' => collect(self::CHANNELS)->mapWithKeys(fn ($c) => [$c => in_array($s['modes'][$c] ?? null, self::MODES, true) ? $s['modes'][$c] : 'suggest'])->all()];
    }

    public static function get(string $key): mixed
    {
        return data_get(self::all(), $key);
    }

    public static function save(array $changes): void
    {
        Setting::put('support', [...self::all(), ...$changes], true);
    }

    /** The token Meta echoes back when it verifies the webhook URL; created on first use. */
    public static function verifyToken(): string
    {
        if (($t = self::get('verify_token')) === '') {
            self::save(['verify_token' => $t = Str::random(40)]);
        }

        return $t;
    }
}
