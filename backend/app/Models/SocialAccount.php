<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One connected social platform (facebook | instagram | tiktok). `credentials` is an encrypted array: never serialised, never logged. */
class SocialAccount extends Model
{
    protected $fillable = ['platform', 'status', 'account_id', 'account_name', 'credentials', 'settings', 'token_expires_at', 'last_checked_at', 'last_error', 'connected_by'];

    protected $hidden = ['credentials'];

    protected function casts(): array
    {
        return ['credentials' => 'encrypted:array', 'settings' => 'array', 'token_expires_at' => 'datetime', 'last_checked_at' => 'datetime'];
    }

    public static function for(string $platform): self
    {
        return static::query()->firstOrNew(['platform' => $platform], ['status' => 'disconnected']);
    }

    public function isConnected(): bool
    {
        return $this->exists && $this->status === 'connected';
    }

    /** Automatic posting is off: a person uploads the platform's posts, the scheduler never sends them. */
    public function isManual(): bool
    {
        return (bool) $this->setting('manual');
    }

    /** @return list<string> */
    public static function manualPlatforms(): array
    {
        return static::query()->get()->filter->isManual()->pluck('platform')->all();
    }

    public function credential(string $key): ?string
    {
        return ($this->credentials ?? [])[$key] ?? null;
    }

    public function setting(string $key, mixed $default = null): mixed
    {
        return ($this->settings ?? [])[$key] ?? $default;
    }
}
