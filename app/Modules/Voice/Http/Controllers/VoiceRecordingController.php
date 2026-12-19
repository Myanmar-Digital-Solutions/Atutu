<?php

namespace App\Modules\Voice\Http\Controllers;

use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Users\Models\User;
use App\Modules\Voice\Http\Requests\StoreVoiceRecordingRequest;
use App\Modules\Voice\Http\Requests\TrimVoiceRecordingRequest;
use App\Modules\Voice\Http\Requests\UpdateVoiceRecordingRequest;
use App\Modules\Voice\Http\Resources\VoiceRecordingResource;
use App\Modules\Voice\Models\VoiceRecording;
use App\Modules\Voice\Models\VoiceTag;
use App\Modules\Voice\Services\VoiceLibrary;
use App\Modules\Voice\Support\VoicePresets;
use App\Modules\Voice\Support\VoiceStorage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * The member's own voice library.
 *
 * Every query starts from the authenticated user, so a recording that is not theirs
 * answers 404 rather than 403: an id in a URL should not confirm that someone else has
 * a recording with that number.
 */
class VoiceRecordingController extends Controller
{
    public function __construct(
        private readonly VoiceLibrary $library,
        private readonly VoiceStorage $files,
    ) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $user = $this->user($request);

        $perPage = min(
            100,
            max(1, (int) $request->integer('per_page', max(1, (int) config('atutu.voice.page_size', 50)))),
        );

        $query = VoiceRecording::query()->for($user)->with(['marks', 'tags']);

        if (filled($term = trim((string) $request->query('q')))) {
            $query->searched($term);
        }

        if (filled($mode = (string) $request->query('mode'))) {
            $query->where('mode', $mode);
        }

        if ($request->boolean('favorite')) {
            $query->favorite();
        }

        if (filled($tag = trim((string) $request->query('tag')))) {
            $query->whereHas('tags', fn ($tags) => $tags->where('name', $tag));
        }

        $this->order($query, (string) $request->query('sort', 'newest'));

        $recordings = $query->paginate($perPage)->withQueryString();

        // The library screen and the recorder sheet both need this: the list, what is
        // left of the quota, the filing labels, and the grid the mode picker offers.
        // One request rather than four, because it is the app's home screen.
        return VoiceRecordingResource::collection($recordings)->additional([
            'meta' => [
                'quota' => $this->files->usage($user),
                'tags' => VoiceTag::query()
                    ->where('user_id', $user->id)
                    ->withCount('recordings')
                    ->orderBy('name')
                    ->get()
                    ->map(fn (VoiceTag $tag): array => [
                        'name' => (string) $tag->name,
                        'color' => $tag->color,
                        'count' => (int) $tag->recordings_count,
                    ])
                    ->values()
                    ->all(),
                'catalogue' => VoicePresets::publicCatalogue(),
                'next_title' => $this->library->nextTitle($user, (string) $request->query('mode', 'standard')),
            ],
        ]);
    }

    public function store(StoreVoiceRecordingRequest $request): JsonResponse
    {
        $recording = $this->library->store(
            $this->user($request),
            $request->file('file'),
            $request->safe()->except('file'),
        );

        return (new VoiceRecordingResource($recording))
            ->response()
            ->setStatusCode(201);
    }

    public function show(Request $request, int $recording): VoiceRecordingResource
    {
        return new VoiceRecordingResource($this->owned($request, $recording));
    }

    public function update(UpdateVoiceRecordingRequest $request, int $recording): VoiceRecordingResource
    {
        $model = $this->owned($request, $recording);

        return new VoiceRecordingResource($this->library->update($model, $request->validated()));
    }

    public function trim(TrimVoiceRecordingRequest $request, int $recording): VoiceRecordingResource
    {
        $model = $this->owned($request, $recording);

        return new VoiceRecordingResource($this->library->replaceEdit(
            $model,
            $this->user($request),
            $request->file('file'),
            $request->safe()->except('file'),
        ));
    }

    public function destroy(Request $request, int $recording): JsonResponse
    {
        $this->library->destroy($this->owned($request, $recording));

        return response()->json(['ok' => true]);
    }

    /**
     * The recording, if this member owns it. 404 otherwise, deliberately indistinguishable
     * from "no such id".
     */
    private function owned(Request $request, int $recording): VoiceRecording
    {
        return VoiceRecording::query()
            ->for($this->user($request))
            ->with(['marks', 'tags'])
            ->findOrFail($recording);
    }

    private function user(Request $request): User
    {
        /** @var User */
        return $request->user();
    }

    private function order(\Illuminate\Database\Eloquent\Builder $query, string $sort): void
    {
        match ($sort) {
            'oldest' => $query->oldest('created_at'),
            'longest' => $query->orderByDesc('duration_ms'),
            'shortest' => $query->orderBy('duration_ms'),
            'largest' => $query->orderByDesc('size_bytes'),
            'title' => $query->orderBy('title'),
            default => $query->latest('created_at'),
        };
    }
}
