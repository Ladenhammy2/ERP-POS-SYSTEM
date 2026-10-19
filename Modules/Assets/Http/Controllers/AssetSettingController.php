<?php

namespace Modules\Assets\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\POSbot\ExpenseCategory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Modules\Assets\Models\AssetSetting;

class AssetSettingController extends Controller
{
    public function show(): JsonResponse
    {
        return response()->json(['data' => [
            'asset_prefix' => AssetSetting::get('asset_prefix', 'AST'),
            'allocation_prefix' => AssetSetting::get('allocation_prefix', 'ALLC'),
            'revocation_prefix' => AssetSetting::get('revocation_prefix', 'RVK'),
            'maintenance_prefix' => AssetSetting::get('maintenance_prefix', 'MNT'),
            'notify_sent_maintenance' => AssetSetting::getBool('notify_sent_maintenance', true),
            'notify_assigned_maintenance' => AssetSetting::getBool('notify_assigned_maintenance', true),
            'notify_recipients' => AssetSetting::getArray('notify_recipients'),
            'create_expense_on_completion' => AssetSetting::getBool('create_expense_on_completion', false),
            'expense_category_id' => AssetSetting::getInt('expense_category_id', 0) ?: null,
            'expense_categories' => ExpenseCategory::where('status', 'active')
                ->select('id', 'name')->orderBy('name')->get(),
        ]]);
    }

    public function update(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'asset_prefix' => ['nullable', 'string', 'max:20', 'regex:/^[A-Za-z0-9_-]+$/'],
            'allocation_prefix' => ['nullable', 'string', 'max:20', 'regex:/^[A-Za-z0-9_-]+$/'],
            'revocation_prefix' => ['nullable', 'string', 'max:20', 'regex:/^[A-Za-z0-9_-]+$/'],
            'maintenance_prefix' => ['nullable', 'string', 'max:20', 'regex:/^[A-Za-z0-9_-]+$/'],
            'notify_sent_maintenance' => ['nullable', 'boolean'],
            'notify_assigned_maintenance' => ['nullable', 'boolean'],
            'notify_recipients' => ['nullable', 'array'],
            'notify_recipients.*' => ['integer', \App\Support\TenantRule::companyUser()],
            'create_expense_on_completion' => ['nullable', 'boolean'],
            'expense_category_id' => ['nullable', 'integer', \App\Support\TenantRule::exists('expense_categories')],
        ]);

        foreach ($validated as $key => $value) {
            AssetSetting::set($key, $value);
        }

        return response()->json(['message' => 'Asset settings saved.']);
    }
}
