<?php

namespace App\Http\Controllers\Partner;

use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shop\Models\Vendor;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class SettingsController extends Controller
{
    public function edit(Request $request): View
    {
        return view('partner.settings', [
            'restaurant' => $this->vendor($request),
            'currency' => (string) config('atutu.shop.currency', 'MMK'),
        ]);
    }

    public function update(Request $request, AuditLogger $audit): RedirectResponse
    {
        $vendor = $this->vendor($request);

        $validated = $request->validate([
            'accepts_orders' => ['nullable', 'boolean'],
            'preparation_minutes' => ['nullable', 'integer', 'min:0', 'max:240'],
            'min_order_amount' => ['nullable', 'integer', 'min:0', 'max:10000000'],
            'pickup_enabled' => ['nullable', 'boolean'],
            'delivery_enabled' => ['nullable', 'boolean'],
            'shipping_fee' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'free_shipping_threshold' => ['nullable', 'integer', 'min:0', 'max:10000000'],
            'delivery_minutes' => ['nullable', 'integer', 'min:1', 'max:240'],
            'cuisines' => ['nullable', 'string', 'max:255'],
            'delivery_note' => ['nullable', 'string', 'max:500'],
        ]);

        foreach ([
            'preparation_minutes',
            'min_order_amount',
            'shipping_fee',
            'free_shipping_threshold',
            'delivery_minutes',
            'delivery_note',
        ] as $field) {
            if (array_key_exists($field, $validated)) {
                $vendor->{$field} = $validated[$field];
            }
        }

        $vendor->accepts_orders = (bool) ($validated['accepts_orders'] ?? false);
        $vendor->pickup_enabled = (bool) ($validated['pickup_enabled'] ?? false);
        $vendor->delivery_enabled = (bool) ($validated['delivery_enabled'] ?? false);

        if (! $vendor->pickup_enabled && ! $vendor->delivery_enabled) {
            throw ValidationException::withMessages([
                'pickup_enabled' => ['Enable pickup or delivery so customers can order.'],
            ]);
        }

        if (array_key_exists('cuisines', $validated)) {
            $vendor->cuisines = collect(explode(',', (string) $validated['cuisines']))
                ->map(fn (string $cuisine): string => trim($cuisine))
                ->filter()
                ->unique()
                ->take(10)
                ->values()
                ->all();
        }

        $vendor->save();

        $audit->log('partner.settings_updated', $request->user(), $vendor, [
            'accepts_orders' => $vendor->accepts_orders,
            'delivery_minutes' => $vendor->delivery_minutes,
        ]);

        return back()->with('status', 'Restaurant settings saved.');
    }

    public function toggleAccepting(Request $request, AuditLogger $audit): RedirectResponse
    {
        $vendor = $this->vendor($request);

        $vendor->forceFill(['accepts_orders' => ! $vendor->accepts_orders])->save();

        $audit->log('partner.accepting_toggled', $request->user(), $vendor, [
            'accepts_orders' => $vendor->accepts_orders,
        ]);

        return back()->with('status', $vendor->accepts_orders
            ? 'Kitchen reopened. New orders can come in.'
            : 'Kitchen paused. Customers can still browse the menu.');
    }

    private function vendor(Request $request): Vendor
    {
        $vendor = $request->attributes->get('restaurant');

        if ($vendor instanceof Vendor) {
            return $vendor;
        }

        $vendor = $request->user()?->vendor()->first();

        abort_unless($vendor instanceof Vendor, 403);

        return $vendor;
    }
}
