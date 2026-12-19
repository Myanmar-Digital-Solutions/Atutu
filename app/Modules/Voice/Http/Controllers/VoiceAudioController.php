<?php

namespace App\Modules\Voice\Http\Controllers;

use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Voice\Models\VoiceRecording;
use App\Modules\Voice\Support\VoiceStorage;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Serving a private recording to the browser that was given the link.
 *
 * This route carries no session and no token — the URL signature is the whole credential,
 * which is what lets an `<audio>` element seek into a one-hour lecture. It exists because
 * an <audio> tag cannot send an Authorization header, and because the alternative, a
 * public storage symlink, would keep a voice memo readable long after the member meant it
 * to be private.
 */
class VoiceAudioController extends Controller
{
    public function __construct(private readonly VoiceStorage $files) {}

    public function show(Request $request, VoiceRecording $recording): BinaryFileResponse
    {
        $variant = $request->query('v') === 'original' ? 'original' : 'auto';

        return $this->files->response(
            $recording,
            $variant,
            $request->boolean('download') || $request->query('download') === '1',
        );
    }
}
