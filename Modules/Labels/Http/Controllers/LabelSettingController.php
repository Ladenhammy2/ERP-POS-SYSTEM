<?php

namespace Modules\Labels\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Modules\Labels\Models\LabelSetting;

class LabelSettingController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(['data' => LabelSetting::orderByDesc('is_default')->orderBy('name')->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        $setting = LabelSetting::create($this->validated($request) + [
            'company_id' => session('current_company_id'),
            'created_by' => Auth::id(),
        ]);

        if ($setting->is_default) {
            $setting->setAsDefault();
        }

        return response()->json(['message' => __('Label setting created.'), 'data' => $setting], 201);
    }

    public function update(Request $request, LabelSetting $labelSetting): JsonResponse
    {
        $labelSetting->update($this->validated($request));

        if ($labelSetting->is_default) {
            $labelSetting->setAsDefault();
        }

        return response()->json(['message' => __('Label setting updated.'), 'data' => $labelSetting]);
    }

    public function destroy(LabelSetting $labelSetting): JsonResponse
    {
        $labelSetting->delete();

        return response()->json(['message' => __('Label setting deleted.')]);
    }

    public function setDefault(LabelSetting $labelSetting): JsonResponse
    {
        $labelSetting->setAsDefault();

        return response()->json(['message' => __('Default label setting updated.'), 'data' => $labelSetting]);
    }

    private function validated(Request $request): array
    {
        return $request->validate([
            'name' => 'required|string|max:255',
            'description' => 'nullable|string|max:1000',
            'is_continuous' => 'nullable|boolean',
            'width' => 'required|numeric|min:0.1|max:20',
            'height' => 'required|numeric|min:0.1|max:20',
            'paper_width' => 'nullable|numeric|min:0.1|max:50',
            'paper_height' => 'nullable|numeric|min:0.1|max:50',
            'top_margin' => 'nullable|numeric|min:0|max:5',
            'left_margin' => 'nullable|numeric|min:0|max:5',
            'row_distance' => 'nullable|numeric|min:0|max:5',
            'col_distance' => 'nullable|numeric|min:0|max:5',
            'stickers_in_one_row' => 'nullable|integer|min:1|max:20',
            'barcode_type' => 'nullable|string|in:'.implode(',', LabelSetting::BARCODE_TYPES),
            'is_default' => 'nullable|boolean',
        ]);
    }
}
