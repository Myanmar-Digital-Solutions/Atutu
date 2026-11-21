<?php

namespace App\Modules\Mindfulness\Http\Resources;

use App\Modules\Mindfulness\Models\MindfulnessItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin MindfulnessItem
 */
class MindfulnessItemResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $hasMedia = $this->hasMedia();

        return [
            'id' => $this->id,
            'type' => $this->type,
            'slug' => $this->slug,
            'title' => $this->title,
            'title_myanmar' => $this->title_myanmar,
            'teacher' => $this->teacher,
            'narrator' => $this->narrator,
            'description' => $this->description,
            'excerpt' => $this->excerpt,
            'source_url' => $this->source_url,
            'topic' => $this->topic,
            'language' => $this->language,
            'cover_url' => $this->cover_path ? url('/api/v1/mindfulness/items/'.$this->id.'/cover') : null,
            'media_url' => $hasMedia ? url('/api/v1/mindfulness/items/'.$this->id.'/media') : null,
            'has_media' => $hasMedia,
            'media_mime' => $this->media_mime,
            'media_size' => (int) $this->media_size,
            'duration_seconds' => (int) $this->duration_seconds,
            'page_count' => (int) $this->page_count,
            'is_featured' => (bool) $this->is_featured,
            'is_published' => (bool) $this->is_published,
            'published_at' => optional($this->published_at)->toIso8601String(),
            'position' => (int) $this->position,
            'play_count' => (int) $this->play_count,
            'likes_count' => (int) $this->likes_count,
            'comment_count' => (int) $this->comment_count,
            'liked_by_me' => (bool) $this->liked_by,
            'origin' => $this->origin,
            'contributor' => $this->whenLoaded('contributor', fn () => $this->contributor === null ? null : [
                'id' => $this->contributor->id,
                'name' => $this->contributor->displayName(),
                'username' => $this->contributor->username,
            ]),
            'created_at' => optional($this->created_at)->toIso8601String(),
        ];
    }
}
