<?php

namespace Modules\Assets\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Modules\Assets\Models\AssetCategory;

class AssetCategoryController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = AssetCategory::withCount('assets')->latest();

        if ($request->filled('search')) {
            $query->where('name', 'like', '%'.$request->input('search').'%');
        }

        return response()->json(['data' => $query->get()]);
    }

    public function store(Request $request): JsonResponse
    {
        $companyId = (int) session('current_company_id');

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255', Rule::unique('ast_categories', 'name')->where('company_id', $companyId)],
            'description' => ['nullable', 'string'],
            'branch_id' => ['nullable', Rule::exists('branches', 'id')->where('company_id', $companyId)],
        ]);

        $validated['created_by'] = Auth::id();
        $category = AssetCategory::create($validated);

        return response()->json(['message' => 'Category created.', 'data' => $category], 201);
    }

    public function update(Request $request, AssetCategory $category): JsonResponse
    {
        $companyId = (int) session('current_company_id');

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255', Rule::unique('ast_categories', 'name')->where('company_id', $companyId)->ignore($category->id)],
            'description' => ['nullable', 'string'],
        ]);

        $category->update($validated);

        return response()->json(['message' => 'Category updated.', 'data' => $category]);
    }

    public function destroy(AssetCategory $category): JsonResponse
    {
        if ($category->assets()->exists()) {
            return response()->json(['message' => 'Category has assets — reassign them first.'], 422);
        }

        $category->delete();

        return response()->json(['message' => 'Category deleted.']);
    }
}
