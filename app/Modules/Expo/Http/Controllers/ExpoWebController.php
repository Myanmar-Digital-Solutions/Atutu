<?php

namespace App\Modules\Expo\Http\Controllers;

use App\Modules\Expo\Models\ExpoEvent;
use App\Modules\Expo\Support\ExpoCatalog;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The page a visitor reaches by scanning a QR on a stand, with no Atutu account and no
 * app install, which is the only way an expo floor's traffic can be counted at all.
 *
 * The whole fair is handed to the browser at once and every filter after that happens on
 * the device, because a hall full of metal and 3,000 phones is exactly where a network
 * round trip per tap stops being reliable.
 */
class ExpoWebController extends Controller
{
    public function __construct(private readonly ExpoCatalog $catalog) {}

    public function show(Request $request, string $slug): View
    {
        $event = ExpoEvent::query()->published()->where('slug', $slug)->firstOrFail();

        return view('expo.public', [
            'data' => $this->catalog->payload($event),
            'booth' => $request->query('b'),
            'shareUrl' => url()->current(),
        ]);
    }
}
