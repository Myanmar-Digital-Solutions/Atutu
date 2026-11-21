<?php

namespace App\Modules\Dictionary\Http\Resources;

use App\Modules\Dictionary\Models\DictionaryEntry;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Str;

/** @mixin DictionaryEntry */
class DictionaryEntryResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'word' => $this->word,
            'myanmar' => $this->myanmar,
            'pronunciation' => $this->pronunciation,
            'part_of_speech' => $this->part_of_speech,
            'definition' => Str::limit((string) $this->definition, 600),
            'excerpt' => Str::limit((string) $this->definition, 220),
            'example' => $this->example,
            'example_myanmar' => $this->example_myanmar,
            'category' => $this->category,
            'category_label' => DictionaryEntry::CATEGORIES[$this->category] ?? ucfirst((string) $this->category),
            'synonyms' => $this->synonyms ?? [],
            'is_featured' => (bool) $this->is_featured,
            'is_curated' => (bool) $this->is_curated,
            'has_image' => $this->image_path !== null,
            'source' => $this->source ?? 'atutu',
            'source_label' => $this->sourceLabel(),
            'is_favorite' => (bool) ($this->is_favorite ?? false),
        ];
    }

    private function sourceLabel(): string
    {
        return match ($this->source) {
            'engmyan' => 'EngMyanDictionary',
            'ornagai' => 'Ornagai',
            'atutu' => 'Atutu curated',
            default => ucfirst((string) ($this->source ?? 'atutu')),
        };
    }
}
