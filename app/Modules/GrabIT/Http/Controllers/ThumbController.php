<?php

declare(strict_types=1);

namespace App\Modules\GrabIT\Http\Controllers;

use App\Modules\GrabIT\Models\GrabitLink;
use App\Modules\GrabIT\Services\GrabitFiles;
use App\Modules\Shared\Http\Controllers\Controller;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The one GrabIT door that is not signed in.
 *
 * A frame a member is looking at has to load in an `<img>` tag, which cannot carry a
 * bearer token, so the unguessable token the link was given at resolve time is the
 * credential — the same arrangement as a shared taxi invoice. Nothing else about the
 * row is reachable through it: no title, no queue, no member.
 */
class ThumbController extends Controller
{
    public function __construct(private readonly GrabitFiles $files) {}

    public function show(string $token): Response
    {
        $link = GrabitLink::query()
            ->whereNotNull('thumbnail_path')
            ->where('thumbnail_token', $token)
            ->first();

        abort_if($link === null || ! $this->files->exists((string) $link->thumbnail_path), 404);

        if (! $this->files->isLocal()) {
            return redirect()->away($this->files->disk()->temporaryUrl(
                (string) $link->thumbnail_path,
                now()->addMinute(),
            ));
        }

        return new BinaryFileResponse(
            $this->files->workPath((string) $link->thumbnail_path),
            200,
            [
                'Content-Type' => $this->files->mimeType((string) $link->thumbnail_path, 'image/jpeg'),
                'Cache-Control' => 'private, max-age=3600',
                'X-Content-Type-Options' => 'nosniff',
            ],
        );
    }
}
