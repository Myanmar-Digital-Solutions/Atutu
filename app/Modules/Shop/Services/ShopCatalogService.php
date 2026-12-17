<?php

namespace App\Modules\Shop\Services;

use App\Modules\Shop\Models\Product;
use App\Modules\Shop\Models\ProductReview;
use App\Modules\Shop\Models\Vendor;
use Illuminate\Database\Eloquent\Builder;

class ShopCatalogService
{
    public function visibleProducts(): Builder
    {
        $approved = fn ($query) => $query->where('status', ProductReview::STATUS_APPROVED);

        return $this->shelfProducts()
            ->with([
                'category',
                'vendor',
                'contributor:id,name',
                'variants',
                'publisher:id,name,slug,logo_url',
                'royaltySplits.user:id,name',
                'royaltySplits.publisher:id,name',
            ])
            ->withCount(['reviews' => $approved])
            ->withAvg(['reviews' => $approved], 'rating');
    }

    /**
     * The rows a shopper may see, with nothing but the visibility rules on them.
     *
     * `visibleProducts()` carries the list shape — every product column plus two
     * review aggregates — which a grouped facet query cannot select: MySQL
     * rejects `products.*` beside a `GROUP BY` under `ONLY_FULL_GROUP_BY`, so the
     * catalogue brand list answers 500 there while SQLite waves it through.
     */
    public function shelfProducts(): Builder
    {
        return Product::query()
            ->active()
            ->approvedSubmission()
            ->where(function ($query): void {
                $query->whereNull('vendor_id')
                    ->orWhereHas('vendor', fn ($query) => $query->active()
                        ->where('vendor_type', '!=', Vendor::TYPE_RESTAURANT));
            });
    }
}
