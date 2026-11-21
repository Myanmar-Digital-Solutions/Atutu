<?php

namespace App\Modules\HelpCenter\Http\Controllers;

use App\Modules\HelpCenter\Models\Category;
use App\Modules\HelpCenter\Services\CategoryService;
use App\Modules\HelpCenter\Support\HelpCenterPayload;
use App\Modules\Suite\Support\SuiteAccess;
use App\Modules\Suite\Support\SuiteContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The shelves the answers live on: what a reader sees first, and the order the
 * merchant wants them seen in.
 */
class CategoryController extends HelpCenterController
{
    public function __construct(private readonly CategoryService $categories) {}

    public function index(SuiteContext $context): JsonResponse
    {
        $workspace = $this->authorize($context, SuiteAccess::ACTION_READ);

        return response()->json([
            'categories' => $this->categories->all($workspace)
                ->map(static fn (Category $category): array => HelpCenterPayload::category($category))
                ->values()
                ->all(),
        ]);
    }

    public function store(Request $request, SuiteContext $context): JsonResponse
    {
        $workspace = $this->authorize($context);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'description' => ['nullable', 'string', 'max:300'],
            'is_public' => ['nullable', 'boolean'],
        ]);

        return response()->json([
            'category' => HelpCenterPayload::category($this->categories->add($workspace, $validated)),
        ], 201);
    }

    public function update(Request $request, SuiteContext $context, int $category): JsonResponse
    {
        $workspace = $this->authorize($context);
        $row = $this->find($context, Category::class, $category, 'No such category in this workspace.');

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:80'],
            'description' => ['nullable', 'string', 'max:300'],
            'is_public' => ['nullable', 'boolean'],
        ]);

        return response()->json([
            'category' => HelpCenterPayload::category($this->categories->update($workspace, $row, $validated)),
        ]);
    }

    public function destroy(SuiteContext $context, int $category): JsonResponse
    {
        $this->authorize($context);
        $row = $this->find($context, Category::class, $category, 'No such category in this workspace.');

        $this->categories->remove($row);

        return response()->json(['removed' => true]);
    }

    public function reorder(Request $request, SuiteContext $context): JsonResponse
    {
        $workspace = $this->authorize($context);

        $validated = $request->validate([
            'category_ids' => ['required', 'array'],
            'category_ids.*' => ['integer'],
        ]);

        $rows = $this->categories->reorder($workspace, array_values($validated['category_ids']));

        return response()->json([
            'categories' => $rows->map(static fn (Category $category): array => HelpCenterPayload::category($category))
                ->values()
                ->all(),
        ]);
    }
}
