<?php

namespace Modules\Assets\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Session;

/**
 * Per-company key/value settings. Company is scoped manually via the
 * session (not the BelongsToCompany trait) so console contexts and tests
 * can address a specific company explicitly through forCompany().
 */
class AssetSetting extends Model
{
    protected $table = 'ast_settings';

    protected $fillable = ['company_id', 'key', 'value'];

    public static function forCompany(?int $companyId = null): int
    {
        return $companyId ?? (int) Session::get('current_company_id');
    }

    public static function get(string $key, mixed $default = null, ?int $companyId = null): mixed
    {
        $cid = static::forCompany($companyId);
        // R5 — settings are tenant-bound; with no resolvable company there
        // is no bucket to read (company_id=0 must never be one).
        if (! $cid) {
            return $default;
        }

        return static::query()
            ->where('company_id', $cid)
            ->where('key', $key)
            ->value('value') ?? $default;
    }

    public static function set(string $key, mixed $value, ?int $companyId = null): void
    {
        $cid = static::forCompany($companyId);
        // R5 — a company-less write previously minted a company_id=0 orphan
        // row. With no tenant context a setting has no owner — skip it.
        if (! $cid) {
            \Illuminate\Support\Facades\Log::warning('ast_settings: set() skipped — no company context', ['key' => $key]);
            return;
        }

        static::query()->updateOrCreate(
            ['company_id' => $cid, 'key' => $key],
            ['value' => is_scalar($value) || $value === null ? (string) $value : json_encode($value)]
        );
    }

    public static function getInt(string $key, int $default, ?int $companyId = null): int
    {
        return (int) (static::get($key, null, $companyId) ?? $default);
    }

    public static function getBool(string $key, bool $default, ?int $companyId = null): bool
    {
        $value = static::get($key, null, $companyId);

        return $value === null ? $default : filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    public static function getArray(string $key, array $default = [], ?int $companyId = null): array
    {
        $value = static::get($key, null, $companyId);
        if ($value === null) {
            return $default;
        }

        $decoded = json_decode($value, true);

        return is_array($decoded) ? $decoded : $default;
    }
}
