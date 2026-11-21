<?php

namespace App\Modules\Shared\Http\Middleware;

use App\Modules\Shared\Support\MarketConfigurator;
use App\Modules\Shared\Support\MarketContext;
use App\Modules\Shared\Support\MarketResolver;
use Closure;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Resolve the request market once, expose it to the container and point the
 * module currency config at the market currency before any controller runs.
 */
class ResolveMarket
{
    public function __construct(
        private readonly MarketResolver $resolver,
        private readonly MarketConfigurator $configurator,
        private readonly Application $app,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $context = $this->resolver->resolve($request);

        $this->app->instance(MarketContext::class, $context);
        $this->configurator->apply($context);

        return $next($request);
    }
}
