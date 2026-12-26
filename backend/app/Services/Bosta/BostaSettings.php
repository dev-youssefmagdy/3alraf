<?php

namespace App\Services\Bosta;

use App\Models\Order;
use App\Models\Setting;
use Illuminate\Support\Str;

/**
 * The `bosta` setting (one encrypted row): the API key, the automatic switch (OFF until someone turns it on), which of our shipping companies is Bosta,
 * the default parcel size, an optional pickup location, and the secret Bosta sends back with every status update.
 */
final class BostaSettings
{
    public const SIZES = ['SMALL', 'MEDIUM', 'LARGE', 'Light Bulky', 'Heavy Bulky'];

    public static function all(): array
    {
        $s = (array) Setting::get('bosta', []);

        return ['api_key' => (string) ($s['api_key'] ?? ''), 'auto' => (bool) ($s['auto'] ?? false), 'shipping_company_id' => (int) ($s['shipping_company_id'] ?? 0),
            'size' => (string) ($s['size'] ?? 'MEDIUM'), 'location_id' => (string) ($s['location_id'] ?? ''), 'webhook_secret' => (string) ($s['webhook_secret'] ?? '')];
    }

    public static function get(string $key): mixed
    {
        return self::all()[$key];
    }

    /** The webhook secret is created with the first save, so it always exists before a delivery can be sent. */
    public static function save(array $changes): void
    {
        $old = self::all();
        $s = [...$old, ...$changes];
        $s['webhook_secret'] = $s['webhook_secret'] ?: Str::random(40);
        Setting::put('bosta', $s, true);
        if ($changed = array_keys(array_diff_assoc($s, $old))) {
            // names only, never the key: an automatic delivery carries no person, so this shows who turned the switch on
            activity('settings')->causedBy(auth('admin')->user())->withProperties(['keys' => $changed, 'auto' => $s['auto']])->log('bosta_settings.updated');
        }
    }

    /** Is this order carried by the shipping company linked to Bosta? */
    public static function carries(Order $order): bool
    {
        return $order->shipping_company_id !== null && (int) $order->shipping_company_id === self::get('shipping_company_id');
    }
}
