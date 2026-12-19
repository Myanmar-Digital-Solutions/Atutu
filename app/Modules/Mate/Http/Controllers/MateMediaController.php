<?php

namespace App\Modules\Mate\Http\Controllers;

use App\Modules\Mate\Support\MateMedia;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The one door a browser uses to read a Mate recording or picture.
 *
 * It lives outside the API guard because an `<audio>` or `<img>` element cannot send an
 * Authorization header, and Mate's files are private-by-default: the signature on the URL is the
 * credential, it expires inside the configured TTL, and it is bound to one path. A deleted post
 * therefore stops being fetchable the moment the row goes, with no disk sweep involved.
 */
class MateMediaController extends Controller
{
    public function show(Request $request, string $path): StreamedResponse
    {
        $clean = ltrim(str_replace('\\', '/', $path), '/');

        // The signature already binds this exact string; the prefix check is so a signing bug in
        // another module cannot be walked into reading a file Mate was never meant to serve.
        abort_unless(str_starts_with($clean, 'mate/'), 404, 'No such file.');

        $disk = Storage::disk(MateMedia::diskName());

        abort_unless($disk->exists($clean), 404, 'No such file.');

        return $disk->response($clean, null, [
            'Cache-Control' => 'private, max-age='.(string) MateMedia::urlTtl(),
        ]);
    }
}
