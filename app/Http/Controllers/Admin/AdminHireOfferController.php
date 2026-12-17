<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\InteractsWithAdminPanel;
use App\Modules\HireMe\Models\HireOffer;
use App\Modules\HireMe\Models\HireProfession;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminHireOfferController extends Controller
{
    use InteractsWithAdminPanel;

    public function index(Request $request): View
    {
        $status = (string) $request->query('status', '');
        $search = trim((string) $request->query('q', ''));
        $profession = (string) $request->query('profession', '');
        $expiring = $request->boolean('expiring');

        $offers = $this->query($request)
            ->with(['request', 'professional', 'profile', 'creator', 'sessions'])
            ->latest('id')
            ->paginate(100)
            ->withQueryString();

        return view('admin.hireme.offers', [
            'offers' => $offers,
            'status' => in_array($status, HireOffer::STATUSES, true) ? $status : '',
            'search' => $search,
            'profession' => $profession,
            'expiring' => $expiring,
            'professions' => HireProfession::query()->ordered()->get(),
            'stats' => [
                'total' => HireOffer::query()->count(),
                'pending' => HireOffer::query()
                    ->where('status', HireOffer::STATUS_PENDING)
                    ->where(fn (Builder $query) => $query
                        ->whereNull('expires_at')
                        ->orWhere('expires_at', '>', now()))
                    ->count(),
                'expiring' => HireOffer::query()->expiringSoon()->count(),
                'accepted' => HireOffer::query()->where('status', HireOffer::STATUS_ACCEPTED)->count(),
                'expired' => HireOffer::query()
                    ->expired()
                    ->where('status', HireOffer::STATUS_PENDING)
                    ->count(),
                'value' => (int) HireOffer::query()
                    ->where('status', HireOffer::STATUS_ACCEPTED)
                    ->sum('total_amount'),
            ],
        ]);
    }

    public function show(HireOffer $offer): View
    {
        $offer->load([
            'request.customer',
            'request.professional',
            'conversation',
            'message',
            'creator',
            'professional',
            'profile.user',
            'acceptedBy',
            'supersedes',
            'sessions.invoices',
        ]);

        return view('admin.hireme.offer', [
            'offer' => $offer,
            'statuses' => HireOffer::STATUSES,
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        $rows = $this->query($request)
            ->with(['request', 'professional'])
            ->latest('id')
            ->limit(5000)
            ->cursor()
            ->map(fn (HireOffer $offer): array => [
                $offer->id,
                $offer->request?->code,
                $offer->request?->title,
                $offer->status,
                $offer->offered_by,
                (int) $offer->price,
                (int) $offer->total_amount,
                $offer->currency,
                $offer->sessions_count,
                $offer->settlement_plan,
                $offer->professional?->displayName(),
                optional($offer->expires_at)->toDateTimeString(),
                optional($offer->created_at)->toDateTimeString(),
            ]);

        return $this->csvDownload('hireme-offers-'.now()->format('Ymd-His').'.csv', [
            'Offer ID',
            'Request',
            'Title',
            'Status',
            'Offered by',
            'Price',
            'Total',
            'Currency',
            'Sessions',
            'Settlement plan',
            'Professional',
            'Expires at',
            'Created at',
        ], $rows);
    }

    private function query(Request $request): Builder
    {
        $status = (string) $request->query('status', '');
        $search = trim((string) $request->query('q', ''));
        $profession = (string) $request->query('profession', '');

        return $this->applyDateRange(
            HireOffer::query()
                ->when(in_array($status, HireOffer::STATUSES, true), fn (Builder $query) => $query->where('status', $status))
                ->when($request->boolean('expiring'), fn (Builder $query) => $query->expiringSoon(120))
                ->when($profession !== '', fn (Builder $query) => $query->whereHas(
                    'profile',
                    fn (Builder $profile) => $profile->where('profession', $profession),
                ))
                ->when($search !== '', function (Builder $query) use ($search): void {
                    $query->where(function (Builder $query) use ($search): void {
                        $query->whereHas('request', fn (Builder $request) => $request
                            ->where('code', 'like', '%'.$search.'%')
                            ->orWhere('title', 'like', '%'.$search.'%'))
                            ->orWhereHas('professional', fn (Builder $user) => $user
                                ->where('name', 'like', '%'.$search.'%')
                                ->orWhere('phone', 'like', '%'.$search.'%'));
                    });
                }),
            $request,
        );
    }
}
