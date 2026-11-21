<?php

namespace App\Modules\Accounting\Http\Controllers;

use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\Response;

/**
 * The page a portal link opens. It is the customer's door, so it carries no data
 * of its own: the browser asks the portal API with the key that is already in the
 * address bar. Nothing here can hand one contact's account to another, and the
 * key never enters the HTML — which keeps it out of caches, screenshots of the
 * page source, and anything else that stores a rendered document.
 */
class PortalPageController extends Controller
{
    public function page(): Response
    {
        return response()->view('suite.portal-books', [
            'apiBase' => rtrim((string) url('/api/v1/portal/books'), '/'),
            'symbols' => (array) config('atutu.money.symbols', []),
        ], 200, ['Cache-Control' => 'no-store']);
    }
}
