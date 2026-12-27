<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

class Company extends Model
{
    use HasFactory;

    protected static function booted(): void
    {
        // Bust the cached api/company/current payload whenever the row is
        // written (settings saves, suspension toggles, seeder updates).
        static::saved(fn (Company $company) => Cache::forget("company:current:{$company->id}"));
    }

    protected $fillable = [
        'name',
        'legal_name',
        'email',
        'phone',
        'website',
        'address',
        'city',
        'state',
        'postal_code',
        'country',
        'tax_number',
        'registration_number',
        'default_currency_code',
        'timezone',
        'date_format',
        'default_pagination',
        'pos_idle_lock_minutes',
        'page_live_refresh_seconds',
        'pos_max_discount_percent',
        'attendance_geofence_required',
        'default_currency_precision',
        'currency_symbol_position',
        'invoice_header_color',
        'receipt_settings',
        'calendar_settings',
        'weekly_plan_settings',
        'delivery_settings',
        'default_retail_profit_percent',
        'default_wholesale_profit_percent',
        'fiscal_year_start',
        'logo_path',
        'letterhead_path',
        'description',
        'is_active',
        'email_gateway_config',
        'sms_gateway_config',
        'exchange_rates',
    ];

    protected $casts = [
        'fiscal_year_start' => 'date:Y-m-d',
        'is_active' => 'boolean',
        'email_gateway_config' => 'array',
        'sms_gateway_config' => 'array',
        'exchange_rates' => 'array',
        'receipt_settings' => 'array',
        'calendar_settings' => 'array',
        'weekly_plan_settings' => 'array',
        'delivery_settings' => 'array',
        'default_pagination' => 'integer',
        'pos_idle_lock_minutes' => 'integer',
        'page_live_refresh_seconds' => 'integer',
        'pos_max_discount_percent' => 'decimal:2',
        'attendance_geofence_required' => 'boolean',
        'default_currency_precision' => 'integer',
        'default_retail_profit_percent' => 'decimal:4',
        'default_wholesale_profit_percent' => 'decimal:4',
    ];

    public function users()
    {
        return $this->belongsToMany(User::class);
    }

    public function currency()
    {
        return $this->belongsTo(Currency::class, 'default_currency_code', 'code');
    }

    /**
     * Get the multiplier to convert an amount in foreign currency to company base currency.
     * Convention: base_amount = foreign_amount * rate_to_base.
     * Returns 1.0 if the currency is already base, or if no conversion is configured.
     */
    public function getExchangeRate(?string $currencyCode): float
    {
        if (!$currencyCode || $currencyCode === $this->default_currency_code) {
            return 1.0;
        }

        $rates = $this->exchange_rates ?? [];
        if (isset($rates[$currencyCode]['rate_to_base']) && (float) $rates[$currencyCode]['rate_to_base'] > 0) {
            return (float) $rates[$currencyCode]['rate_to_base'];
        }

        // Check if rate was saved as direct base_to_rate (e.g. 2500 SSP per USD -> 1/2500)
        if (isset($rates[$currencyCode]['base_to_rate']) && (float) $rates[$currencyCode]['base_to_rate'] > 0) {
            return round(1.0 / (float) $rates[$currencyCode]['base_to_rate'], 8);
        }

        return 1.0;
    }

    /**
     * Convert an amount between two currencies using this company's base currency as pivot.
     */
    public function convertCurrency(float $amount, string $from, string $to): float
    {
        if ($from === $to || $amount == 0.0) {
            return $amount;
        }

        // Convert $from -> base
        $baseAmount = $amount * $this->getExchangeRate($from);

        if ($to === $this->default_currency_code) {
            return round($baseAmount, 4);
        }

        // Convert base -> $to
        $toRateToBase = $this->getExchangeRate($to);
        if ($toRateToBase > 0) {
            return round($baseAmount / $toRateToBase, 4);
        }

        return round($baseAmount, 4);
    }

    public function getLogoPathAttribute($value): ?string
    {
        return $this->resolveAssetPath($value);
    }

    public function getLetterheadPathAttribute($value): ?string
    {
        return $this->resolveAssetPath($value);
    }

    private function resolveAssetPath(?string $value): ?string
    {
        if (!$value) {
            return null;
        }

        if (str_starts_with($value, '//')) {
            $value = 'https:' . $value;
        }

        if (filter_var($value, FILTER_VALIDATE_URL)) {
            $value = parse_url($value, PHP_URL_PATH) ?: $value;
        }

        if (preg_match('#(?:^|/)storage/logos/(.+)$#', $value, $matches) || preg_match('#(?:^|/)logos/(.+)$#', $value, $matches)) {
            $value = 'logos/' . $matches[1];
        } elseif (preg_match('#(?:^|/)storage/letterheads/(.+)$#', $value, $matches) || preg_match('#(?:^|/)letterheads/(.+)$#', $value, $matches)) {
            $value = 'letterheads/' . $matches[1];
        } else {
            $value = ltrim($value, '/');
        }

        // Branding files live on the private disk — the scoped media gate
        // serves them to members of the owning company. Root-relative so
        // the <img> request stays same-origin (the session cookie only
        // rides on the origin the user actually browsed to — APP_URL's
        // host may not be it).
        return \App\Support\AppUrl::rootRelative('api/media/' . $value);
    }
}
