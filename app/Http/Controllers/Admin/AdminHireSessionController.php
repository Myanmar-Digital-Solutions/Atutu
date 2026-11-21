<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\InteractsWithAdminPanel;
use App\Modules\HireMe\Models\HireJobSession;
use App\Modules\HireMe\Models\HireServiceRequest;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminHireSessionController extends Controller
{
    use InteractsWithAdminPanel;

    public function index(Request $request): View
    {
        $status = (string) $request->query('status', '');
        $search = trim((string) $request->query('q', ''));
        $requestCode = trim((string) $request->query('request', ''));

        $sessions = $this->query($request)
            ->with(['request.customer', 'professional', 'offer', 'invoices'])
            ->withCount('invoices')
            ->orderByDesc('scheduled_start_at')
            ->orderByDesc('id')
            ->paginate(30)
            ->withQueryString();

        return view('admin.hireme.sessions', [
            'sessions' => $sessions,
            'status' => in_array($status, HireJobSession::STATUSES, true) ? $status : '',
            'search' => $search,
            'requestCode' => $requestCode,
            'stats' => [
                'total' => HireJobSession::query()->count(),
                'scheduled' => HireJobSession::query()->where('status', HireJobSession::STATUS_SCHEDULED)->count(),
                'live' => HireJobSession::query()->whereIn('status', [
                    HireJobSession::STATUS_IN_PROGRESS,
                    HireJobSession::STATUS_REWORK_REQUESTED,
                ])->count(),
                'awaiting_approval' => HireJobSession::query()->where('status', HireJobSession::STATUS_WORK_COMPLETED)->count(),
                'awaiting_payment' => HireJobSession::query()->whereIn('status', [
                    HireJobSession::STATUS_APPROVED,
                    HireJobSession::STATUS_PAYMENT_PENDING,
                ])->count(),
                'settled' => HireJobSession::query()->where('status', HireJobSession::STATUS_SETTLED)->count(),
                'missed' => HireJobSession::query()->where('status', HireJobSession::STATUS_MISSED)->count(),
                'cancelled' => HireJobSession::query()->where('status', HireJobSession::STATUS_CANCELLED)->count(),
                'value' => (int) HireJobSession::query()
                    ->whereNotIn('status', [HireJobSession::STATUS_CANCELLED, HireJobSession::STATUS_MISSED])
                    ->sum('amount'),
            ],
        ]);
    }

    public function show(HireJobSession $session): View
    {
        $session->load([
            'request.customer',
            'request.professional',
            'request.profile.user',
            'offer',
            'professional',
            'cancelledBy',
            'invoices.customer',
            'invoices.review',
        ]);

        $events = $session->request?->events()
            ->with('actor')
            ->where('session_id', $session->id)
            ->latest('id')
            ->limit(100)
            ->get() ?? collect();

        return view('admin.hireme.session', [
            'session' => $session,
            'events' => $events,
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        $rows = $this->query($request)
            ->with(['request', 'professional'])
            ->orderByDesc('scheduled_start_at')
            ->limit(5000)
            ->cursor()
            ->map(fn (HireJobSession $session): array => [
                $session->id,
                $session->request?->code,
                $session->request?->title,
                $session->sequence,
                $session->status,
                optional($session->scheduled_start_at)->toDateTimeString(),
                optional($session->scheduled_end_at)->toDateTimeString(),
                $session->duration_minutes,
                (int) $session->amount,
                $session->currency,
                $session->professional?->displayName(),
                (int) $session->rework_count,
                optional($session->settled_at)->toDateTimeString(),
            ]);

        return $this->csvDownload('hireme-sessions-'.now()->format('Ymd-His').'.csv', [
            'Session ID',
            'Request',
            'Title',
            'Sequence',
            'Status',
            'Starts at',
            'Ends at',
            'Duration (min)',
            'Amount',
            'Currency',
            'Professional',
            'Reworks',
            'Settled at',
        ], $rows);
    }

    private function query(Request $request): Builder
    {
        $status = (string) $request->query('status', '');
        $search = trim((string) $request->query('q', ''));
        $requestCode = trim((string) $request->query('request', ''));

        return $this->applyDateRange(
            HireJobSession::query()
                ->when(in_array($status, HireJobSession::STATUSES, true), fn (Builder $query) => $query->where('status', $status))
                ->when($requestCode !== '', fn (Builder $query) => $query->whereHas(
                    'request',
                    fn (Builder $request) => $request->where('code', 'like', '%'.$requestCode.'%'),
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
            'scheduled_start_at',
        );
    }
}
