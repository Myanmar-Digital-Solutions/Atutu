<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\InteractsWithAdminPanel;
use App\Modules\LostFound\Models\LostFoundClaim;
use App\Modules\LostFound\Models\LostFoundPost;
use App\Modules\LostFound\Services\LostFoundService;
use App\Modules\LostFound\Support\LostFoundPhotoStorage;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class AdminLostFoundController extends Controller
{
    use InteractsWithAdminPanel;

    public function index(Request $request, LostFoundService $lostFound): View
    {
        $this->authorizeAdmin($request);

        $search = trim((string) $request->query('q'));
        $status = (string) $request->query('status', 'all');
        $type = (string) $request->query('type', 'all');
        $claimStatus = (string) $request->query('claim_status', 'all');

        if (! in_array($status, LostFoundPost::STATUSES, true)) {
            $status = 'all';
        }

        if (! in_array($type, LostFoundPost::TYPES, true)) {
            $type = 'all';
        }

        if (! in_array($claimStatus, LostFoundClaim::STATUSES, true)) {
            $claimStatus = 'all';
        }

        $posts = LostFoundPost::query()
            ->with(['user', 'acceptedClaim.claimant'])
            ->withCount('claims')
            ->when($status !== 'all', fn (Builder $query) => $query->where('status', $status))
            ->when($type !== 'all', fn (Builder $query) => $query->where('type', $type))
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->where('title', 'like', "%{$search}%")
                        ->orWhere('number', 'like', "%{$search}%")
                        ->orWhere('location_label', 'like', "%{$search}%");
                });
            })
            ->latest('id')
            ->paginate(100, ['*'], 'posts_page')
            ->withQueryString();

        $claims = LostFoundClaim::query()
            ->with(['post.user', 'claimant'])
            ->when($claimStatus !== 'all', fn (Builder $query) => $query->where('status', $claimStatus))
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->whereHas('post', fn (Builder $post) => $post
                        ->where('title', 'like', "%{$search}%")
                        ->orWhere('number', 'like', "%{$search}%"));
                });
            })
            ->latest('id')
            ->paginate(100, ['*'], 'claims_page')
            ->withQueryString();

        return view('admin.lost-found.index', [
            'stats' => $lostFound->adminOverview(),
            'posts' => $posts,
            'claims' => $claims,
            'search' => $search,
            'status' => $status,
            'type' => $type,
            'claimStatus' => $claimStatus,
            'statuses' => LostFoundPost::STATUSES,
            'types' => LostFoundPost::TYPES,
            'claimStatuses' => LostFoundClaim::STATUSES,
            'currency' => (string) config('atutu.lost_found.currency', 'MMK'),
            'enabled' => (bool) config('atutu.lost_found.enabled', true),
        ]);
    }

    public function showPost(
        Request $request,
        LostFoundPost $post,
        LostFoundPhotoStorage $photos,
    ): View {
        $this->authorizeAdmin($request);

        $post->load([
            'user',
            'acceptedClaim.claimant',
            'claims' => fn ($query) => $query->with('claimant')->latest('id'),
        ]);

        return view('admin.lost-found.post', [
            'post' => $post,
            'photoUrl' => $photos->url($post->photo_path),
            'currency' => (string) config('atutu.lost_found.currency', 'MMK'),
        ]);
    }

    public function showClaim(Request $request, LostFoundClaim $claim): View
    {
        $this->authorizeAdmin($request);

        $claim->load(['post.user', 'claimant']);

        return view('admin.lost-found.claim', [
            'claim' => $claim,
            'currency' => (string) config('atutu.lost_found.currency', 'MMK'),
        ]);
    }

    public function cancelPost(
        Request $request,
        LostFoundPost $post,
        LostFoundService $lostFound,
    ): RedirectResponse {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $lostFound->adminCancelPost($request->user(), $post, $validated['reason'] ?? null);

        return redirect()
            ->route('admin.lost-found.posts.show', $post)
            ->with('status', 'Post cancelled. Any held reward was refunded.');
    }

    public function resolve(
        Request $request,
        LostFoundClaim $claim,
        LostFoundService $lostFound,
    ): RedirectResponse {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'outcome' => ['required', Rule::in(['release', 'refund'])],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $lostFound->adminResolve(
            $request->user(),
            $claim,
            (string) $validated['outcome'],
            $validated['note'] ?? null,
        );

        return redirect()
            ->route('admin.lost-found.claims.show', $claim)
            ->with('status', $validated['outcome'] === 'release'
                ? 'Reward released to the receiver.'
                : 'Claim refunded and the post closed.');
    }
}
