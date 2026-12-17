<?php

namespace App\Modules\Crm\Http\Controllers;

use App\Modules\Authorization\Support\PermissionCatalog;
use App\Modules\Authorization\Support\PermissionResolver;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Suite\Models\SuiteWorkspace;
use App\Modules\Suite\Support\SuiteAccess;
use App\Modules\Suite\Support\SuiteApps;
use App\Modules\Suite\Support\SuiteContext;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * The plumbing every CRM endpoint shares.
 *
 * The tenant comes from the workspace the middleware resolved, never from the
 * payload, and a lookup is scoped to it before it is keyed — so an id typed by
 * hand answers 404 instead of showing another company's pipeline.
 */
abstract class CrmController extends Controller
{
    protected function authorize(SuiteContext $context, string $action = SuiteAccess::ACTION_WRITE): SuiteWorkspace
    {
        $context->require(SuiteApps::CRM, $action);

        return $context->workspace();
    }

    /**
     * The seat floor for an action, then what this workspace granted for it.
     *
     * A CRM action is named by one permission key (`leads.convert`, `leads.export`)
     * so a manager can narrow who converts without rebuilding the role tiers — and
     * so the day a key is added to the catalogue changes nothing for a workspace
     * that has not opened the permissions screen. See PermissionResolver::permits.
     */
    protected function allow(
        SuiteContext $context,
        string $key,
        string $action = SuiteAccess::ACTION_WRITE,
    ): SuiteWorkspace {
        $workspace = $this->authorize($context, $action);
        $member = $context->member();

        abort_unless(
            app(PermissionResolver::class)->permits($member, SuiteApps::CRM, $key),
            403,
            sprintf('Your workspace does not allow you to %s.', lcfirst(PermissionCatalog::label(SuiteApps::CRM, $key))),
        );

        return $workspace;
    }

    /**
     * @template T of Model
     *
     * @param  class-string<T>  $model
     * @return T
     */
    protected function find(SuiteContext $context, string $model, int $id, string $missing): Model
    {
        $row = $model::query()
            ->where('workspace_id', $context->id())
            ->whereKey($id)
            ->first();

        abort_if($row === null, 404, $missing);

        return $row;
    }

    /**
     * A window includes both of its days; the default is the running month.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    protected function period(Request $request): array
    {
        $to = $this->day($request, 'to') ?? Carbon::today();
        $from = $this->day($request, 'from') ?? $to->copy()->startOfMonth();

        return [$from->startOfDay(), $to->endOfDay()];
    }

    protected function day(Request $request, string $key): ?Carbon
    {
        $value = $request->input($key);

        if ($value === null || $value === '') {
            return null;
        }

        $validated = $request->validate([$key => ['date']]);

        return Carbon::parse((string) $validated[$key])->startOfDay();
    }

    protected function perPage(Request $request, int $default = 100): int
    {
        $validated = $request->validate([
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);

        return (int) ($validated['per_page'] ?? $default);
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

    /**
     * A `%` typed into a search box is text, not a wildcard.
     */
    protected function like(?string $term): ?string
    {
        return $term === null
            ? null
            : '%'.str_replace(['%', '_'], ['\%', '\_'], $term).'%';
    }
}
