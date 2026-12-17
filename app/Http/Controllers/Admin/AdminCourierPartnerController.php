<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\InteractsWithAdminPanel;
use App\Modules\Delivery\Models\CourierPartner;
use App\Modules\Delivery\Models\Delivery;
use App\Modules\Delivery\Services\CourierPartnerService;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminCourierPartnerController extends Controller
{
    use InteractsWithAdminPanel;

    public function index(Request $request): View
    {
        $filters = $this->filters($request);

        [$rows, $stats] = $this->listing($request, $filters, true);

        return view('admin.delivery.couriers', [
            'partners' => $rows,
            'stats' => $stats,
            'search' => $filters['q'],
            'status' => $filters['status'],
            'sort' => $filters['sort'],
        ]);
    }

    public function review(
        Request $request,
        CourierPartner $partner,
        CourierPartnerService $partners,
        AuditLogger $audit,
    ): RedirectResponse {
        $validated = $request->validate([
            'action' => ['required', Rule::in(['approve', 'reject', 'suspend', 'reactivate'])],
            'note' => ['nullable', 'string', 'max:500', 'required_if:action,reject'],
        ]);

        $partner = $partners->review(
            $partner,
            $request->user(),
            $validated['action'],
            $validated['note'] ?? null,
        );

        $audit->log('admin.courier_partner_reviewed', $request->user(), $partner, [
            'action' => $validated['action'],
            'status' => $partner->status,
            'note' => $validated['note'] ?? null,
        ]);

        return back()->with('status', 'Courier partner "'.$partner->name.'" is now '.$partner->status.'.');
    }

    public function export(Request $request, AuditLogger $audit): StreamedResponse
    {
        $filters = $this->filters($request);
        [$rows] = $this->listing($request, $filters, false);

        $audit->log('admin.courier_partners_exported', $request->user(), null, $filters);

        return $this->csvDownload(
            'atutu-courier-partners-'.now()->format('Ymd-His').'.csv',
            ['ID', 'Partner', 'Status', 'Owner', 'Owner phone', 'Business', 'Business status', 'Partner phone', 'Base fee', 'Per kg', 'Per km', 'Deliveries', 'Review note', 'Applied'],
            $rows->map(fn (CourierPartner $partner) => [
                $partner->id,
                $partner->name,
                $partner->status,
                $partner->user?->displayName(),
                $partner->user?->phone,
                $partner->vendor?->name,
                $partner->vendor?->status,
                $partner->phone,
                $partner->base_fee,
                $partner->per_kg,
                $partner->per_km,
                (int) $partner->deliveries_count,
                $partner->review_note,
                optional($partner->created_at)->toDateTimeString(),
            ]),
        );
    }

    /**
     * @param  array{q: string, status: string, sort: string}  $filters
     * @return array{0: LengthAwarePaginator|iterable<int, CourierPartner>, 1: array<string, int>}
     */
    private function listing(Request $request, array $filters, bool $paginate): array
    {
        $query = CourierPartner::query()
            ->with(['user', 'vendor'])
            ->withCount('deliveries')
            ->when($filters['q'] !== '', function (Builder $query) use ($filters): void {
                $term = '%'.addcslashes($filters['q'], '%_\\').'%';

                $query->where(function (Builder $query) use ($term): void {
                    $query->where('name', 'like', $term)
                        ->orWhere('phone', 'like', $term)
                        ->orWhereHas('vendor', fn (Builder $vendor) => $vendor->where('name', 'like', $term))
                        ->orWhereHas('user', function (Builder $user) use ($term): void {
                            $user->where('name', 'like', $term)->orWhere('phone', 'like', $term);
                        });
                });
            })
            ->when($filters['status'] !== 'all', fn (Builder $query) => $query->where('status', $filters['status']))
            ->when($filters['sort'] === 'oldest', fn (Builder $query) => $query->orderBy('id'))
            ->when($filters['sort'] === 'name', fn (Builder $query) => $query->orderBy('name'))
            ->when($filters['sort'] === 'deliveries', fn (Builder $query) => $query->orderByDesc('deliveries_count'))
            ->when($filters['sort'] === 'newest', fn (Builder $query) => $query->orderByDesc('id'));

        $this->applyDateRange($query, $request);

        $rows = $paginate ? $query->paginate(100)->withQueryString() : $query->get();

        $statusCounts = CourierPartner::query()
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        return [$rows, [
            'total' => CourierPartner::query()->count(),
            'pending' => (int) ($statusCounts[CourierPartner::STATUS_PENDING] ?? 0),
            'active' => CourierPartner::query()->active()->count(),
            'suspended' => (int) ($statusCounts[CourierPartner::STATUS_SUSPENDED] ?? 0),
            'rejected' => (int) ($statusCounts[CourierPartner::STATUS_REJECTED] ?? 0),
            'applied_today' => CourierPartner::query()->where('created_at', '>=', Carbon::today())->count(),
            'deliveries' => Delivery::query()->whereNotNull('courier_partner_id')->count(),
            'gross_fees' => (int) Delivery::query()
                ->whereNotNull('courier_partner_id')
                ->where('status', Delivery::STATUS_DELIVERED)
                ->sum('fee'),
        ]];
    }

    /**
     * @return array{q: string, status: string, sort: string}
     */
    private function filters(Request $request): array
    {
        $status = (string) $request->query('status', 'all');

        if ($status !== 'all' && ! array_key_exists($status, CourierPartner::STATUSES)) {
            $status = 'all';
        }

        $sort = (string) $request->query('sort', 'newest');

        if (! in_array($sort, ['newest', 'oldest', 'name', 'deliveries'], true)) {
            $sort = 'newest';
        }

        return [
            'q' => trim((string) $request->query('q')),
            'status' => $status,
            'sort' => $sort,
        ];
    }
}
