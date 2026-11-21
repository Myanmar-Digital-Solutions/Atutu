<?php

namespace App\Modules\Bills\Http\Resources;

use App\Modules\Bills\Models\BillProvider;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin BillProvider */
class BillProviderResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $meta = $this->categoryMeta();

        return [
            'id' => $this->id,
            'slug' => $this->slug,
            'name' => $this->name,
            'category' => $this->category,
            'category_label' => $meta['label'],
            'description' => $this->description,
            'icon' => $this->icon,
            'color' => $this->color,
            'account_label' => $this->account_label,
            'account_hint' => $this->account_hint,
            'supports_topup' => $this->category === BillProvider::CATEGORY_MOBILE,
            'supports_data' => $this->category === BillProvider::CATEGORY_MOBILE,
            'supports_bill' => $this->isUtility(),
        ];
    }
}
