<?php

namespace App\Modules\Calls\Http\Controllers;

use App\Modules\Calls\Http\Resources\CallRecordingResource;
use App\Modules\Calls\Models\Call;
use App\Modules\Calls\Models\CallRecording;
use App\Modules\Calls\Services\CallRecordingService;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CallRecordingController extends Controller
{
    public function __construct(private readonly CallRecordingService $recordings) {}

    public function index(Request $request, Call $call): AnonymousResourceCollection
    {
        $this->gateFeature();
        Gate::authorize('view', $call);

        return CallRecordingResource::collection($this->recordings->forCall($call));
    }

    /**
     * What a client needs before it offers the button at all: whether the platform has
     * recording, and the size and time bounds a capture has to respect. Deliberately the
     * one route on this surface that is not gated on the switch, because telling a client
     * the switch is off is how it hides the control instead of discovering the `404` by
     * pressing it. Nothing about any recording is in here — only platform rules.
     */
    public function meta(Request $request): JsonResponse
    {
        return response()->json([
            'enabled' => $this->recordings->enabled(),
            'retention_days' => $this->recordings->retentionDays(),
            'upload_grace_minutes' => $this->recordings->uploadGraceMinutes(),
            'max_bytes' => $this->recordings->maxKilobytes() * 1024,
        ]);
    }

    /**
     * What this member's devices still owe an upload for. Deliberately not gated on the
     * feature switch, for the same reason downloading is not: a capture that already
     * holds somebody's voice has to stay reachable after the platform opts out, and a
     * client that comes back from a reload needs to know which ids it is holding bytes
     * for. Filtered to rows the caller recorded, so it is never a list of other
     * people's calls.
     */
    public function owed(Request $request): AnonymousResourceCollection
    {
        return CallRecordingResource::collection(
            $this->recordings->owedUploads($request->user(), (int) $request->input('limit', 20)),
        );
    }

    /**
     * Starting a recording is available to anyone already in the call. It does not
     * need the other side's approval — what it owes them is the notice, which the
     * service broadcasts to every participant the moment the row commits.
     */
    public function store(Request $request, Call $call): JsonResponse
    {
        $this->gateFeature();
        Gate::authorize('view', $call);

        $user = $request->user();

        if (! $call->isActive() || ! $call->hasJoined($user->id)) {
            return response()->json([
                'message' => 'You can only record a call you are on.',
                'code' => 'not_in_call',
            ], 409);
        }

        if ($this->recordings->liveRecording($call) !== null) {
            // A second recorder would produce two notices pointing at one call and
            // no way to tell which device is capturing.
            return response()->json([
                'message' => 'This call is already being recorded.',
                'code' => 'already_recording',
            ], 409);
        }

        return $this->respond($request, $this->recordings->start($call, $user), 201);
    }

    public function stop(Request $request, CallRecording $recording): JsonResponse
    {
        $this->gateFeature();
        Gate::authorize('stop', $recording);

        $reason = $recording->recorder_id === $request->user()->id
            ? CallRecording::STOPPED_BY_RECORDER
            : CallRecording::STOPPED_BY_PARTICIPANT;

        return $this->respond($request, $this->recordings->stop($recording, $request->user(), $reason));
    }

    /**
     * Receives the finished capture from the recording device. The server never
     * holds the stream — Atutu calls are peer-to-peer — so the file arrives here
     * only after the call is over.
     */
    public function upload(Request $request, CallRecording $recording): JsonResponse
    {
        $this->gateFeature();
        Gate::authorize('upload', $recording);

        $request->validate([
            'file' => ['required', 'file', 'max:'.$this->recordings->maxKilobytes()],
            'duration_seconds' => ['nullable', 'integer', 'min:0', 'max:86400'],
        ]);

        return $this->respond($request, $this->recordings->attachFile(
            $recording,
            $request->file('file'),
            $request->input('duration_seconds') !== null ? (int) $request->input('duration_seconds') : null,
        ));
    }

    /**
     * Deliberately not gated on the feature switch: turning recording off stops new
     * captures, it does not lock a person out of a capture that already holds their
     * voice. The same holds for deleting.
     */
    public function file(Request $request, CallRecording $recording): StreamedResponse|Response
    {
        Gate::authorize('download', $recording);

        return Storage::disk($recording->disk)->download(
            $recording->path,
            'atutu-call-'.$recording->call_id.'-'.basename((string) $recording->path),
        );
    }

    public function destroy(Request $request, CallRecording $recording): JsonResponse
    {
        Gate::authorize('delete', $recording);

        $this->recordings->forget($recording);

        return response()->json(['deleted' => true]);
    }

    /**
     * Flat resource body, matching how CallController answers the rest of the call
     * surface. Returning a JsonResource response object instead would nest the record
     * under an extra `data` key on the /api prefix, and ApiEnvelope only normalises
     * /api/v1, so a client would parse two different shapes for the same record.
     */
    private function respond(Request $request, CallRecording $recording, int $status = 200): JsonResponse
    {
        return response()->json((new CallRecordingResource($recording))->resolve($request), $status);
    }

    /**
     * 404 rather than 403 when the feature is switched off: the endpoints exist in
     * code but the platform has not opted in, and a client should treat the whole
     * surface as absent instead of retrying a call it is not allowed to make.
     */
    private function gateFeature(): void
    {
        abort_unless($this->recordings->enabled(), 404);
    }
}
