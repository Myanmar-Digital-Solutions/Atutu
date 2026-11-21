<?php

namespace App\Modules\Cinema\Http\Resources;

use App\Modules\Cinema\Models\CinemaMovie;
use App\Modules\Cinema\Models\CinemaWatchlistEntry;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin CinemaMovie
 */
class CinemaMovieResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'slug' => $this->slug,
            'title' => $this->title,
            'synopsis' => $this->synopsis,
            'genres' => $this->genres ?? [],
            'duration_minutes' => (int) $this->duration_minutes,
            'age_rating' => $this->age_rating,
            'language' => $this->language,
            'release_date' => optional($this->release_date)->toDateString(),
            'poster_url' => $this->poster_url,
            'backdrop_url' => $this->backdrop_url,
            'trailer_url' => $this->trailer_url,
            'is_featured' => (bool) $this->is_featured,
            'upcoming_showtimes_count' => $this->whenCounted('upcoming_showtimes_count'),
            'is_watched' => $this->watchState($request),
            'showtimes' => CinemaShowtimeResource::collection($this->whenLoaded('showtimes')),
            'created_at' => optional($this->created_at)->toIso8601String(),
        ];
    }

    private function watchState(Request $request): bool
    {
        $user = $request->user();

        if ($user === null) {
            return false;
        }

        $ids = $request->attributes->get('cinema_watchlist_ids');

        if (is_array($ids)) {
            return in_array((int) $this->id, $ids, true);
        }

        return CinemaWatchlistEntry::query()
            ->where('user_id', $user->id)
            ->where('cinema_movie_id', $this->id)
            ->exists();
    }
}
