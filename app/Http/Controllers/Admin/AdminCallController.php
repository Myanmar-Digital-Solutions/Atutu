<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\InteractsWithAdminPanel;
use App\Modules\Calls\Models\Call;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminCallController extends Controller
{
    use InteractsWithAdminPanel;

    private const MISSED_REASONS = ['cancelled', 'rejected', 'no_answer', 'timeout', 'declined'];

    private const SEGMENTS = ['live', 'history', 'missed', 'video', 'group'];

    public function index(Request $request): View
    {
        $endedToday = Call::query()
            ->where('status', Call::STATUS_ENDED)
            ->where('ended_at', '>=', now()->startOfDay());

        $durations = Call::query()
            ->whereNotNull('answered_at')
            ->whereNotNull('ended_at')
            ->latest('id')
            ->take(1000)
            ->get(['answered_at', 'ended_at'])
            ->map(fn (Call $call) => $call->durationSeconds())
            ->filter();

        $stats = [
            'total' => Call::query()->count(),
            'live' => Call::query()->whereIn('status', [Call::STATUS_RINGING, Call::STATUS_ACTIVE])->count(),
            'ringing' => Call::query()->where('status', Call::STATUS_RINGING)->count(),
            'ended_today' => (clone $endedToday)->count(),
            'video' => Call::query()->where('media', Call::MEDIA_VIDEO)->count(),
            'group' => Call::query()->where('type', Call::TYPE_GROUP)->count(),
            'missed' => Call::query()
                ->where('status', Call::STATUS_ENDED)
                ->whereIn('ended_reason', self::MISSED_REASONS)
                ->count(),
            'avg_duration' => $durations->isNotEmpty() ? (int) round($durations->avg()) : 0,
        ];

        $series = $this->dailySeries($request, 'calls', 'created_at', 'COUNT(*)', 14);

        $reasonBreakdown = Call::query()
            ->whereNotNull('ended_reason')
            ->selectRaw('ended_reason, COUNT(*) as total')
            ->groupBy('ended_reason')
            ->orderByDesc('total')
            ->pluck('total', 'ended_reason')
            ->map(fn ($total) => (int) $total);

        $recentCalls = Call::query()
            ->with(['caller', 'callee'])
            ->latest('id')
            ->take(10)
            ->get();

        return view('admin.calls.index', compact(
            'stats',
            'series',
            'reasonBreakdown',
            'recentCalls',
        ));
    }

    public function live(Request $request): View
    {
        return $this->listing($request, 'live');
    }

    public function history(Request $request): View
    {
        return $this->listing($request, 'history');
    }

    public function missed(Request $request): View
    {
        return $this->listing($request, 'missed');
    }

    public function video(Request $request): View
    {
        return $this->listing($request, 'video');
    }

    public function group(Request $request): View
    {
        return $this->listing($request, 'group');
    }

    public function reports(Request $request): View
    {
        [$from, $to] = $this->dateRange($request);
        $from = $from ?? now()->subDays(29)->startOfDay();
        $to = $to ?? now()->endOfDay();

        $window = Call::query()->whereBetween('created_at', [$from, $to]);

        $total = (clone $window)->count();
        $answered = (clone $window)->whereNotNull('answered_at')->count();
        $missed = (clone $window)
            ->where('status', Call::STATUS_ENDED)
            ->whereIn('ended_reason', self::MISSED_REASONS)
            ->count();
        $video = (clone $window)->where('media', Call::MEDIA_VIDEO)->count();
        $group = (clone $window)->where('type', Call::TYPE_GROUP)->count();

        $durations = (clone $window)
            ->whereNotNull('answered_at')
            ->whereNotNull('ended_at')
            ->get(['answered_at', 'ended_at'])
            ->map(fn (Call $call) => $call->durationSeconds())
            ->filter();

        $stats = [
            'total' => $total,
            'answered' => $answered,
            'missed' => $missed,
            'video' => $video,
            'group' => $group,
            'avg_duration' => $durations->isNotEmpty() ? (int) round($durations->avg()) : 0,
            'talk_time' => (int) $durations->sum(),
            'answer_rate' => $total > 0 ? (int) round($answered / $total * 100) : 0,
            'miss_rate' => $total > 0 ? (int) round($missed / $total * 100) : 0,
            'video_share' => $total > 0 ? (int) round($video / $total * 100) : 0,
        ];

        $series = $this->dailySeries($request, 'calls', 'created_at', 'COUNT(*)', 30);

        $hourCounts = array_fill(0, 24, 0);
        foreach ((clone $window)->pluck('created_at') as $createdAt) {
            $hourCounts[(int) $createdAt->format('G')]++;
        }

        $hourItems = collect($hourCounts)
            ->map(fn (int $count, int $hour) => [
                'label' => str_pad((string) $hour, 2, '0', STR_PAD_LEFT).':00–'.str_pad((string) $hour, 2, '0', STR_PAD_LEFT).':59',
                'value' => $count,
                'tone' => 'is-blue',
            ])
            ->filter(fn (array $item) => $item['value'] > 0)
            ->sortByDesc('value')
            ->take(8)
            ->values();

        $reasonItems = (clone $window)
            ->whereNotNull('ended_reason')
            ->selectRaw('ended_reason, COUNT(*) as total')
            ->groupBy('ended_reason')
            ->orderByDesc('total')
            ->pluck('total', 'ended_reason')
            ->map(fn ($count, string $reason) => [
                'label' => ucfirst(str_replace('_', ' ', $reason)),
                'value' => (int) $count,
                'tone' => in_array($reason, self::MISSED_REASONS, true) ? 'is-amber' : 'is-green',
            ])
            ->values();

        $mediaItems = collect([
            ['label' => 'Audio', 'value' => $total - $video, 'tone' => 'is-blue'],
            ['label' => 'Video', 'value' => $video, 'tone' => 'is-violet'],
        ]);

        $typeItems = collect([
            ['label' => 'Direct', 'value' => $total - $group, 'tone' => 'is-green'],
            ['label' => 'Group', 'value' => $group, 'tone' => 'is-amber'],
        ]);

        $topCallers = (clone $window)
            ->selectRaw('caller_id, COUNT(*) as total')
            ->groupBy('caller_id')
            ->orderByDesc('total')
            ->limit(8)
            ->get();
        $topCallers->load('caller');

        $callerItems = $topCallers->map(fn (Call $call) => [
            'label' => $call->caller?->displayName() ?? 'Deleted member #'.$call->caller_id,
            'value' => (int) $call->total,
            'tone' => 'is-green',
        ]);

        $topCallees = (clone $window)
            ->selectRaw('callee_id, COUNT(*) as total')
            ->groupBy('callee_id')
            ->orderByDesc('total')
            ->limit(8)
            ->get();
        $topCallees->load('callee');

        $calleeItems = $topCallees->map(fn (Call $call) => [
            // A group call has no callee row, so its count is not a deleted member.
            'label' => $call->callee?->displayName()
                ?? ($call->callee_id === null ? 'Group calls' : 'Deleted member #'.$call->callee_id),
            'value' => (int) $call->total,
            'tone' => 'is-blue',
        ]);

        return view('admin.calls.reports', compact(
            'from',
            'to',
            'stats',
            'series',
            'hourItems',
            'reasonItems',
            'mediaItems',
            'typeItems',
            'callerItems',
            'calleeItems',
        ));
    }

    public function exportList(Request $request, AuditLogger $audit): StreamedResponse
    {
        $segment = $this->resolveSegment((string) $request->query('segment', 'history'));
        $filters = $this->listFilters($request, $segment);

        $rows = $this->filteredCalls($request, $segment, $filters)
            ->when($filters['sort'] === 'oldest', fn (Builder $query) => $query->orderBy('id'), fn (Builder $query) => $query->orderByDesc('id'))
            ->cursor()
            ->map(fn (Call $call) => [
                $call->id,
                $call->conversation_id,
                $call->type,
                $call->media,
                $call->caller?->displayName(),
                $call->caller_id,
                $call->callee?->displayName(),
                $call->callee_id,
                $call->status,
                $call->ended_reason,
                $call->durationSeconds(),
                optional($call->answered_at)->toDateTimeString(),
                optional($call->ended_at)->toDateTimeString(),
                optional($call->created_at)->toDateTimeString(),
            ]);

        $audit->log('admin.calls_exported', $request->user(), null, [
            'segment' => $segment,
            'search' => $filters['search'],
            'status' => $filters['status'],
        ]);

        return $this->csvDownload(
            'atutu-calls-'.$segment.'-'.now()->format('Ymd-His').'.csv',
            ['ID', 'Conversation', 'Type', 'Media', 'Caller', 'Caller ID', 'Callee', 'Callee ID', 'Status', 'Reason', 'Duration (s)', 'Answered', 'Ended', 'Started'],
            $rows,
        );
    }

    public function show(Call $call): View
    {
        $call->load(['caller', 'callee', 'conversation', 'participants']);

        $duration = $call->durationSeconds();

        return view('admin.calls.show', compact('call', 'duration'));
    }

    private function listing(Request $request, string $segment): View
    {
        $config = $this->segmentConfig($segment);
        $filters = $this->listFilters($request, $segment);

        $calls = $this->filteredCalls($request, $segment, $filters)
            ->when($filters['sort'] === 'oldest', fn (Builder $query) => $query->orderBy('id'), fn (Builder $query) => $query->orderByDesc('id'))
            ->paginate(100)
            ->withQueryString();

        $exportQuery = array_merge($request->except('page'), ['segment' => $segment]);

        return view('admin.calls.listing', [
            'segment' => $segment,
            'config' => $config,
            'filters' => $filters,
            'calls' => $calls,
            'statCards' => $this->listingStats($request, $segment),
            'exportQuery' => $exportQuery,
        ]);
    }

    /**
     * @return array{title: string, heading: string, subheading: string, empty: string, filters: list<string>, auto_refresh: int|null}
     */
    private function segmentConfig(string $segment): array
    {
        return match ($segment) {
            'live' => [
                'title' => 'Live calls',
                'heading' => 'Live calls',
                'subheading' => 'Ringing and active calls, refreshed automatically',
                'empty' => 'No calls are live right now.',
                'filters' => ['search', 'media', 'type', 'sort'],
                'auto_refresh' => 15,
            ],
            'missed' => [
                'title' => 'Missed calls',
                'heading' => 'Missed calls',
                'subheading' => 'Rejected, cancelled, unanswered or timed out calls',
                'empty' => 'No missed calls match this filter.',
                'filters' => ['search', 'media', 'type', 'sort', 'dates'],
                'auto_refresh' => null,
            ],
            'video' => [
                'title' => 'Video calls',
                'heading' => 'Video calls',
                'subheading' => 'Video call activity across the platform',
                'empty' => 'No video calls match this filter.',
                'filters' => ['search', 'status', 'type', 'sort', 'dates'],
                'auto_refresh' => null,
            ],
            'group' => [
                'title' => 'Group calls',
                'heading' => 'Group calls',
                'subheading' => 'Multi-party call activity across the platform',
                'empty' => 'No group calls match this filter.',
                'filters' => ['search', 'status', 'media', 'sort', 'dates'],
                'auto_refresh' => null,
            ],
            default => [
                'title' => 'Call history',
                'heading' => 'Call history',
                'subheading' => 'Every call across all conversations',
                'empty' => 'No calls match this search.',
                'filters' => ['search', 'status', 'media', 'type', 'reason', 'sort', 'dates'],
                'auto_refresh' => null,
            ],
        };
    }

    /**
     * @return array{search: string, status: string, media: string, type: string, reason: string, sort: string}
     */
    private function listFilters(Request $request, string $segment): array
    {
        $search = trim((string) $request->query('q'));
        $status = (string) $request->query('status', 'all');
        $media = (string) $request->query('media', 'all');
        $type = (string) $request->query('type', 'all');
        $reason = (string) $request->query('reason', 'all');

        if (! in_array($status, ['all', Call::STATUS_RINGING, Call::STATUS_ACTIVE, Call::STATUS_ENDED], true)) {
            $status = 'all';
        }

        if (! in_array($media, ['all', Call::MEDIA_AUDIO, Call::MEDIA_VIDEO], true)) {
            $media = 'all';
        }

        if (! in_array($type, ['all', Call::TYPE_DIRECT, Call::TYPE_GROUP], true)) {
            $type = 'all';
        }

        if (! in_array($reason, array_merge(['all'], self::MISSED_REASONS, ['ended']), true)) {
            $reason = 'all';
        }

        if (in_array($segment, ['live', 'missed'], true)) {
            $status = 'all';
            $reason = 'all';
        }

        if ($segment === 'video') {
            $media = 'all';
        }

        if ($segment === 'group') {
            $type = 'all';
        }

        [$sort] = $this->resolveSort($request, ['newest' => 'id', 'oldest' => 'id'], 'newest');

        return compact('search', 'status', 'media', 'type', 'reason', 'sort');
    }

    /**
     * @param  array{search: string, status: string, media: string, type: string, reason: string, sort: string}  $filters
     */
    private function filteredCalls(Request $request, string $segment, array $filters): Builder
    {
        $query = Call::query()
            ->with(['caller', 'callee'])
            ->when($filters['search'] !== '', function (Builder $query) use ($filters): void {
                $query->where(function (Builder $query) use ($filters): void {
                    $query->whereHas('caller', function (Builder $query) use ($filters): void {
                        $query->matchingSearch($filters['search']);
                    })->orWhereHas('callee', function (Builder $query) use ($filters): void {
                        $query->matchingSearch($filters['search']);
                    });
                });
            })
            ->when($segment === 'live', fn (Builder $query) => $query->whereIn('status', [Call::STATUS_RINGING, Call::STATUS_ACTIVE]))
            ->when($segment === 'missed', fn (Builder $query) => $query
                ->where('status', Call::STATUS_ENDED)
                ->whereIn('ended_reason', self::MISSED_REASONS))
            ->when($segment === 'video', fn (Builder $query) => $query->where('media', Call::MEDIA_VIDEO))
            ->when($segment === 'group', fn (Builder $query) => $query->where('type', Call::TYPE_GROUP))
            ->when($filters['status'] !== 'all', fn (Builder $query) => $query->where('status', $filters['status']))
            ->when($filters['media'] !== 'all', fn (Builder $query) => $query->where('media', $filters['media']))
            ->when($filters['type'] !== 'all', fn (Builder $query) => $query->where('type', $filters['type']))
            ->when($filters['reason'] !== 'all', fn (Builder $query) => $query->where('ended_reason', $filters['reason']));

        return $this->applyDateRange($query, $request, 'created_at');
    }

    /**
     * @return list<array{label: string, value: int, hint: string, tone: string, display?: string}>
     */
    private function listingStats(Request $request, string $segment): array
    {
        $window = $this->applyDateRange(Call::query(), $request);
        $liveStatuses = [Call::STATUS_RINGING, Call::STATUS_ACTIVE];
        $avgDuration = $segment === 'history' ? $this->averageDuration(clone $window) : 0;
        $videoDuration = $segment === 'video' ? $this->averageDuration((clone $window)->where('media', Call::MEDIA_VIDEO)) : 0;

        return match ($segment) {
            'live' => [
                [
                    'label' => 'Live now',
                    'value' => (clone $window)->whereIn('status', $liveStatuses)->count(),
                    'hint' => 'Calls in progress',
                    'tone' => 'is-green',
                ],
                [
                    'label' => 'Ringing',
                    'value' => (clone $window)->where('status', Call::STATUS_RINGING)->count(),
                    'hint' => 'Waiting to be answered',
                    'tone' => 'is-amber',
                ],
                [
                    'label' => 'Connected',
                    'value' => (clone $window)->where('status', Call::STATUS_ACTIVE)->count(),
                    'hint' => 'Answered and active',
                    'tone' => 'is-blue',
                ],
                [
                    'label' => 'Video live',
                    'value' => (clone $window)->whereIn('status', $liveStatuses)->where('media', Call::MEDIA_VIDEO)->count(),
                    'hint' => 'Video among live calls',
                    'tone' => 'is-violet',
                ],
            ],
            'missed' => [
                [
                    'label' => 'Missed calls',
                    'value' => (clone $window)->where('status', Call::STATUS_ENDED)->whereIn('ended_reason', self::MISSED_REASONS)->count(),
                    'hint' => 'In the selected window',
                    'tone' => 'is-red',
                ],
                [
                    'label' => 'Today',
                    'value' => Call::query()
                        ->where('status', Call::STATUS_ENDED)
                        ->whereIn('ended_reason', self::MISSED_REASONS)
                        ->where('ended_at', '>=', now()->startOfDay())
                        ->count(),
                    'hint' => 'Since midnight',
                    'tone' => 'is-amber',
                ],
                [
                    'label' => 'No answer',
                    'value' => (clone $window)->where('ended_reason', 'no_answer')->count(),
                    'hint' => 'Rang out unanswered',
                    'tone' => 'is-blue',
                ],
                [
                    'label' => 'Rejected',
                    'value' => (clone $window)->where('ended_reason', 'rejected')->count(),
                    'hint' => 'Declined by recipient',
                    'tone' => 'is-violet',
                ],
            ],
            'video' => [
                [
                    'label' => 'Video calls',
                    'value' => (clone $window)->where('media', Call::MEDIA_VIDEO)->count(),
                    'hint' => 'In the selected window',
                    'tone' => 'is-violet',
                ],
                [
                    'label' => 'Today',
                    'value' => Call::query()->where('media', Call::MEDIA_VIDEO)->where('created_at', '>=', now()->startOfDay())->count(),
                    'hint' => 'Since midnight',
                    'tone' => 'is-blue',
                ],
                [
                    'label' => 'Live video',
                    'value' => (clone $window)->where('media', Call::MEDIA_VIDEO)->whereIn('status', $liveStatuses)->count(),
                    'hint' => 'Currently in progress',
                    'tone' => 'is-green',
                ],
                [
                    'label' => 'Avg duration',
                    'value' => $videoDuration,
                    'hint' => 'Answered video calls',
                    'tone' => 'is-amber',
                    'display' => $this->durationLabel($videoDuration),
                ],
            ],
            'group' => [
                [
                    'label' => 'Group calls',
                    'value' => (clone $window)->where('type', Call::TYPE_GROUP)->count(),
                    'hint' => 'In the selected window',
                    'tone' => 'is-amber',
                ],
                [
                    'label' => 'Live groups',
                    'value' => (clone $window)->where('type', Call::TYPE_GROUP)->whereIn('status', $liveStatuses)->count(),
                    'hint' => 'Currently in progress',
                    'tone' => 'is-green',
                ],
                [
                    'label' => 'Video groups',
                    'value' => (clone $window)->where('type', Call::TYPE_GROUP)->where('media', Call::MEDIA_VIDEO)->count(),
                    'hint' => 'Group calls with video',
                    'tone' => 'is-violet',
                ],
                [
                    'label' => 'Ended groups',
                    'value' => (clone $window)->where('type', Call::TYPE_GROUP)->where('status', Call::STATUS_ENDED)->count(),
                    'hint' => 'Completed or dropped',
                    'tone' => 'is-blue',
                ],
            ],
            default => [
                [
                    'label' => 'Calls',
                    'value' => (clone $window)->count(),
                    'hint' => 'In the selected window',
                    'tone' => 'is-blue',
                ],
                [
                    'label' => 'Ended',
                    'value' => (clone $window)->where('status', Call::STATUS_ENDED)->count(),
                    'hint' => 'Completed or missed',
                    'tone' => 'is-green',
                ],
                [
                    'label' => 'Missed',
                    'value' => (clone $window)->where('status', Call::STATUS_ENDED)->whereIn('ended_reason', self::MISSED_REASONS)->count(),
                    'hint' => 'Rejected, cancelled or timed out',
                    'tone' => 'is-red',
                ],
                [
                    'label' => 'Avg duration',
                    'value' => $avgDuration,
                    'hint' => 'Answered calls',
                    'tone' => 'is-violet',
                    'display' => $this->durationLabel($avgDuration),
                ],
            ],
        };
    }

    private function averageDuration(Builder $query): int
    {
        $durations = (clone $query)
            ->whereNotNull('answered_at')
            ->whereNotNull('ended_at')
            ->get(['answered_at', 'ended_at'])
            ->map(fn (Call $call) => $call->durationSeconds())
            ->filter();

        return $durations->isNotEmpty() ? (int) round($durations->avg()) : 0;
    }

    private function durationLabel(int $seconds): string
    {
        return intdiv($seconds, 60).':'.str_pad((string) ($seconds % 60), 2, '0', STR_PAD_LEFT);
    }

    private function resolveSegment(string $segment): string
    {
        return in_array($segment, self::SEGMENTS, true) ? $segment : 'history';
    }
}
