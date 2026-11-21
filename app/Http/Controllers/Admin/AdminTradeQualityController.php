<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\InteractsWithAdminPanel;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Trade\Models\TradeInspection;
use App\Modules\Trade\Models\TradeInspectionProvider;
use App\Modules\Trade\Models\TradeOrganization;
use App\Modules\Trade\Models\TradeSampleRequest;
use App\Modules\Trade\Support\TradeMoney;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class AdminTradeQualityController extends Controller
{
    use InteractsWithAdminPanel;

    public function index(Request $request): View
    {
        $providers = TradeInspectionProvider::query()
            ->with('organization')
            ->withCount('inspections')
            ->orderByDesc('is_active')
            ->orderBy('name')
            ->get();

        $samples = TradeSampleRequest::query()
            ->with(['buyerOrg', 'supplierOrg', 'product'])
            ->latest('id')
            ->limit(25)
            ->get();

        $inspections = TradeInspection::query()
            ->with(['order', 'provider.organization'])
            ->latest('id')
            ->limit(25)
            ->get();

        $stats = [
            'providers' => $providers->where('is_active', true)->count(),
            'samples_open' => TradeSampleRequest::query()->open()->count(),
            'samples_total' => TradeSampleRequest::query()->count(),
            'inspections_open' => TradeInspection::query()->open()->count(),
            'inspections_total' => TradeInspection::query()->count(),
        ];

        $organizations = TradeOrganization::query()
            ->active()
            ->where('kind', '!=', TradeOrganization::KIND_GOVERNMENT)
            ->orderBy('name')
            ->limit(100)
            ->get(['id', 'name']);

        return view('admin.trades.quality', compact('providers', 'samples', 'inspections', 'stats', 'organizations'));
    }

    public function storeProvider(Request $request, AuditLogger $audit): RedirectResponse
    {
        $validated = $request->validate([
            'organization_id' => ['required', 'integer', 'min:1'],
            'name' => ['required', 'string', 'max:160'],
            'coverage' => ['nullable', 'string', 'max:500'],
            'base_fee' => ['required', 'integer', 'min:0'],
            'currency' => ['nullable', 'string', 'size:3'],
        ]);

        $organization = TradeOrganization::query()->findOrFail($validated['organization_id']);
        $currency = TradeMoney::currency($validated['currency'] ?? null);

        $coverage = collect(explode(',', (string) ($validated['coverage'] ?? '')))
            ->map(fn ($code) => strtoupper(trim($code)))
            ->filter(fn (string $code) => strlen($code) === 2)
            ->unique()
            ->values()
            ->all();

        $provider = TradeInspectionProvider::query()->updateOrCreate(
            ['organization_id' => $organization->id],
            [
                'name' => $validated['name'],
                'coverage' => $coverage === [] ? null : $coverage,
                'base_fee' => (int) $validated['base_fee'],
                'currency' => $currency,
                'currency_exponent' => TradeMoney::exponent($currency),
                'is_active' => true,
                'created_by' => $request->user()->id,
            ],
        );

        $audit->log('admin.trade_inspection_provider_saved', $request->user(), $provider, [
            'organization_id' => $organization->id,
        ]);

        return back()->with('status', 'Inspection provider "'.$provider->name.'" saved.');
    }

    public function toggleProvider(Request $request, TradeInspectionProvider $provider, AuditLogger $audit): RedirectResponse
    {
        $provider->forceFill(['is_active' => ! $provider->is_active])->save();

        $audit->log('admin.trade_inspection_provider_toggled', $request->user(), $provider, [
            'is_active' => $provider->is_active,
        ]);

        return back()->with('status', 'Provider "'.$provider->name.'" '.($provider->is_active ? 'activated' : 'deactivated').'.');
    }
}
