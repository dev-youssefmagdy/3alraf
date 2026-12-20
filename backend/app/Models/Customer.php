<?php

namespace App\Models;

use App\Models\Concerns\Audited;
use App\Models\Concerns\FreesUniqueOnDelete;
use App\Models\Concerns\HasStorefrontPhone;
use App\Models\Concerns\RevokesSessionsOnLockout;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

class Customer extends Authenticatable
{
    // Audited MUST boot before RevokesSessionsOnLockout (its `updated` hook re-saves the row, which would hide the change from the audit log) (alphabetical order keeps it so).
    use Audited, FreesUniqueOnDelete, HasApiTokens, HasRoles, HasStorefrontPhone, Notifiable, RevokesSessionsOnLockout, SoftDeletes;

    /** Audit: PII shown masked only. */
    protected array $auditMasked = ['name', 'email', 'phone'];

    protected array $freedOnDelete = ['email', 'google_id', 'apple_id'];

    protected string $guard_name = 'web';

    protected $fillable = ['name', 'email', 'phone', 'phone_country_code', 'password', 'is_active'];

    protected $hidden = ['password', 'remember_token', 'google_id', 'apple_id', 'apple_refresh_token'];

    /** Hide the soft-delete tombstone suffix (see FreesUniqueOnDelete) from every display. */
    public function getEmailAttribute($v): ?string
    {
        return $v === null ? null : preg_replace('/#del\d+$/', '', $v);
    }

    protected function casts(): array
    {
        return ['password' => 'hashed', 'is_active' => 'bool', 'email_verified_at' => 'datetime', 'apple_refresh_token' => 'encrypted'];
    }

    public function addresses()
    {
        return $this->hasMany(CustomerAddress::class)->latest('is_default')->orderBy('id');
    }

    public function orders()
    {
        return $this->hasMany(Order::class);
    }

    /** Must not stay logged in anywhere (RevokesSessionsOnLockout + EnsureAccountActive). */
    public function isLockedOut(): bool
    {
        return $this->is_active === false; // null = unsaved default (column defaults to active)
    }
}
