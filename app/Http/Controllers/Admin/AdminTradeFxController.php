<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\InteractsWithAdminPanel;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Trade\Models\TradeFxRate;
use App\Modules\Trade\Models\TradeSignatureRequest;
use App\Modules\Trade\Services\FxService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class AdminTradeFxController extends Controller
{
    use InteractsWithAdminPanel;

    public function __construct(private readonly FxService $fx) {}

    public function index(): View
    {
        $rates = TradeFxRate::query()
            ->with('creator')
            ->orderByDesc('is_active')
            ->orderByDesc('effective_at')
            ->limit(60)
            ->get();

        $signatures = TradeSignatureRequest::query()
            ->with(['contract', 'signerOrg', 'signerUser'])
            ->latest('id')
            ->limit(25)
            ->get();

        $stats = [
            'active_rates' => TradeFxRate::query()->active()->count(),
            'pairs' => $this->fx->latest()->count(),
            'signatures_open' => TradeSignatureRequest::query()->open()->count(),
            'signatures_signed' => TradeSignatureRequest::query()
                ->where('status', TradeSignatureRequest::STATUS_SIGNED)
                ->count(),
            'max_spread_bps' => (int) config('atutu.trades.fx.max_spread_bps', 500),
            'webhook_ready' => filled(config('atutu.trades.esign.webhook_secret')),
            'providers' => (array) config('atutu.trades.esign.providers', []),
        ];

        return view('admin.trades.fx', compact('rates', 'signatures', 'stats'));
    }

    public function storeRate(Request $request, AuditLogger $audit): RedirectResponse
    {
        $validated = $request->validate([
            'base_currency' => ['required', 'string', 'size:3'],
            'quote_currency' => ['required', 'string', 'size:3'],
            'rate' => ['required', 'numeric', 'gt:0'],
            'source' => ['nullable', 'string', 'max:80'],
            'effective_at' => ['nullable', 'date'],
            'expires_at' => ['nullable', 'date', 'after:effective_at'],
        ]);

        $rate = $this->fx->upsert($request->user(), [
            'base_currency' => $validated['base_currency'],
            'quote_currency' => $validated['quote_currency'],
            'rate' => $validated['rate'],
            'source' => $validated['source'] ?? 'manual',
            'effective_at' => $validated['effective_at'] ?? null,
            'expires_at' => $validated['expires_at'] ?? null,
        ]);

        $audit->log('admin.trade_fx_rate_published', $request->user(), $rate, [
            'pair' => $rate->base_currency.'/'.$rate->quote_currency,
            'rate' => (float) $rate->rate,
        ]);

        return back()->with('status', 'Rate '.$rate->base_currency.'/'.$rate->quote_currency.' published.');
    }

    public function deactivateRate(Request $request, TradeFxRate $rate, AuditLogger $audit): RedirectResponse
    {
        $rate->forceFill(['is_active' => false])->save();

        $audit->log('admin.trade_fx_rate_deactivated', $request->user(), $rate, [
            'pair' => $rate->base_currency.'/'.$rate->quote_currency,
        ]);

        return back()->with('status', 'Rate '.$rate->base_currency.'/'.$rate->quote_currency.' deactivated.');
    }
}
