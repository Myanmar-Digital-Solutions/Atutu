<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\InteractsWithAdminPanel;
use App\Modules\Moments\Models\Moment;
use App\Modules\Moments\Models\MomentComment;
use App\Modules\Moments\Models\MomentMedia;
use App\Modules\Moments\Models\MomentReaction;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Reports\Models\Report;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminMomentController extends Controller
{
    use InteractsWithAdminPanel;

    public function index(Request $request): View
    {
        $stats = $this->momentStats();
        $series = $this->dailySeries($request, 'moments', 'created_at', 'COUNT(*)', 14);

        $recentMoments = Moment::query()
            ->with(['author', 'media'])
            ->latest('id')
            ->take(8)
            ->get();

        $momentReports = Report::query()
            ->where('reportable_type', (new Moment)->getMorphClass())
            ->whereIn('status', [Report::STATUS_OPEN, Report::STATUS_REVIEWING])
            ->with(['reporter', 'reportable' => fn ($query) => $query->withTrashed()])
            ->latest('id')
            ->take(6)
            ->get();

        $stats['reports_open'] = Report::query()
            ->where('reportable_type', (new Moment)->getMorphClass())
            ->whereIn('status', [Report::STATUS_OPEN, Report::STATUS_REVIEWING])
            ->count();

        $topAuthors = Moment::query()
            ->where('created_at', '>=', now()->subDays(30))
            ->selectRaw('user_id, COUNT(*) as total')
            ->groupBy('user_id')
            ->orderByDesc('total')
            ->take(6)
            ->get();

        $authorNames = User::query()
            ->whereKey($topAuthors->pluck('user_id'))
            ->get()
            ->keyBy('id');

        $authorItems = $topAuthors
            ->map(fn ($row): array => [
                'label' => $authorNames[$row->user_id]?->displayName() ?? 'Deleted member',
                'value' => (int) $row->total,
            ])
            ->values()
            ->all();

        return view('admin.moments.index', compact(
            'stats',
            'series',
            'recentMoments',
            'momentReports',
            'authorItems',
        ));
    }

    public function posts(Request $request): View
    {
        $search = trim((string) $request->query('q'));
        $visibility = (string) $request->query('visibility', 'all');
        $state = (string) $request->query('state', 'active');

        if (! in_array($visibility, ['all', ...Moment::VISIBILITIES], true)) {
            $visibility = 'all';
        }

        if (! in_array($state, ['all', 'active', 'deleted'], true)) {
            $state = 'active';
        }

        [$sort] = $this->resolveSort($request, [
            'newest' => 'id',
            'oldest' => 'id',
            'likes' => 'reactions_count',
            'comments' => 'comments_count',
        ], 'newest');

        $moments = $this->filteredMoments($request, $search, $visibility, $state)
            ->when($sort === 'oldest', fn (Builder $q) => $q->orderBy('id'))
            ->when($sort === 'likes', fn (Builder $q) => $q->orderByDesc('reactions_count'))
            ->when($sort === 'comments', fn (Builder $q) => $q->orderByDesc('comments_count'))
            ->when($sort === 'newest', fn (Builder $q) => $q->orderByDesc('id'))
            ->paginate(100)
            ->withQueryString();

        $stats = $this->momentStats();

        return view('admin.moments.posts', compact(
            'moments',
            'search',
            'visibility',
            'state',
            'sort',
            'stats',
        ));
    }

    public function comments(Request $request): View
    {
        $search = trim((string) $request->query('q'));
        $state = (string) $request->query('state', 'all');

        if (! in_array($state, ['all', 'active', 'deleted'], true)) {
            $state = 'all';
        }

        [$sort] = $this->resolveSort($request, [
            'newest' => 'id',
            'oldest' => 'id',
        ], 'newest');

        $comments = MomentComment::query()
            ->with(['user', 'moment', 'replyTo'])
            ->when($state === 'deleted', fn (Builder $query) => $query->onlyTrashed())
            ->when($state === 'active', fn (Builder $query) => $query->whereNull('deleted_at'))
            ->when($state === 'all', fn (Builder $query) => $query->withTrashed())
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->where('body', 'like', "%{$search}%")
                        ->orWhere('moment_id', 'like', "%{$search}%")
                        ->orWhereHas('user', function (Builder $query) use ($search): void {
                            $query->matchingSearch($search);
                        });
                });
            });

        $comments = $this->applyDateRange($comments, $request, 'created_at')
            ->when($sort === 'oldest', fn (Builder $q) => $q->orderBy('id'), fn (Builder $q) => $q->orderByDesc('id'))
            ->paginate(100)
            ->withQueryString();

        $stats = [
            'total' => MomentComment::withTrashed()->count(),
            'active' => MomentComment::query()->count(),
            'removed' => MomentComment::onlyTrashed()->count(),
            'today' => MomentComment::withTrashed()->where('created_at', '>=', now()->startOfDay())->count(),
            'replies' => MomentComment::query()->whereNotNull('parent_id')->count(),
        ];

        return view('admin.moments.comments', compact('comments', 'search', 'state', 'sort', 'stats'));
    }

    public function reactions(Request $request): View
    {
        $search = trim((string) $request->query('q'));
        $type = (string) $request->query('type', 'all');

        $types = MomentReaction::query()
            ->select('type')
            ->distinct()
            ->orderBy('type')
            ->pluck('type')
            ->all();

        if (! in_array($type, ['all', ...$types], true)) {
            $type = 'all';
        }

        $reactions = MomentReaction::query()
            ->with(['user', 'moment' => fn ($query) => $query->withTrashed(), 'moment.author'])
            ->when($type !== 'all', fn (Builder $query) => $query->where('type', $type))
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->where('moment_id', 'like', "%{$search}%")
                        ->orWhereHas('user', function (Builder $query) use ($search): void {
                            $query->matchingSearch($search);
                        });
                });
            });

        $reactions = $this->applyDateRange($reactions, $request, 'created_at')
            ->latest('id')
            ->paginate(100)
            ->withQueryString();

        $breakdown = MomentReaction::query()
            ->selectRaw('type, COUNT(*) as total')
            ->groupBy('type')
            ->orderByDesc('total')
            ->pluck('total', 'type');

        $breakdownItems = $breakdown
            ->map(fn ($total, $type): array => [
                'label' => ucfirst((string) $type),
                'value' => (int) $total,
            ])
            ->values()
            ->all();

        $topType = $breakdown->keys()->first();

        $stats = [
            'total' => (int) $breakdown->sum(),
            'today' => MomentReaction::query()->where('created_at', '>=', now()->startOfDay())->count(),
            'users' => MomentReaction::query()->distinct()->count('user_id'),
            'top' => $topType === null ? '—' : ucfirst((string) $topType),
            'top_total' => $topType === null ? 0 : (int) $breakdown->get($topType),
        ];

        return view('admin.moments.reactions', compact(
            'reactions',
            'types',
            'type',
            'search',
            'stats',
            'breakdownItems',
        ));
    }

    public function media(Request $request): View
    {
        $search = trim((string) $request->query('q'));
        $type = (string) $request->query('type', 'all');

        $types = MomentMedia::query()
            ->select('type')
            ->distinct()
            ->orderBy('type')
            ->pluck('type')
            ->all();

        if (! in_array($type, ['all', ...$types], true)) {
            $type = 'all';
        }

        $media = MomentMedia::query()
            ->with(['moment' => fn ($query) => $query->withTrashed(), 'moment.author'])
            ->when($type !== 'all', fn (Builder $query) => $query->where('type', $type))
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->where('moment_id', 'like', "%{$search}%")
                        ->orWhere('mime', 'like', "%{$search}%")
                        ->orWhereHas('moment', function (Builder $query) use ($search): void {
                            $query->withTrashed()->where(function (Builder $query) use ($search): void {
                                $query->where('body', 'like', "%{$search}%")
                                    ->orWhereHas('author', function (Builder $query) use ($search): void {
                                        $query->matchingSearch($search);
                                    });
                            });
                        });
                });
            })
            ->latest('id')
            ->paginate(100)
            ->withQueryString();

        $stats = [
            'total' => MomentMedia::query()->count(),
            'images' => MomentMedia::query()->where('type', 'image')->count(),
            'videos' => MomentMedia::query()->where('type', 'video')->count(),
            'storage' => (int) MomentMedia::query()->sum('size'),
        ];

        return view('admin.moments.media', compact('media', 'types', 'type', 'search', 'stats'));
    }

    public function audience(Request $request): View
    {
        $search = trim((string) $request->query('q'));
        $visibility = (string) $request->query('visibility', 'all');

        if (! in_array($visibility, ['all', ...Moment::VISIBILITIES], true)) {
            $visibility = 'all';
        }

        $moments = Moment::query()
            ->with('author')
            ->withCount(['audience', 'reminders'])
            ->when($visibility !== 'all', fn (Builder $query) => $query->where('visibility', $visibility))
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->where('id', 'like', "%{$search}%")
                        ->orWhere('body', 'like', "%{$search}%")
                        ->orWhereHas('author', function (Builder $query) use ($search): void {
                            $query->matchingSearch($search);
                        });
                });
            })
            ->latest('id')
            ->paginate(100)
            ->withQueryString();

        $counts = Moment::query()
            ->selectRaw('visibility, COUNT(*) as total')
            ->groupBy('visibility')
            ->pluck('total', 'visibility')
            ->map(fn ($total): int => (int) $total);

        $stats = [
            'public' => $counts->get(Moment::VISIBILITY_PUBLIC, 0),
            'partial' => $counts->get(Moment::VISIBILITY_PARTIAL, 0),
            'exclude' => $counts->get(Moment::VISIBILITY_EXCLUDE, 0),
            'private' => $counts->get(Moment::VISIBILITY_PRIVATE, 0),
            'members' => (int) DB::table('moment_audience')->count(),
            'reminders' => (int) DB::table('moment_reminders')->count(),
        ];

        $mixItems = [
            ['label' => 'All friends', 'value' => $stats['public']],
            ['label' => 'Selected friends', 'value' => $stats['partial']],
            ['label' => 'Excluded friends', 'value' => $stats['exclude']],
            ['label' => 'Only me', 'value' => $stats['private']],
        ];

        return view('admin.moments.audience', compact('moments', 'visibility', 'search', 'stats', 'mixItems'));
    }

    public function reports(Request $request): View
    {
        $search = trim((string) $request->query('q'));
        $status = (string) $request->query('status', 'queue');
        $category = (string) $request->query('category', 'all');

        if (! in_array($status, ['queue', 'all', ...Report::STATUSES], true)) {
            $status = 'queue';
        }

        if (! in_array($category, ['all', ...Report::CATEGORIES], true)) {
            $category = 'all';
        }

        $morph = (new Moment)->getMorphClass();

        $reports = Report::query()
            ->where('reportable_type', $morph)
            ->with(['reporter', 'reportable' => fn ($query) => $query->withTrashed()])
            ->when($status === 'queue', fn (Builder $query) => $query->whereIn('status', [Report::STATUS_OPEN, Report::STATUS_REVIEWING]))
            ->when(in_array($status, Report::STATUSES, true), fn (Builder $query) => $query->where('status', $status))
            ->when($category !== 'all', fn (Builder $query) => $query->where('category', $category))
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->where('description', 'like', "%{$search}%")
                        ->orWhere('reportable_id', 'like', "%{$search}%")
                        ->orWhereHas('reporter', function (Builder $query) use ($search): void {
                            $query->matchingSearch($search);
                        });
                });
            });

        $reports = $this->applyDateRange($reports, $request, 'created_at')
            ->latest('id')
            ->paginate(100)
            ->withQueryString();

        $counts = Report::query()
            ->where('reportable_type', $morph)
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status')
            ->map(fn ($total): int => (int) $total);

        $stats = [
            'open' => $counts->get(Report::STATUS_OPEN, 0),
            'reviewing' => $counts->get(Report::STATUS_REVIEWING, 0),
            'resolved' => $counts->get(Report::STATUS_RESOLVED, 0),
            'dismissed' => $counts->get(Report::STATUS_DISMISSED, 0),
        ];
        $stats['total'] = (int) $counts->sum();
        $stats['queue'] = $stats['open'] + $stats['reviewing'];

        $series = $this->dailySeries(
            $request,
            'reports',
            'created_at',
            'COUNT(*)',
            14,
            function ($query) use ($morph): void {
                $query->where('reportable_type', $morph);
            },
        );

        $categoryItems = Report::query()
            ->where('reportable_type', $morph)
            ->selectRaw('category, COUNT(*) as total')
            ->groupBy('category')
            ->orderByDesc('total')
            ->pluck('total', 'category')
            ->map(fn ($total, $category): array => [
                'label' => ucfirst(str_replace('_', ' ', (string) $category)),
                'value' => (int) $total,
            ])
            ->values()
            ->all();

        return view('admin.moments.reports', compact(
            'reports',
            'search',
            'status',
            'category',
            'stats',
            'series',
            'categoryItems',
        ));
    }

    public function settings(): View
    {
        $limits = [
            'body_max' => (int) config('atutu.moments.body_max', 2000),
            'comment_max' => (int) config('atutu.moments.comment_max', 1000),
            'max_images' => (int) config('atutu.moments.max_images', 9),
            'max_audience' => (int) config('atutu.moments.max_audience', 500),
            'max_reminders' => (int) config('atutu.moments.max_reminders', 20),
            'media_max_kb' => (int) config('atutu.moments.media_max_kb', 25600),
            'media_disk' => (string) config('atutu.moments.media_disk', 'local'),
            'media_url_ttl' => (int) config('atutu.moments.media_url_ttl', 21600),
            'feed_limit' => (int) config('atutu.moments.feed_limit', 20),
        ];

        $stats = [
            'active' => Moment::query()->count(),
            'removed' => Moment::onlyTrashed()->count(),
            'awaiting_purge' => Moment::onlyTrashed()->where('deleted_at', '<', now()->subDays(30))->count(),
            'media' => MomentMedia::query()->count(),
        ];

        return view('admin.moments.settings', compact('limits', 'stats'));
    }

    public function exportList(Request $request, AuditLogger $audit): StreamedResponse
    {
        $search = trim((string) $request->query('q'));
        $visibility = (string) $request->query('visibility', 'all');
        $state = (string) $request->query('state', 'active');

        $rows = $this->filteredMoments($request, $search, $visibility, $state)
            ->withCount('media')
            ->orderByDesc('id')
            ->cursor()
            ->map(fn (Moment $moment) => [
                $moment->id,
                $moment->user_id,
                $moment->author?->displayName(),
                $moment->visibility,
                $moment->trashed() ? 'removed' : 'active',
                (int) $moment->reactions_count,
                (int) $moment->comments_count,
                (int) $moment->media_count,
                $moment->pinned_at === null ? 'no' : 'yes',
                $moment->location_name,
                $moment->body,
                optional($moment->created_at)->toDateTimeString(),
            ]);

        $audit->log('admin.moments_exported', $request->user(), null, [
            'search' => $search,
            'state' => $state,
        ]);

        return $this->csvDownload(
            'atutu-moments-'.now()->format('Ymd-His').'.csv',
            ['ID', 'Author ID', 'Author', 'Visibility', 'State', 'Likes', 'Comments', 'Media', 'Pinned', 'Location', 'Body', 'Created'],
            $rows,
        );
    }

    public function bulk(Request $request, AuditLogger $audit, NotificationService $notifications): RedirectResponse
    {
        $validated = $request->validate([
            'action' => ['required', 'in:remove,restore'],
            'ids' => ['required', 'array', 'min:1', 'max:200'],
            'ids.*' => ['integer'],
        ]);

        $ids = $this->selectedIds($request);
        $action = $validated['action'];
        $affected = 0;

        $moments = $action === 'restore'
            ? Moment::onlyTrashed()->whereKey($ids)->get()
            : Moment::query()->whereKey($ids)->get();

        foreach ($moments as $moment) {
            if ($action === 'remove') {
                $moment->delete();
                $notifications->notify(
                    $moment->user_id,
                    'moment.removed',
                    'Moment removed',
                    'A moment you posted was removed by moderation.',
                    ['moment_id' => $moment->id],
                );
                $audit->log('admin.moment_deleted', $request->user(), $moment, ['batch' => true]);
            } else {
                $moment->restore();
                $audit->log('admin.moment_restored', $request->user(), $moment, ['batch' => true]);
            }

            $affected++;
        }

        return back()->with('status', ucfirst($action).' applied to '.$affected.' moment(s).');
    }

    public function show(int $moment): View
    {
        $moment = Moment::withTrashed()->findOrFail($moment);

        $moment->load([
            'author',
            'media',
            'comments.user',
            'comments.replyTo',
            'reactions.user',
            'audience',
            'reminders',
        ]);

        $reports = Report::query()
            ->where('reportable_type', $moment->getMorphClass())
            ->where('reportable_id', $moment->id)
            ->with('reporter')
            ->latest('id')
            ->take(10)
            ->get();

        return view('admin.moments.show', compact('moment', 'reports'));
    }

    public function destroyComment(Request $request, int $moment, int $comment, AuditLogger $audit): RedirectResponse
    {
        $model = MomentComment::query()
            ->where('moment_id', $moment)
            ->findOrFail($comment);

        DB::transaction(function () use ($model, $moment): void {
            $model->delete();

            $momentModel = Moment::withTrashed()->find($moment);

            if ($momentModel !== null) {
                $momentModel->forceFill([
                    'comments_count' => max(0, (int) $momentModel->comments_count - 1),
                ])->save();
            }
        });

        $audit->log('admin.moment_comment_deleted', $request->user(), null, [
            'moment_id' => $moment,
            'comment_id' => $comment,
            'user_id' => $model->user_id,
        ]);

        return back()->with('status', 'Comment #'.$comment.' removed.');
    }

    public function destroy(
        Request $request,
        int $moment,
        AuditLogger $audit,
        NotificationService $notifications,
    ): RedirectResponse {
        $moment = Moment::withTrashed()->findOrFail($moment);

        if ($moment->trashed()) {
            return back()->with('status', 'Moment #'.$moment->id.' is already removed.');
        }

        $moment->delete();

        $audit->log('admin.moment_deleted', $request->user(), $moment, [
            'user_id' => $moment->user_id,
        ]);

        $notifications->notify(
            $moment->user_id,
            'moment.removed',
            'Moment removed',
            'A moment you posted was removed by moderation.',
            ['moment_id' => $moment->id],
        );

        return redirect()
            ->route('admin.moments.index')
            ->with('status', 'Moment #'.$moment->id.' removed.');
    }

    public function restore(Request $request, int $moment, AuditLogger $audit): RedirectResponse
    {
        $model = Moment::withTrashed()->findOrFail($moment);
        $model->restore();

        $audit->log('admin.moment_restored', $request->user(), $model);

        return back()->with('status', 'Moment #'.$model->id.' restored.');
    }

    /**
     * @return array<string, int>
     */
    private function momentStats(): array
    {
        return [
            'total' => Moment::withTrashed()->count(),
            'active' => Moment::query()->count(),
            'pinned' => Moment::query()->whereNotNull('pinned_at')->count(),
            'removed' => Moment::onlyTrashed()->count(),
            'today' => Moment::withTrashed()->where('created_at', '>=', now()->startOfDay())->count(),
            'interactions' => (int) Moment::query()->sum('reactions_count')
                + (int) Moment::query()->sum('comments_count'),
        ];
    }

    private function filteredMoments(Request $request, string $search, string $visibility, string $state): Builder
    {
        $query = Moment::query()
            ->with(['author', 'media'])
            ->when($state === 'deleted', fn (Builder $query) => $query->onlyTrashed())
            ->when($state === 'all', fn (Builder $query) => $query->withTrashed())
            ->when($state === 'active', fn (Builder $query) => $query->whereNull('deleted_at'))
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->where('body', 'like', "%{$search}%")
                        ->orWhere('id', 'like', "%{$search}%")
                        ->orWhereHas('author', function (Builder $query) use ($search): void {
                            $query->matchingSearch($search);
                        });
                });
            })
            ->when($visibility !== 'all', fn (Builder $query) => $query->where('visibility', $visibility));

        return $this->applyDateRange($query, $request, 'created_at');
    }
}
