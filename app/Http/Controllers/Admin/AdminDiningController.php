<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\InteractsWithAdminPanel;
use App\Http\Controllers\Admin\Concerns\ManagesCatalogInputs;
use App\Modules\Dining\Models\DiningReservation;
use App\Modules\Dining\Models\DiningTable;
use App\Modules\Dining\Models\DiningVenue;
use App\Modules\Dining\Services\DiningReservationService;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class AdminDiningController extends Controller
{
    use InteractsWithAdminPanel;
    use ManagesCatalogInputs;

    public function index(Request $request): View
    {
        $stats = [
            'venues' => DiningVenue::query()->count(),
            'published' => DiningVenue::query()->published()->count(),
            'tables' => DiningTable::query()->where('is_active', true)->count(),
            'reservations' => DiningReservation::query()->count(),
            'upcoming' => DiningReservation::query()
                ->whereIn('status', [DiningReservation::STATUS_CONFIRMED, DiningReservation::STATUS_SEATED])
                ->whereDate('reservation_date', '>=', now()->toDateString())
                ->count(),
            'deposits' => (int) DiningReservation::query()
                ->where('status', '!=', DiningReservation::STATUS_CANCELLED)
                ->sum('total'),
        ];

        $venues = DiningVenue::query()
            ->withCount(['tables' => fn ($query) => $query->where('is_active', true), 'reservations'])
            ->latest('id')
            ->limit(40)
            ->get();

        $reservations = DiningReservation::query()
            ->with(['venue', 'table', 'guest'])
            ->latest('id')
            ->limit(40)
            ->get();

        return view('admin.dining.index', [
            'stats' => $stats,
            'venues' => $venues,
            'reservations' => $reservations,
            'statuses' => DiningVenue::STATUSES,
        ]);
    }

    public function storeVenue(Request $request): RedirectResponse
    {
        $validated = $this->validateVenue($request);
        $validated['slug'] = $this->uniqueSlug($validated['slug'] ?? $validated['name'], DiningVenue::class);
        $validated['published_at'] = $validated['status'] === DiningVenue::STATUS_PUBLISHED ? now() : null;

        $venue = DiningVenue::query()->create($validated);

        $this->syncTables($venue, (string) $request->input('tables', ''));

        return redirect()->route('admin.dining.index')->with('status', 'Restaurant created.');
    }

    public function storeTable(Request $request, DiningVenue $venue): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'capacity' => ['required', 'integer', 'min:1', 'max:50'],
            'area' => ['nullable', 'string', 'max:80'],
        ]);

        $venue->tables()->create([
            'name' => $validated['name'],
            'capacity' => (int) $validated['capacity'],
            'area' => $validated['area'] ?? null,
            'is_active' => true,
            'position' => (int) $venue->tables()->max('position') + 1,
        ]);

        return redirect()->route('admin.dining.index')->with('status', 'Table added.');
    }

    public function venueStatus(Request $request, DiningVenue $venue): RedirectResponse
    {
        $validated = $request->validate([
            'status' => ['required', Rule::in(DiningVenue::STATUSES)],
        ]);

        $venue->forceFill([
            'status' => $validated['status'],
            'published_at' => $validated['status'] === DiningVenue::STATUS_PUBLISHED ? ($venue->published_at ?? now()) : null,
        ])->save();

        return redirect()->route('admin.dining.index')->with('status', 'Restaurant status updated.');
    }

    public function cancelReservation(Request $request, DiningReservation $reservation, DiningReservationService $dining): RedirectResponse
    {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:300'],
        ]);

        $dining->cancel($reservation, $request->user(), $validated['reason'] ?? null, true);

        return redirect()->route('admin.dining.index')->with('status', 'Reservation cancelled and refunded.');
    }

    public function seatReservation(Request $request, DiningReservation $reservation, DiningReservationService $dining): RedirectResponse
    {
        $dining->seat($reservation, $request->user());

        return redirect()->route('admin.dining.index')->with('status', 'Reservation seated.');
    }

    public function completeReservation(Request $request, DiningReservation $reservation, DiningReservationService $dining): RedirectResponse
    {
        $dining->complete($reservation, $request->user());

        return redirect()->route('admin.dining.index')->with('status', 'Reservation completed and settled.');
    }

    /**
     * @return array<string, mixed>
     */
    private function validateVenue(Request $request): array
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'slug' => ['nullable', 'string', 'max:140', 'alpha_dash'],
            'cuisine' => ['required', 'string', 'max:80'],
            'description' => ['nullable', 'string', 'max:5000'],
            'address' => ['required', 'string', 'max:255'],
            'city' => ['required', 'string', 'max:120'],
            'area' => ['nullable', 'string', 'max:120'],
            'phone' => ['nullable', 'string', 'max:30'],
            'price_level' => ['required', 'integer', 'between:1,4'],
            'deposit_amount' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'amenities' => ['nullable', 'string', 'max:2000'],
            'images' => ['nullable', 'string', 'max:5000'],
            'cover_image_url' => ['nullable', 'url', 'max:500'],
            'provider_user_id' => ['nullable', 'integer', 'exists:users,id'],
            'status' => ['required', Rule::in(DiningVenue::STATUSES)],
            'is_featured' => ['nullable', 'boolean'],
        ]);

        $validated['amenities'] = $this->linesToArray($validated['amenities'] ?? null);
        $validated['images'] = $this->linesToArray($validated['images'] ?? null);
        $validated['deposit_amount'] = (int) ($validated['deposit_amount'] ?? 0);
        $validated['is_featured'] = $request->boolean('is_featured');
        $validated['currency'] = (string) config('atutu.dining.currency', 'MMK');

        return $validated;
    }

    private function syncTables(DiningVenue $venue, string $tables): void
    {
        $position = 0;

        foreach (preg_split('/[\r\n]+/', $tables) ?: [] as $line) {
            if (trim($line) === '') {
                continue;
            }

            [$name, $capacity] = array_pad(array_map('trim', explode(':', $line, 2)), 2, '2');

            if ($name === '') {
                continue;
            }

            $venue->tables()->create([
                'name' => mb_substr($name, 0, 80),
                'capacity' => max(1, (int) $capacity),
                'is_active' => true,
                'position' => $position++,
            ]);
        }
    }
}
