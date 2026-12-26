<?php

namespace App\Services\Support;

use App\Models\Setting;
use Illuminate\Support\Str;

/**
 * The `support` setting (one encrypted row): on / off, the Meta app secret + webhook verify token, the reply mode of each channel (auto | suggest | manual), the reply
 * templates that were changed (SupportReplies has the defaults), the AI provider (Claude or OpenAI) and its keys, the confidence the AI needs to answer alone, the brand
 * voice and the knowledge base text. New installs start supervised: Facebook on `suggest`, Instagram and TikTok on `manual`.
 * `tiktok_bio`: the TikTok profile has a link, so a reply there may say so.
 */
final class SupportSettings
{
    public const CHANNELS = ['facebook_dm', 'facebook_comment', 'instagram_dm', 'instagram_comment', 'tiktok_comment'];

    public const MODES = ['auto', 'suggest', 'manual'];

    /** Which model writes the replies; the other one (when it has a key) and then the free gateway are the backups. */
    public const PROVIDERS = ['claude', 'openai', 'freellm'];   // freellm = the FreeLLMAPI gateway the store already uses (only when it is configured)

    public static function all(): array
    {
        $s = (array) Setting::get('support', []);

        return ['enabled' => (bool) ($s['enabled'] ?? false), 'app_secret' => (string) ($s['app_secret'] ?? ''), 'verify_token' => (string) ($s['verify_token'] ?? ''),
            'claude_key' => (string) ($s['claude_key'] ?? ''), 'openai_key' => (string) ($s['openai_key'] ?? ''), 'openai_model' => (string) ($s['openai_model'] ?? ''),
            'provider' => in_array($s['provider'] ?? null, self::PROVIDERS, true) ? $s['provider'] : 'claude', 'min_confidence' => (int) ($s['min_confidence'] ?? 80),
            'voice' => (string) ($s['voice'] ?? ''), 'knowledge' => (string) ($s['knowledge'] ?? ''), 'templates' => (array) ($s['templates'] ?? []), 'tiktok_bio' => (bool) ($s['tiktok_bio'] ?? false),
            'modes' => collect(self::CHANNELS)->mapWithKeys(fn ($c) => [$c => in_array($s['modes'][$c] ?? null, self::MODES, true) ? $s['modes'][$c] : (str_starts_with($c, 'facebook') ? 'suggest' : 'manual')])->all()];
    }

    /** The AI only gets what no template answers, and only when someone gave it a key or chose the free gateway. */
    public static function usesAi(): bool
    {
        $s = self::all();

        return $s['claude_key'] !== '' || $s['openai_key'] !== '' || $s['provider'] === 'freellm';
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
