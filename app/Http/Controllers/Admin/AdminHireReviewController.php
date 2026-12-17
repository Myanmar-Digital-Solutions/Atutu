<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\InteractsWithAdminPanel;
use App\Modules\HireMe\Models\HireReview;
use App\Modules\HireMe\Services\HireReviewService;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminHireReviewController extends Controller
{
    use InteractsWithAdminPanel;

    public function index(Request $request): View
    {
        $visibility = (string) $request->query('visibility', '');
        $rating = (string) $request->query('rating', '');
        $search = trim((string) $request->query('q', ''));

        $reviews = $this->query($request)
            ->with(['customer', 'professional', 'invoice', 'serviceRequest', 'hiddenBy'])
            ->latest('id')
            ->paginate(100)
            ->withQueryString();

        return view('admin.hireme.reviews', [
            'reviews' => $reviews,
            'visibility' => in_array($visibility, ['visible', 'hidden'], true) ? $visibility : '',
            'rating' => in_array($rating, ['1', '2', '3', '4', '5'], true) ? $rating : '',
            'search' => $search,
            'stats' => [
                'total' => HireReview::query()->count(),
                'public' => HireReview::query()->whereNull('hidden_at')->where('is_public', true)->count(),
                'hidden' => HireReview::query()->whereNotNull('hidden_at')->count(),
                'average' => round((float) HireReview::query()->whereNull('hidden_at')->avg('rating'), 2),
                'replied' => HireReview::query()->whereNotNull('professional_reply')->count(),
            ],
        ]);
    }

    public function show(HireReview $review): View
    {
        $review->load([
            'customer',
            'professional',
            'invoice.serviceRequest',
            'invoice.sessions',
            'serviceRequest',
            'session',
            'hiddenBy',
        ]);

        $events = $review->serviceRequest?->events()
            ->with('actor')
            ->where('type', 'like', 'review.%')
            ->latest('id')
            ->limit(200)
            ->get()
            ->filter(fn ($event): bool => (int) data_get($event->metadata, 'review_id') === (int) $review->id)
            ->values() ?? collect();

        return view('admin.hireme.review', [
            'review' => $review,
            'events' => $events,
        ]);
    }

    public function hide(Request $request, HireReview $review, HireReviewService $reviews, AuditLogger $audit): RedirectResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
        ]);

        $reviews->hide($request->user(), $review, $validated['reason']);

        $audit->log('admin.hire_review_hidden', $request->user(), $review, [
            'reason' => $validated['reason'],
        ]);

        return back()->with('status', 'Review hidden from the professional profile.');
    }

    public function unhide(Request $request, HireReview $review, HireReviewService $reviews, AuditLogger $audit): RedirectResponse
    {
        $reviews->unhide($request->user(), $review);

        $audit->log('admin.hire_review_unhidden', $request->user(), $review);

        return back()->with('status', 'Review restored to the professional profile.');
    }

    public function export(Request $request): StreamedResponse
    {
        $rows = $this->query($request)
            ->with(['customer', 'professional', 'invoice'])
            ->latest('id')
            ->limit(5000)
            ->cursor()
            ->map(fn (HireReview $review): array => [
                $review->id,
                $review->rating,
                $review->isHidden() ? 'hidden' : 'visible',
                $review->invoice?->number,
                $review->serviceRequest?->code,
                $review->customer?->displayName(),
                $review->professional?->displayName(),
                $review->comment,
                $review->professional_reply !== null ? 'yes' : 'no',
                optional($review->hidden_at)->toDateTimeString(),
                optional($review->created_at)->toDateTimeString(),
            ]);

        return $this->csvDownload('hireme-reviews-'.now()->format('Ymd-His').'.csv', [
            'Review ID',
            'Rating',
            'Visibility',
            'Invoice',
            'Request',
            'Customer',
            'Professional',
            'Comment',
            'Replied',
            'Hidden at',
            'Created at',
        ], $rows);
    }

    private function query(Request $request): Builder
    {
        $visibility = (string) $request->query('visibility', '');
        $rating = (string) $request->query('rating', '');
        $search = trim((string) $request->query('q', ''));
        $professionalId = $request->query('professional');

        return $this->applyDateRange(
            HireReview::query()
                ->when($visibility === 'visible', fn (Builder $query) => $query->visible())
                ->when($visibility === 'hidden', fn (Builder $query) => $query->hidden())
                ->when(
                    in_array($rating, ['1', '2', '3', '4', '5'], true),
                    fn (Builder $query) => $query->where('rating', (int) $rating),
                )
                ->when(
                    is_numeric($professionalId),
                    fn (Builder $query) => $query->where('professional_id', (int) $professionalId),
                )
                ->when($search !== '', function (Builder $query) use ($search): void {
                    $query->where(function (Builder $query) use ($search): void {
                        $query->where('comment', 'like', '%'.$search.'%')
                            ->orWhereHas('customer', fn (Builder $user) => $user
                                ->where('name', 'like', '%'.$search.'%')
                                ->orWhere('phone', 'like', '%'.$search.'%'))
                            ->orWhereHas('professional', fn (Builder $user) => $user
                                ->where('name', 'like', '%'.$search.'%')
                                ->orWhere('phone', 'like', '%'.$search.'%'))
                            ->orWhereHas('serviceRequest', fn (Builder $serviceRequest) => $serviceRequest
                                ->where('code', 'like', '%'.$search.'%')
                                ->orWhere('title', 'like', '%'.$search.'%'));
                    });
                }),
            $request,
        );
    }
}
