<?php

namespace App\Modules\Suite\Screens;

use App\Modules\Suite\Support\SuiteAccess;
use App\Modules\Suite\Support\SuiteApps;
use App\Modules\Suite\Support\SuiteContext;
use App\Modules\Suite\Support\SuitePages;
use App\Modules\Wallet\Support\Money;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The base every browser screen of a suite app is built on.
 *
 * A screen never runs a query of its own. It calls the endpoint the mobile client
 * calls and hands the same array to Blade, so a desk and a phone cannot disagree
 * about what a seat is allowed to see — and the tenant, the role floor and the
 * filters are validated by one piece of code rather than two.
 *
 * The read layer is reached by method name, which is also why a screen must not
 * invent a parameter an endpoint does not accept: the endpoint validates the live
 * request, so an unlisted key is ignored and a mistyped one fails there.
 */
abstract class SuiteScreen
{
    protected SuiteContext $context;

    protected Request $request;

    protected string $currency = 'MMK';

    /**
     * The app slug these screens belong to.
     */
    abstract public function app(): string;

    /**
     * The page's view, chosen by the key `SuitePages` lists for this app.
     */
    abstract public function page(string $page): View;

    final public function handle(Request $request, SuiteContext $context, string $page): View
    {
        $this->request = $request;
        $this->context = $context;
        $this->currency = $context->workspace()->currencyCode();

        return $this->page($page);
    }

    /**
     * Ask an endpoint for its payload and take the array back out of the response.
     *
     * @param  class-string  $controller
     * @param  array<string, mixed>  $named  route-style scalars the method wants
     * @return array<string, mixed>
     */
    protected function read(string $controller, string $method, array $named = []): array
    {
        $reply = app()->call([app($controller), $method], $named);

        return $reply instanceof JsonResponse ? (array) $reply->getData(true) : (array) $reply;
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function rows(array $payload): array
    {
        return array_values(array_map(
            static fn ($row): array => (array) $row,
            (array) ($payload['data'] ?? []),
        ));
    }

    /**
     * @return array<string, mixed>
     */
    protected function meta(array $payload): array
    {
        return (array) ($payload['meta'] ?? []);
    }

    /**
     * The page's own view, with the facts every suite screen shows in its head.
     *
     * @param  array<string, mixed>  $vars
     */
    protected function view(string $page, array $vars = []): View
    {
        $app = $this->app();

        return view('suite.app.'.$app.'.'.$page, $vars + [
            'app' => $app,
            'appName' => SuiteApps::name($app),
            'page' => $page,
            'pageTitle' => SuitePages::name($app, $page),
            'workspace' => $this->context->workspace(),
            'member' => $this->context->member(),
            'currency' => $this->currency,
            'canWrite' => SuiteAccess::allows($this->context->member(), $app, SuiteAccess::ACTION_WRITE),
            'canManage' => SuiteAccess::allows($this->context->member(), $app, SuiteAccess::ACTION_MANAGE),
            'query' => trim((string) $this->request->query('q')),
        ]);
    }

    /* ------------------------------------------------------------------
     * The few shapes every page repeats, so a screen reads as its data
     * rather than as string handling.
     * ------------------------------------------------------------------ */

    protected function money(int|float|null $amount, ?string $currency = null): string
    {
        return Money::label($currency ?? $this->currency).' '.number_format((float) ($amount ?? 0));
    }

    protected function count(int|float|null $value): string
    {
        return number_format((float) ($value ?? 0));
    }

    /**
     * A date as the desk reads it; an empty one as a dash rather than a blank cell.
     */
    protected function day(?string $date): string
    {
        if ($date === null || $date === '' || $date === 'null') {
            return '—';
        }

        $stamp = strtotime(substr($date, 0, 10));

        return $stamp === false ? $date : date('j M Y', $stamp);
    }

    protected function dateTime(?string $at): string
    {
        if ($at === null || $at === '') {
            return '—';
        }

        $stamp = strtotime($at);

        return $stamp === false ? $at : date('j M Y, G:i', $stamp);
    }

    /**
     * Words from the data, never a colour a human has to interpret: the same helper
     * turns `in_progress` into `In progress` and `sell_out` into `Sell out`.
     */
    protected function words(?string $key): string
    {
        $key = trim((string) $key);

        if ($key === '') {
            return '—';
        }

        return str_replace('_', ' ', $key) === $key ? $key : ucwords(str_replace('_', ' ', $key));
    }

    /**
     * The pill a status deserves. Kept to the four the reference uses so a row reads
     * the same in Books, CRM and Desk.
     */
    protected function tone(?string $status): string
    {
        return match (true) {
            in_array($status, ['paid', 'won', 'approved', 'active', 'posted', 'closed', 'resolved', 'published', 'matched', 'redeemed', 'filed', 'completed', 'yes'], true) => 'ok',
            in_array($status, ['draft', 'pending', 'estimated', 'in_progress', 'sent', 'unfiled', 'uncleared', 'paused', 'open'], true) => 'warn',
            in_array($status, ['void', 'overdue', 'lost', 'rejected', 'failed', 'breached', 'forfeited', 'suspended', 'archived', 'offboarded', 'on_leave'], true) => 'bad',
            default => 'gray',
        };
    }

    /**
     * A filter control the endpoint actually accepts, drawn as one of the reference's
     * small selects. `options` is value => label.
     *
     * @param  array<string, string>  $options
     * @return array<string, mixed>
     */
    protected function select(string $name, string $label, string $current, array $options): array
    {
        return [
            'name' => $name,
            'label' => $label,
            'value' => $current,
            'options' => $options,
        ];
    }

    /**
     * Where the next link should land: this page's own query with one key changed.
     *
     * @param  array<string, mixed>  $params
     */
    protected function url(array $params = []): string
    {
        return $this->pageUrl((string) ($this->request->route('page') ?: SuitePages::default($this->app())), $params);
    }

    /**
     * @param  array<string, mixed>  $params
     */
    protected function pageUrl(string $page, array $params = []): string
    {
        $query = array_filter(array_merge(
            array_diff_key($this->request->query(), array_flip(['page', 'workspace'])),
            $params,
        ), static fn ($value): bool => $value !== null && $value !== '');

        return route('suite.app.page', ['app' => $this->app(), 'page' => $page])
            .($query === [] ? '' : '?'.http_build_query($query));
    }

    /**
     * One record's own screen. It is reached under the list that found it, so the
     * module menu and the browser's Back both stay on the page the person came from.
     *
     * @param  array<string, mixed>  $params
     */
    protected function recordUrl(string $page, int|string $record, array $params = []): string
    {
        $query = array_filter(array_merge(
            array_diff_key($this->request->query(), array_flip(['page', 'workspace'])),
            $params,
        ), static fn ($value): bool => $value !== null && $value !== '');

        return route('suite.app.record', ['app' => $this->app(), 'page' => $page, 'record' => $record])
            .($query === [] ? '' : '?'.http_build_query($query));
    }

    /**
     * The pager's own arithmetic, shared by every list so the footer never disagrees
     * with the rows above it.
     *
     * @return array<string, mixed>
     */
    protected function pager(array $meta, int $perPage = 25): array
    {
        $total = (int) ($meta['total'] ?? 0);
        $per = (int) ($meta['per_page'] ?? $perPage) ?: $perPage;
        $page = max(1, (int) ($meta['page'] ?? 1));
        $pages = (int) max(1, ceil($total / $per));

        return [
            'total' => $total,
            'page' => $page,
            'pages' => $pages,
            'per_page' => $per,
            'from' => $total === 0 ? 0 : (($page - 1) * $per) + 1,
            'to' => $total === 0 ? 0 : min($total, $page * $per),
            'prev' => $page > 1 ? $this->url(['page' => $page - 1]) : null,
            'next' => $page < $pages ? $this->url(['page' => $page + 1]) : null,
            'sizes' => array_map(fn (int $size): array => [
                'value' => (string) $size,
                'label' => $size.' a page',
                'url' => $this->url(['per_page' => $size, 'page' => 1]),
                'current' => $size === $per,
            ], [10, 25, 50, 100]),
        ];
    }
}
