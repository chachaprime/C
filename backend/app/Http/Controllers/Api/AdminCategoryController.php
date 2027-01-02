<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Category;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AdminCategoryController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'search' => ['sometimes', 'string', 'max:120'],
            'status' => ['sometimes', 'in:active,inactive'],
        ]);

        $categories = Category::query()
            ->with(['parent:id,name,slug'])
            ->withCount('products')
            ->when($filters['search'] ?? null, fn ($query, string $term) => $query->where('name', 'like', "%{$term}%"))
            ->when($filters['status'] ?? null, fn ($query, string $status) => $query->where('is_active', $status === 'active'))
            ->orderBy('sort_order')->orderBy('name')->paginate(50);

        return response()->json($categories);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);
        $category = Category::query()->create($data);

        return response()->json(['message' => 'Category created.', 'category' => $category->load('parent:id,name,slug')], 201);
    }

    public function update(Request $request, Category $category): JsonResponse
    {
        $data = $this->validated($request, $category);
        if (($data['parent_id'] ?? null) === $category->id) {
            return response()->json(['message' => 'A category cannot be its own parent.'], 422);
        }
        if ($this->isDescendantOf($data['parent_id'] ?? null, $category)) {
            return response()->json(['message' => 'A category cannot be moved beneath its own child.'], 422);
        }

        $category->update($data);

        return response()->json(['message' => 'Category updated.', 'category' => $category->fresh()->load('parent:id,name,slug')]);
    }

    private function isDescendantOf(int|string|null $parentId, Category $category): bool
    {
        $visited = [];
        while ($parentId !== null && !in_array($parentId, $visited, true)) {
            if ((int) $parentId === $category->id) {
                return true;
            }
            $visited[] = $parentId;
            $parentId = Category::query()->whereKey($parentId)->value('parent_id');
        }

        return false;
    }

    private function validated(Request $request, ?Category $category = null): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'slug' => ['required', 'string', 'max:255', 'alpha_dash', Rule::unique('categories', 'slug')->ignore($category?->id)],
            'parent_id' => ['nullable', 'integer', Rule::exists('categories', 'id')],
            'description' => ['nullable', 'string', 'max:500'],
            'image_path' => ['nullable', 'string', 'max:2048'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:100000'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
    }
}
