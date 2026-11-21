<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\InteractsWithAdminPanel;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Trade\Models\TradeOrganization;
use App\Modules\Trade\Models\TradeRiskFlag;
use App\Modules\Trade\Models\TradeSanctionsEntry;
use App\Modules\Trade\Models\TradeScreeningResult;
use App\Modules\Trade\Services\RiskService;
use App\Modules\Trade\Services\SanctionsService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class AdminTradeRiskController extends Controller
{
    use InteractsWithAdminPanel;

    public function __construct(
        private readonly RiskService $risk,
        private readonly SanctionsService $sanctions,
    ) {}

    public function index(Request $request): View
    {
        $status = (string) $request->query('status', TradeRiskFlag::STATUS_OPEN);
        $severity = (string) $request->query('severity', 'all');
        $signal = (string) $request->query('signal', 'all');

        if (! in_array($status, [...TradeRiskFlag::STATUSES, 'all'], true)) {
            $status = TradeRiskFlag::STATUS_OPEN;
        }

        if (! in_array($severity, [...TradeRiskFlag::SEVERITIES, 'all'], true)) {
            $severity = 'all';
        }

        if (! in_array($signal, [...TradeRiskFlag::SIGNALS, 'all'], true)) {
            $signal = 'all';
        }

        $flags = $this->risk->queue([
            'status' => $status === 'all' ? null : $status,
            'severity' => $severity === 'all' ? null : $severity,
            'signal' => $signal === 'all' ? null : $signal,
            'limit' => 25,
        ])->withQueryString();

        $stats = $this->risk->summary() + [
            'sanctions_entries' => TradeSanctionsEntry::query()->active()->count(),
            'screening_pending' => TradeScreeningResult::query()->flagged()->count(),
        ];

        return view('admin.trades.risk', compact('flags', 'status', 'severity', 'signal', 'stats'));
    }

    public function resolve(Request $request, TradeRiskFlag $flag, AuditLogger $audit): RedirectResponse
    {
        $validated = $request->validate([
            'status' => ['required', Rule::in([TradeRiskFlag::STATUS_CLEARED, TradeRiskFlag::STATUS_CONFIRMED])],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $this->risk->resolve($request->user(), $flag, $validated['status'], $validated['note'] ?? null);

        $audit->log('admin.trade_risk_resolved', $request->user(), $flag, [
            'status' => $flag->status,
            'signal' => $flag->signal,
        ]);

        return back()->with('status', 'Risk flag #'.$flag->id.' marked '.$flag->status.'.');
    }

    public function sanctions(Request $request): View
    {
        $search = trim((string) $request->query('q'));
        $term = $search === '' ? null : '%'.str_replace(['%', '_'], ['\\%', '\\_'], $search).'%';

        $entries = TradeSanctionsEntry::query()
            ->when($term !== null, fn (Builder $query) => $query->where(fn (Builder $inner) => $inner
                ->where('name', 'like', $term)
                ->orWhere('normalized_name', 'like', $term)
                ->orWhere('reference', 'like', $term)))
            ->orderByDesc('is_active')
            ->orderBy('name')
            ->paginate(25)
            ->withQueryString();

        $results = TradeScreeningResult::query()
            ->with(['organization', 'matchedEntry', 'screener'])
            ->flagged()
            ->latest('id')
            ->limit(25)
            ->get();

        $stats = [
            'active' => TradeSanctionsEntry::query()->active()->count(),
            'total' => TradeSanctionsEntry::query()->count(),
            'potential' => TradeScreeningResult::query()->where('status', TradeScreeningResult::STATUS_POTENTIAL)->count(),
            'confirmed' => TradeScreeningResult::query()->where('status', TradeScreeningResult::STATUS_CONFIRMED)->count(),
        ];

        return view('admin.trades.sanctions', compact('entries', 'results', 'search', 'stats'));
    }

    public function storeSanction(Request $request, AuditLogger $audit): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:200'],
            'aliases' => ['nullable', 'string', 'max:2000'],
            'country_code' => ['nullable', 'string', 'size:2'],
            'list_source' => ['required', 'string', 'max:80'],
            'reference' => ['nullable', 'string', 'max:120'],
        ]);

        $aliases = collect(explode(',', (string) ($validated['aliases'] ?? '')))
            ->map(fn ($alias) => trim($alias))
            ->filter()
            ->values()
            ->all();

        $entry = TradeSanctionsEntry::query()->create([
            'name' => $validated['name'],
            'normalized_name' => TradeSanctionsEntry::normalize($validated['name']),
            'aliases' => $aliases === [] ? null : $aliases,
            'country_code' => isset($validated['country_code']) ? strtoupper($validated['country_code']) : null,
            'list_source' => $validated['list_source'],
            'reference' => $validated['reference'] ?? null,
            'is_active' => true,
            'created_by' => $request->user()->id,
        ]);

        $audit->log('admin.trade_sanctions_created', $request->user(), $entry, [
            'name' => $entry->name,
        ]);

        return back()->with('status', 'Sanctions entry "'.$entry->name.'" added.');
    }

    public function toggleSanction(Request $request, TradeSanctionsEntry $entry, AuditLogger $audit): RedirectResponse
    {
        $entry->forceFill(['is_active' => ! $entry->is_active])->save();

        $audit->log('admin.trade_sanctions_toggled', $request->user(), $entry, [
            'is_active' => $entry->is_active,
        ]);

        return back()->with('status', 'Sanctions entry '.( $entry->is_active ? 'activated' : 'deactivated').'.');
    }

    public function screenOrganization(Request $request, TradeOrganization $organization, AuditLogger $audit): RedirectResponse
    {
        $result = $this->sanctions->screenOrganization($request->user(), $organization);

        $audit->log('admin.trade_organization_screened', $request->user(), $organization, [
            'status' => $result->status,
            'score' => $result->score,
        ]);

        return back()->with('status', $organization->name.' screened: '.$result->status.'.');
    }

    public function reviewScreening(Request $request, TradeScreeningResult $result, AuditLogger $audit): RedirectResponse
    {
        $validated = $request->validate([
            'status' => ['required', Rule::in([
                TradeScreeningResult::STATUS_CLEAR,
                TradeScreeningResult::STATUS_CONFIRMED,
            ])],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $this->sanctions->review($request->user(), $result, $validated['status'], $validated['note'] ?? null);

        $audit->log('admin.trade_screening_reviewed', $request->user(), $result, [
            'status' => $result->status,
        ]);

        return back()->with('status', 'Screening #'.$result->id.' marked '.$result->status.'.');
    }
}
