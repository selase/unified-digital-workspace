<?php

declare(strict_types=1);

namespace App\Modules\PointOfSale\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\PointOfSale\Http\Controllers\Concerns\ResolvesPosTenant;
use App\Modules\PointOfSale\Http\Requests\SaveCategoryRequest;
use App\Modules\PointOfSale\Models\PosCategory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class CategoryController extends Controller
{
    use ResolvesPosTenant;

    public function store(SaveCategoryRequest $request): RedirectResponse
    {
        $tenantId = $this->tenantId($request);
        PosCategory::query()->firstOrCreate(
            ['tenant_id' => $tenantId, 'name' => $request->validated('name')],
            ['colour' => $request->validated('colour'), 'position' => (int) $request->validated('position', 0)],
        );

        return back()->with('success', 'Category saved.');
    }

    /** Items in a deleted category stay on sale, uncategorised. */
    public function destroy(Request $request, string $category): RedirectResponse
    {
        $tenantId = $this->allow($request, 'pos.items.manage');
        PosCategory::query()->where('tenant_id', $tenantId)->where('uuid', $category)->firstOrFail()->delete();

        return back()->with('success', 'Category removed. Its items are still on sale.');
    }
}
