<?php

namespace App\Modules\Suite\Http\Controllers;

use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\SuiteAccess;
use App\Modules\Suite\Support\SuiteApps;
use App\Modules\Suite\Support\SuiteContext;
use App\Modules\Suite\Support\SuiteSubjects;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/**
 * The plumbing every platform endpoint shares.
 *
 * The tenant comes from the workspace the middleware resolved, never from the
 * payload, and the app a subject belongs to comes from the registry rather than
 * from the caller — so an endpoint that files a note against a ticket asks
 * Desk's role floor, not whatever app header was sent.
 */
abstract class SuitePrimitiveController extends Controller
{
    protected function workspace(SuiteContext $context): SuiteWorkspace
    {
        return $context->workspace();
    }

    /**
     * Clear the role floor of the app that owns the subject being touched.
     */
    protected function gate(SuiteContext $context, string $token, string $action = SuiteAccess::ACTION_WRITE): SuiteWorkspace
    {
        abort_unless(SuiteSubjects::has($token), 422, 'That kind of record has no platform layer of its own.');

        $context->require(SuiteSubjects::app($token), $action);

        return $context->workspace();
    }

    /**
     * Clear the floor of an app named directly, for the surfaces that list a
     * catalogue rather than one record.
     */
    protected function gateApp(SuiteContext $context, string $app, string $action = SuiteAccess::ACTION_READ): SuiteWorkspace
    {
        abort_unless(SuiteApps::has($app), 404, 'That is not a suite app.');

        $context->require($app, $action);

        return $context->workspace();
    }

    /**
     * A row of a subject table, already proven to be this workspace's.
     */
    protected function subject(SuiteContext $context, string $token, mixed $id): Model
    {
        abort_unless(SuiteSubjects::has($token), 422, 'That kind of record has no platform layer of its own.');

        return SuiteSubjects::found($context->workspace(), $token, (int) $id);
    }

    protected function perPage(Request $request, int $default = 100): int
    {
        $validated = $request->validate([
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        return min(100, max(1, (int) ($validated['per_page'] ?? $default)));
    }

    /**
     * @param  LengthAwarePaginator<int, Model>  $rows
     * @param  callable(Model): array<string, mixed>  $present
     * @return array<string, mixed>
     */
    protected function page($rows, callable $present, array $meta = []): array
    {
        return [
            'data' => array_map($present, $rows->items()),
            'meta' => array_merge([
                'total' => $rows->total(),
                'page' => $rows->currentPage(),
                'per_page' => $rows->perPage(),
                'has_more' => $rows->hasMorePages(),
            ], $meta),
        ];
    }
}
