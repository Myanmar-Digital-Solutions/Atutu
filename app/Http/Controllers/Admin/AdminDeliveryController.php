<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\InteractsWithAdminPanel;
use App\Modules\Delivery\Models\CourierPartner;
use App\Modules\Delivery\Models\Delivery;
use App\Modules\Delivery\Support\DeliveryProofStorage;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminDeliveryController extends Controller
{
    use InteractsWithAdminPanel;

    public function index(Request $request): View
    {
        $filters = $this->filters($request);

        [$rows, $stats] = $this->listing($request, $filters, true);

        return view('admin.delivery.deliveries', [
            'deliveries' => $rows,
            'stats' => $stats,
            'search' => $filters['q'],
            'status' => $filters['status'],
            'sort' => $filters['sort'],
            'courier' => $filters['courier'],
            'couriers' => CourierPartner::query()->orderBy('name')->get(['id', 'name']),
        ]);
    }

    public function show(Delivery $delivery, DeliveryProofStorage $proofs): View
    {
        $delivery->load([
            'events.user',
            'driver',
            'courierPartner',
            'proofs',
            'trackPoints',
            'user',
            'stops',
            'warehouseSlot',
        ]);

        return view('admin.delivery.show', [
            'delivery' => $delivery,
            'proofs' => $delivery->proofs->map(fn ($proof) => [
                'id' => $proof->id,
                'kind' => $proof->kind,
                'url' => $proofs->url($proof),
                'size' => $proof->size,
                'width' => $proof->width,
                'height' => $proof->height,
            ]),
        ]);
    }

    public function export(Request $request, AuditLogger $audit): StreamedResponse
    {
        $filters = $this->filters($request);
        [$rows] = $this->listing($request, $filters, false);

        $audit->log('admin.deliveries_exported', $request->user(), null, $filters);

        return $this->csvDownload(
            'atutu-deliveries-'.now()->format('Ymd-His').'.csv',
            [
                'ID',
                'Code',
                'Status',
                'Courier',
                'Courier partner',
                'Driver',
                'Driver phone',
                'Shipper',
                'Pickup',
                'Dropoff',
                'Recipient',
                'Fee',
                'Currency',
                'Distance km',
                'Rating',
                'Failure reason',
                'ETA',
                'Delivered at',
                'Created at',
                'Stops',
                'Pickup slot',
                'COD amount',
                'COD collected at',
                'Receipt status',
                'Receipt condition',
            ],
            $rows->map(fn (Delivery $delivery) => [
                $delivery->id,
                $delivery->code,
                $delivery->status,
                $delivery->courier_name,
                $delivery->courierPartner?->name,
                $delivery->driver_name,
                $delivery->driver_phone,
                $delivery->user?->displayName(),
                $delivery->pickup_address,
                $delivery->dropoff_address,
                $delivery->recipient_name,
                $delivery->fee,
                $delivery->currency,
                $delivery->distance_km,
                $delivery->rating,
                $delivery->failure_reason,
                optional($delivery->estimated_delivery_at)->toDateTimeString(),
                optional($delivery->delivered_at)->toDateTimeString(),
                optional($delivery->created_at)->toDateTimeString(),
                $delivery->stops_count ?? $delivery->stops()->count(),
                optional($delivery->warehouseSlot?->starts_at)->toDateTimeString(),
                $delivery->cod_amount,
                optional($delivery->cod_collected_at)->toDateTimeString(),
                $delivery->receipt_status,
                $delivery->receipt_condition,
            ]),
        );
    }

    /**
     * @param  array{q: string, status: string, sort: string, courier: int|null}  $filters
     * @return array{0: LengthAwarePaginator|iterable<int, Delivery>, 1: array<string, mixed>}
     */
    private function listing(Request $request, array $filters, bool $paginate): array
    {
        $query = Delivery::query()
            ->with(['user', 'courierPartner', 'driver', 'warehouseSlot'])
            ->withCount('stops')
            ->when($filters['q'] !== '', function (Builder $query) use ($filters): void {
                $term = '%'.addcslashes($filters['q'], '%_\\').'%';

                $query->where(function (Builder $query) use ($term): void {
                    $query->where('code', 'like', $term)
                        ->orWhere('recipient_name', 'like', $term)
                        ->orWhere('dropoff_name', 'like', $term)
                        ->orWhere('dropoff_phone', 'like', $term)
                        ->orWhere('pickup_name', 'like', $term)
                        ->orWhere('driver_name', 'like', $term)
                        ->orWhereHas('user', function (Builder $user) use ($term): void {
                            $user->where('name', 'like', $term)->orWhere('phone', 'like', $term);
                        })
                        ->orWhereHas('courierPartner', fn (Builder $partner) => $partner->where('name', 'like', $term));
                });
            })
            ->when($filters['status'] !== 'all', fn (Builder $query) => $query->where('status', $filters['status']))
            ->when($filters['courier'] !== null, fn (Builder $query) => $query->where('courier_partner_id', $filters['courier']));

        match ($filters['sort']) {
            'oldest' => $query->orderBy('id'),
            'fee' => $query->orderByDesc('fee'),
            'eta' => $query->orderBy('estimated_delivery_at'),
            'rating' => $query->orderByDesc('rating'),
            default => $query->orderByDesc('id'),
        };

        $this->applyDateRange($query, $request);

        $rows = $paginate ? $query->paginate(100)->withQueryString() : $query->get();

        $delivered = Delivery::query()->where('status', Delivery::STATUS_DELIVERED);

        return [$rows, [
            'total' => Delivery::query()->count(),
            'active' => Delivery::query()->active()->count(),
            'delivered_today' => (clone $delivered)->where('delivered_at', '>=', Carbon::today())->count(),
            'failed' => Delivery::query()->where('status', Delivery::STATUS_FAILED)->count(),
            'delayed' => Delivery::query()->active()->whereNotNull('delayed_at')->count(),
            'cancelled' => Delivery::query()->where('status', Delivery::STATUS_CANCELLED)->count(),
            'gross_fees' => (int) (clone $delivered)->sum('fee'),
            'avg_rating' => round((float) (clone $delivered)->whereNotNull('rating')->avg('rating'), 2),
            'rated' => (clone $delivered)->whereNotNull('rating')->count(),
            'with_driver' => Delivery::query()
                ->where(fn (Builder $query) => $query->whereNotNull('driver_user_id')->orWhereNotNull('driver_name'))
                ->count(),
            'currency' => (string) config('delivery.currency', 'MMK'),
        ]];
    }

    /**
     * @return array{q: string, status: string, sort: string, courier: int|null}
     */
    private function filters(Request $request): array
    {
        $status = (string) $request->query('status', 'all');

        if ($status !== 'all' && ! array_key_exists($status, Delivery::STATUSES)) {
            $status = 'all';
        }

        $sort = (string) $request->query('sort', 'newest');

        if (! in_array($sort, ['newest', 'oldest', 'fee', 'eta', 'rating'], true)) {
            $sort = 'newest';
        }

        $courier = $request->query('courier');
        $courier = is_numeric($courier) && (int) $courier > 0 ? (int) $courier : null;

        return [
            'q' => trim((string) $request->query('q')),
            'status' => $status,
            'sort' => $sort,
            'courier' => $courier,
        ];
    }
}
