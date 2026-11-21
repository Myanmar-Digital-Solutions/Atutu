<?php

namespace App\Modules\Dictionary\Http\Resources;

use App\Modules\Dictionary\Models\DictionaryEntry;
use App\Modules\Dictionary\Support\DictionaryImageStorage;
use Illuminate\Http\Request;

/** @mixin DictionaryEntry */
class DictionaryEntryDetailResource extends DictionaryEntryResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return array_merge(parent::toArray($request), [
            'definition' => $this->definition,
            'definition_html' => $this->definition_html,
            'myanmar_search' => $this->myanmar_search,
            'keywords' => $this->keywords ?? [],
            'frequency' => (int) $this->frequency,
            'image_url' => app(DictionaryImageStorage::class)->url($this->image_path),
        ]);
    }
}
