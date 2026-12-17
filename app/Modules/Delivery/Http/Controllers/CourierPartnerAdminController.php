<?php

namespace App\Modules\Delivery\Http\Controllers;

use App\Modules\Delivery\Http\Resources\CourierPartnerResource;
use App\Modules\Delivery\Models\CourierPartner;
use App\Modules\Delivery\Models\Delivery;
use App\Modules\Delivery\Services\CourierPartnerService;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shared\Support\Csv;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CourierPartnerAdminController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(['all', ...array_keys(CourierPartner::STATUSES)])],
            'sort' => ['nullable', Rule::in(['newest', 'oldest', 'name', 'deliveries'])],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $limit = (int) ($validated['limit'] ?? 100);
        $sort = $validated['sort'] ?? 'newest';
        $status = $validated['status'] ?? 'all';

        $query = CourierPartner::query()
            ->with(['user', 'vendor'])
            ->withCount('deliveries')
            ->when(trim((string) ($validated['q'] ?? '')) !== '', function (Builder $query) use ($validated): void {
                $term = '%'.addcslashes(trim((string) $validated['q']), '%_\\').'%';

                $query->where(function (Builder $query) use ($term): void {
                    $query->where('name', 'like', $term)
                        ->orWhere('phone', 'like', $term)
                        ->orWhereHas('vendor', fn (Builder $vendor) => $vendor->where('name', 'like', $term))
                        ->orWhereHas('user', function (Builder $user) use ($term): void {
                            $user->where('name', 'like', $term)->orWhere('phone', 'like', $term);
                        });
                });
            })
            ->when($status !== 'all', fn (Builder $query) => $query->where('status', $status));

        match ($sort) {
            'oldest' => $query->orderBy('id'),
            'name' => $query->orderBy('name'),
            'deliveries' => $query->orderByDesc('deliveries_count')->orderByDesc('id'),
            default => $query->orderByDesc('id'),
        };

        $rows = $query->paginate($limit);

        return response()->json([
            'data' => collect($rows->items())
                ->map(fn (CourierPartner $partner) => (new CourierPartnerResource($partner))->resolve($request))
                ->all(),
            'meta' => [
                'total' => $rows->total(),
                'page' => $rows->currentPage(),
                'limit' => $rows->perPage(),
                'has_more' => $rows->hasMorePages(),
            ],
            'stats' => $this->stats(),
        ]);
    }

    public function review(
        Request $request,
        CourierPartner $partner,
        CourierPartnerService $partners,
        AuditLogger $audit,
    ): JsonResponse {
        $this->authorizeAdmin($request);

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

        return response()->json([
            'data' => (new CourierPartnerResource($partner->load(['user', 'vendor'])))->resolve($request),
        ]);
    }

    public function export(Request $request, AuditLogger $audit): StreamedResponse
    {
        $this->authorizeAdmin($request);

        $audit->log('admin.courier_partners_exported', $request->user(), null, [
            'status' => $request->query('status'),
        ]);

        $rows = CourierPartner::query()
            ->with(['user', 'vendor'])
            ->withCount('deliveries')
            ->orderByDesc('id')
            ->cursor()
            ->map(fn (CourierPartner $partner) => [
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
            ]);

        return response()->streamDownload(function () use ($rows): void {
            $output = fopen('php://output', 'w');
            fputcsv($output, Csv::row([
                'ID',
                'Partner',
                'Status',
                'Owner',
                'Owner phone',
                'Business',
                'Business status',
                'Partner phone',
                'Base fee',
                'Per kg',
                'Per km',
                'Deliveries',
                'Review note',
                'Applied',
            ]));

            foreach ($rows as $row) {
                fputcsv($output, Csv::row($row));
            }

            fclose($output);
        }, 'atutu-courier-partners-'.now()->format('Ymd-His').'.csv', [
            'Content-Type' => 'text/csv',
        ]);
    }

    /**
     * @return array<string, int>
     */
    private function stats(): array
    {
        $statusCounts = CourierPartner::query()
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $today = CourierPartner::query()->where('created_at', '>=', Carbon::today());

        return [
            'total' => CourierPartner::query()->count(),
            'pending' => (int) ($statusCounts[CourierPartner::STATUS_PENDING] ?? 0),
            'active' => CourierPartner::query()->active()->count(),
            'suspended' => (int) ($statusCounts[CourierPartner::STATUS_SUSPENDED] ?? 0),
            'rejected' => (int) ($statusCounts[CourierPartner::STATUS_REJECTED] ?? 0),
            'applied_today' => (clone $today)->count(),
            'deliveries' => Delivery::query()->whereNotNull('courier_partner_id')->count(),
            'gross_fees' => (int) Delivery::query()
                ->whereNotNull('courier_partner_id')
                ->where('status', Delivery::STATUS_DELIVERED)
                ->sum('fee'),
        ];
    }

    private function authorizeAdmin(Request $request): void
    {
        abort_unless($request->user()?->isAdmin(), 403, 'admin_only');
    }
}
