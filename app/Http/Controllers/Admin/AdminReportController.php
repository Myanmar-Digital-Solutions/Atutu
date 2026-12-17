<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\InteractsWithAdminPanel;
use App\Modules\Chat\Models\Message;
use App\Modules\Moments\Models\Moment;
use App\Modules\Notifications\Services\NotificationService;
use App\Modules\Reports\Models\Report;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Users\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminReportController extends Controller
{
    use InteractsWithAdminPanel;

    public function index(Request $request): View
    {
        $status = (string) $request->query('status', 'overview');
        $category = (string) $request->query('category', 'all');
        $targetType = (string) $request->query('target_type', 'all');
        $search = trim((string) $request->query('q'));

        if (! in_array($status, ['overview', 'queue', 'all', ...Report::STATUSES], true)) {
            $status = 'overview';
        }

        if (! in_array($category, ['all', ...Report::CATEGORIES], true)) {
            $category = 'all';
        }

        [$sort] = $this->resolveSort($request, [
            'newest' => 'id',
            'oldest' => 'id',
        ], 'newest');

        $targetTypes = Report::query()
            ->select('reportable_type')
            ->distinct()
            ->pluck('reportable_type')
            ->filter()
            ->mapWithKeys(fn (string $type) => [class_basename($type) => $type]);

        if ($targetType !== 'all' && ! $targetTypes->has($targetType)) {
            $targetType = 'all';
        }

        $reports = $status === 'overview'
            ? Report::query()->whereRaw('1 = 0')->paginate(100)
            : $this->filteredReports($request, $status, $category, $targetType, $search, $targetTypes)
                ->when($sort === 'oldest', fn (Builder $q) => $q->orderBy('id'), fn (Builder $q) => $q->orderByDesc('id'))
                ->paginate(100)
                ->withQueryString();

        $counts = Report::query()
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status')
            ->map(fn ($total) => (int) $total);

        $openAge = Report::query()
            ->whereIn('status', [Report::STATUS_OPEN, Report::STATUS_REVIEWING])
            ->get(['created_at'])
            ->map(fn (Report $report) => $report->created_at?->diffInHours(now()))
            ->filter();

        $stats = [
            'open' => (int) ($counts[Report::STATUS_OPEN] ?? 0),
            'reviewing' => (int) ($counts[Report::STATUS_REVIEWING] ?? 0),
            'resolved' => (int) ($counts[Report::STATUS_RESOLVED] ?? 0),
            'dismissed' => (int) ($counts[Report::STATUS_DISMISSED] ?? 0),
            'resolved_today' => Report::query()
                ->whereIn('status', [Report::STATUS_RESOLVED, Report::STATUS_DISMISSED])
                ->where('reviewed_at', '>=', now()->startOfDay())
                ->count(),
            'avg_age' => $openAge->isNotEmpty() ? (int) round($openAge->avg()) : 0,
            'over_sla' => Report::query()
                ->whereIn('status', [Report::STATUS_OPEN, Report::STATUS_REVIEWING])
                ->where('created_at', '<', now()->subDay())
                ->count(),
            'total' => (int) $counts->sum(),
        ];

        $series = $this->dailySeries($request, 'reports', 'created_at', 'COUNT(*)', 14);

        $categoryBreakdown = Report::query()
            ->selectRaw('category, COUNT(*) as total')
            ->groupBy('category')
            ->orderByDesc('total')
            ->pluck('total', 'category')
            ->map(fn ($total) => (int) $total);

        return view('admin.reports.index', compact(
            'reports',
            'counts',
            'search',
            'status',
            'category',
            'targetType',
            'targetTypes',
            'sort',
            'stats',
            'series',
            'categoryBreakdown',
        ));
    }

    public function exportList(Request $request, AuditLogger $audit): StreamedResponse
    {
        $status = (string) $request->query('status', 'all');
        $category = (string) $request->query('category', 'all');
        $targetType = (string) $request->query('target_type', 'all');
        $search = trim((string) $request->query('q'));

        if (! in_array($status, ['queue', 'all', ...Report::STATUSES], true)) {
            $status = 'all';
        }

        $targetTypes = Report::query()
            ->select('reportable_type')
            ->distinct()
            ->pluck('reportable_type')
            ->filter()
            ->mapWithKeys(fn (string $type) => [class_basename($type) => $type]);

        if ($targetType !== 'all' && ! $targetTypes->has($targetType)) {
            $targetType = 'all';
        }

        $rows = $this->filteredReports($request, $status, $category, $targetType, $search, $targetTypes)
            ->orderByDesc('id')
            ->cursor()
            ->map(fn (Report $report) => [
                $report->id,
                $report->status,
                $report->category,
                class_basename($report->reportable_type),
                $report->reportable_id,
                $report->reporter?->displayName(),
                $report->reporter_id,
                $report->description,
                $report->reviewed_by,
                optional($report->reviewed_at)->toDateTimeString(),
                $report->resolution_note,
                optional($report->created_at)->toDateTimeString(),
            ]);

        $audit->log('admin.reports_exported', $request->user(), null, [
            'status' => $status,
            'category' => $category,
        ]);

        return $this->csvDownload(
            'atutu-reports-'.now()->format('Ymd-His').'.csv',
            ['ID', 'Status', 'Category', 'Target type', 'Target ID', 'Reporter', 'Reporter ID', 'Description', 'Reviewer ID', 'Reviewed', 'Resolution note', 'Submitted'],
            $rows,
        );
    }

    public function bulk(Request $request, AuditLogger $audit, NotificationService $notifications): RedirectResponse
    {
        $validated = $request->validate([
            'action' => ['required', 'in:resolve,dismiss,reviewing'],
            'ids' => ['required', 'array', 'min:1', 'max:200'],
            'ids.*' => ['integer'],
        ]);

        $status = match ($validated['action']) {
            'resolve' => Report::STATUS_RESOLVED,
            'dismiss' => Report::STATUS_DISMISSED,
            default => Report::STATUS_REVIEWING,
        };

        $reports = Report::query()
            ->whereKey($this->selectedIds($request))
            ->whereIn('status', [Report::STATUS_OPEN, Report::STATUS_REVIEWING])
            ->get();

        foreach ($reports as $report) {
            $report->forceFill([
                'status' => $status,
                'reviewed_by' => $request->user()->id,
                'reviewed_at' => $status === Report::STATUS_REVIEWING ? $report->reviewed_at : now(),
            ])->save();

            $audit->log('admin.report_bulk_reviewed', $request->user(), $report, ['status' => $status]);

            if ($status !== Report::STATUS_REVIEWING) {
                $notifications->notify(
                    $report->reporter_id,
                    'report.reviewed',
                    'Report reviewed',
                    'Your report was '.$status.'. Thank you for keeping the community safe.',
                    ['report_id' => $report->id, 'status' => $status],
                );
            }
        }

        return back()->with('status', ucfirst($status).' applied to '.$reports->count().' report(s).');
    }

    public function markReviewing(Request $request, Report $report, AuditLogger $audit): RedirectResponse
    {
        if (! $report->isOpen()) {
            return back()->with('status', 'This report has already been reviewed.');
        }

        $report->forceFill([
            'status' => Report::STATUS_REVIEWING,
            'reviewed_by' => $request->user()->id,
        ])->save();

        $audit->log('admin.report_reviewing', $request->user(), $report);

        return back()->with('status', 'Report #'.$report->id.' is now being reviewed.');
    }

    public function show(Report $report): View
    {
        $report->load(['reporter', 'reviewer', 'reportable']);

        $relatedReports = Report::query()
            ->where('reportable_type', $report->reportable_type)
            ->where('reportable_id', $report->reportable_id)
            ->whereKeyNot($report->id)
            ->with('reporter')
            ->latest('id')
            ->take(10)
            ->get();

        $reporterHistory = Report::query()
            ->where('reporter_id', $report->reporter_id)
            ->whereKeyNot($report->id)
            ->latest('id')
            ->take(8)
            ->get();

        return view('admin.reports.show', compact('report', 'relatedReports', 'reporterHistory'));
    }

    public function resolve(
        Request $request,
        Report $report,
        AuditLogger $audit,
        NotificationService $notifications,
    ): RedirectResponse {
        if (! $report->isOpen()) {
            return back()->with('status', 'This report has already been reviewed.');
        }

        $validated = $request->validate([
            'status' => ['required', Rule::in([Report::STATUS_RESOLVED, Report::STATUS_DISMISSED])],
            'resolution_note' => ['nullable', 'string', 'max:1000'],
            'action' => ['nullable', Rule::in(['none', 'delete_moment', 'ban_user'])],
        ]);

        $action = $validated['action'] ?? 'none';
        $report->loadMissing('reportable');

        if ($action === 'delete_moment' && $report->reportable instanceof Moment) {
            $report->reportable->delete();
        }

        if ($action === 'ban_user') {
            $target = $this->targetUser($report);

            if ($target !== null && ! $target->isAdmin() && $target->id !== $request->user()->id) {
                $target->forceFill(['banned_at' => now()])->save();
                $target->tokens()->delete();
            }
        }

        $report->forceFill([
            'status' => $validated['status'],
            'reviewed_by' => $request->user()->id,
            'reviewed_at' => now(),
            'resolution_note' => $validated['resolution_note'] ?? null,
        ])->save();

        $audit->log('admin.report_reviewed', $request->user(), $report, [
            'status' => $report->status,
            'action' => $action,
        ]);

        $notifications->notify(
            $report->reporter_id,
            'report.reviewed',
            'Report reviewed',
            'Your report was '.$report->status.'. Thank you for keeping the community safe.',
            ['report_id' => $report->id, 'status' => $report->status],
        );

        return redirect()
            ->route('admin.reports.show', $report)
            ->with('status', 'Report #'.$report->id.' marked '.$report->status.'.');
    }

    private function filteredReports(
        Request $request,
        string $status,
        string $category,
        string $targetType,
        string $search,
        $targetTypes,
    ): Builder {
        $query = Report::query()
            ->with(['reporter', 'reviewer'])
            ->when($status === 'queue', fn (Builder $query) => $query->whereIn('status', [Report::STATUS_OPEN, Report::STATUS_REVIEWING]))
            ->when($status === 'open', fn (Builder $query) => $query->where('status', Report::STATUS_OPEN))
            ->when($status === 'reviewing', fn (Builder $query) => $query->where('status', Report::STATUS_REVIEWING))
            ->when($status === 'resolved', fn (Builder $query) => $query->where('status', Report::STATUS_RESOLVED))
            ->when($status === 'dismissed', fn (Builder $query) => $query->where('status', Report::STATUS_DISMISSED))
            ->when($category !== 'all', fn (Builder $query) => $query->where('category', $category))
            ->when($targetType !== 'all' && $targetTypes->has($targetType), fn (Builder $query) => $query->where('reportable_type', $targetTypes[$targetType]))
            ->when($search !== '', function (Builder $query) use ($search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->where('description', 'like', "%{$search}%")
                        ->orWhere('id', 'like', "%{$search}%")
                        ->orWhereHas('reporter', function (Builder $query) use ($search): void {
                            $query->matchingSearch($search);
                        });
                });
            });

        return $this->applyDateRange($query, $request, 'created_at');
    }

    private function targetUser(Report $report): ?User
    {
        return match (true) {
            $report->reportable instanceof User => $report->reportable,
            $report->reportable instanceof Moment => $report->reportable->author,
            $report->reportable instanceof Message => $report->reportable->sender,
            default => null,
        };
    }
}
