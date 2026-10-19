<?php

namespace Modules\Superadmin\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

/**
 * Platform-level key-value settings (offline payment toggle, payment
 * instructions). Rows are created lazily by set(); get() falls back
 * to the registered defaults.
 */
class SaSetting extends Model
{
    protected $table = 'sa_settings';

    protected $fillable = ['key', 'value'];

    private const DEFAULTS = [
        'enable_offline_payment' => '1',
        'offline_payment_details' => null,
        'support_email' => null,
        'support_phone' => null,
        'billing_currency' => 'USD',
    ];

    public static function get(string $key, ?string $default = null): ?string
    {
        $fallback = $default ?? (self::DEFAULTS[$key] ?? null);

        return Cache::rememberForever("sa_setting:{$key}", function () use ($key, $fallback) {
            return static::where('key', $key)->value('value') ?? $fallback;
        });
    }

    public static function set(string $key, ?string $value): void
    {
        static::updateOrCreate(['key' => $key], ['value' => $value]);
        Cache::forget("sa_setting:{$key}");
    }

    public static function enabled(string $key): bool
    {
        return filter_var(self::get($key), FILTER_VALIDATE_BOOLEAN);
    }

    /** Currency that package prices are denominated in (platform billing). */
    public static function billingCurrency(): string
    {
        return strtoupper(self::get('billing_currency', 'USD') ?: 'USD');
    }
}
