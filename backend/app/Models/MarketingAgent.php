<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One AI department agent. The row holds only what the panel changed; everything else falls back to config/ai_department.php. */
class MarketingAgent extends Model
{
    protected $fillable = ['key', 'instructions', 'provider', 'model', 'tools', 'daily_run_limit', 'is_active', 'updated_by'];

    protected function casts(): array
    {
        return ['tools' => 'array', 'is_active' => 'bool', 'daily_run_limit' => 'int'];
    }

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys((array) config('ai_department.agents'));
    }

    public static function for(string $key): self
    {
        return static::query()->firstOrNew(['key' => $key], ['is_active' => true]);
    }

    /** @return array{key:string,active:bool,instructions:string,provider:string,model:?string,tools:list<string>,daily_run_limit:?int} */
    public function profile(): array
    {
        $default = (array) config('ai_department.agents.'.$this->key);

        return [
            'key' => $this->key,
            'active' => (bool) $this->is_active,
            'instructions' => $this->instructions ?: (string) ($default['instructions'] ?? ''),
            'provider' => $this->provider ?: (string) config('ai_department.providers.0'),
            'model' => $this->model ?: null,
            'tools' => array_values($this->tools ?? (array) ($default['tools'] ?? [])),
            'daily_run_limit' => $this->daily_run_limit,
        ];
    }
}
