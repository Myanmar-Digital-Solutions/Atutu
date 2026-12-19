<?php

namespace App\Modules\EBooks\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A bookshelf is only worth mounting when somebody is going to stock it: files need storage,
 * rentals need a wallet, and print orders need a supplier. An environment that has not switched
 * the module on answers 404 rather than showing an empty shop a member will blame us for.
 */
class EnsureEBooksEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless((bool) config('atutu.ebooks.enabled', true), 404, 'The e-book shelf is not available.');

        return $next($request);
    }
}
