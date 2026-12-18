<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\InteractsWithAdminPanel;
use App\Modules\Harvest\Connectors\ConnectorRegistry;
use App\Modules\Harvest\Models\HarvestItem;
use App\Modules\Harvest\Models\HarvestSource;
use App\Modules\Harvest\Services\HarvestReviewer;
use App\Modules\Harvest\Services\HarvestRunner;
use App\Modules\Harvest\Support\HarvestTargets;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Throwable;

/**
 * The content approval queue and the sources that fill it.
 *
 * Two jobs in one controller because they are the two halves of one question:
 * "what is waiting" and "who is sending it". A source row is only ever edited by
 * an admin — it decides which hosts this application is willing to talk to — and
 * nothing here writes a catalogue table except through `HarvestReviewer`.
 */
class AdminHarvestController extends Controller
{
    use InteractsWithAdminPanel;

    private const STATUSES = [
        HarvestItem::STATUS_PENDING,
        HarvestItem::STATUS_APPROVED,
        HarvestItem::STATUS_REJECTED,
        HarvestItem::STATUS_SKIPPED,
        HarvestItem::STATUS_FAILED,
    ];

    public function index(Request $request): View
    {
        $target = $this->target($request);
        $status = $this->status($request);
        $search = trim((string) $request->query('q'));

        $items = HarvestItem::query()
            ->with('source:id,name,slug,kind')
            ->when($target !== '', fn ($query) => $query->where('target', $target))
            ->where('status', $status)
            ->when($search !== '', fn ($query) => $query->where(static function ($query) use ($search): void {
                $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $search).'%';
                $query->where('title', 'like', $like)->orWhere('summary', 'like', $like);
            }))
            ->orderByDesc('id')
            ->paginate(25)
            ->withQueryString();

        return view('admin.harvest.index', [
            'target' => $target,
            'status' => $status,
            'search' => $search,
            'items' => $items,
            'tabs' => $this->tabs(),
            'counts' => $this->counts($status),
            'sources' => HarvestSource::query()
                ->withCount(['items as pending_count' => fn ($query) => $query->where('status', HarvestItem::STATUS_PENDING)])
                ->orderBy('name')
                ->get(),
            'statuses' => self::STATUSES,
        ]);
    }

    public function show(HarvestItem $item): View
    {
        $item->load(['source', 'reviewer:id,name']);

        return view('admin.harvest.show', [
            'item' => $item,
            'history' => HarvestItem::query()
                ->where('harvest_source_id', $item->harvest_source_id)
                ->where('external_id', $item->external_id)
                ->whereKeyNot($item->getKey())
                ->orderByDesc('id')
                ->limit(20)
                ->get(),
            'subject' => $item->subject,
        ]);
    }

    public function approve(
        Request $request,
        HarvestItem $item,
        HarvestReviewer $reviewer,
    ): RedirectResponse {
        try {
            $result = $reviewer->approve($item, $request->user());
        } catch (ValidationException $exception) {
            return back()->withErrors($exception->errors());
        } catch (Throwable $exception) {
            $item->forceFill([
                'status' => HarvestItem::STATUS_FAILED,
                'message' => $exception->getMessage(),
            ])->save();

            return back()->with('error', 'Could not publish this: '.$exception->getMessage());
        }

        return back()->with('status', $result->describe());
    }

    public function reject(Request $request, HarvestItem $item, HarvestReviewer $reviewer): RedirectResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:255'],
        ]);

        try {
            $reviewer->reject($item, $request->user(), $validated['reason']);
        } catch (ValidationException $exception) {
            return back()->withErrors($exception->errors());
        }

        return back()->with('status', 'Rejected. The source may offer this again if it changes its mind.');
    }

    public function bulk(Request $request, HarvestReviewer $reviewer): RedirectResponse
    {
        $validated = $request->validate([
            'action' => ['required', 'in:approve,reject'],
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['required', 'integer'],
            'reason' => ['required_if:action,reject', 'nullable', 'string', 'max:255'],
        ]);

        $items = HarvestItem::query()
            ->whereIn('id', $validated['ids'])
            ->where('status', HarvestItem::STATUS_PENDING)
            ->orderBy('id')
            ->get();

        if ($items->isEmpty()) {
            return back()->with('error', 'Nothing waiting for review in that selection.');
        }

        if ($validated['action'] === 'reject') {
            foreach ($items as $each) {
                $reviewer->reject($each, $request->user(), (string) ($validated['reason'] ?? 'Not usable as it is.'));
            }

            return back()->with('status', 'Rejected '.$items->count().' proposals.');
        }

        $outcome = $reviewer->approveMany($items, $request->user());

        return back()->with(
            $outcome['failed'] === [] ? 'status' : 'error',
            'Approved '.$outcome['approved'].' of '.$items->count().'.'
            .($outcome['failed'] === [] ? '' : ' Not written: '.implode(' · ', $outcome['failed'])),
        );
    }

    public function runNow(Request $request, HarvestSource $source, HarvestRunner $runner): RedirectResponse
    {
        $run = $runner->run($source, actor: $request->user());

        return back()->with($run->succeeded() ? 'status' : 'error', $run->describe());
    }

    public function sources(): View
    {
        $sources = HarvestSource::query()
            ->withCount(['items as pending_count' => fn ($query) => $query->where('status', HarvestItem::STATUS_PENDING)])
            ->withCount('items')
            ->orderBy('target')
            ->orderBy('name')
            ->get();

        return view('admin.harvest.sources', [
            'sources' => $sources,
            'targets' => HarvestTargets::enabled(),
            'labels' => HarvestTargets::labels(),
        ]);
    }

    public function createSource(): View
    {
        return $this->sourceForm(new HarvestSource([
            'review_required' => true,
            'enabled' => true,
            'max_items' => 100,
            'schedule' => HarvestSource::SCHEDULE_DAILY,
            'on_change' => HarvestSource::ON_CHANGE_APPROVE,
        ]));
    }

    public function storeSource(Request $request): RedirectResponse
    {
        $validated = $this->validateSource($request);

        $source = HarvestSource::create($validated + ['slug' => HarvestSource::slugFor($validated['name'], $validated['target'])]);

        return redirect()
            ->route('admin.harvest.sources.show', $source)
            ->with('status', 'Source saved. Run it when you are ready — nothing is public until an approval.');
    }

    public function editSource(HarvestSource $source): View
    {
        return $this->sourceForm($source);
    }

    public function updateSource(Request $request, HarvestSource $source): RedirectResponse
    {
        $validated = $this->validateSource($request);

        $source->fill($validated)->save();

        return redirect()
            ->route('admin.harvest.sources.show', $source)
            ->with('status', 'Source updated.');
    }

    public function showSource(HarvestSource $source): View
    {
        return view('admin.harvest.source-show', [
            'source' => $source->load(['items' => fn ($query) => $query->orderByDesc('id')->limit(30)]),
            'stats' => $this->sourceStats($source),
        ]);
    }

    public function toggleSource(HarvestSource $source): RedirectResponse
    {
        $source->forceFill(['enabled' => ! $source->enabled])->save();

        return back()->with('status', $source->enabled ? 'Source enabled.' : 'Source paused.');
    }

    public function destroySource(HarvestSource $source): RedirectResponse
    {
        $pending = $source->items()->where('status', HarvestItem::STATUS_PENDING)->count();

        if ($pending > 0) {
            return back()->with('error', 'This source still has '.$pending.' proposal(s) waiting. Reject them first.');
        }

        $source->delete();

        return redirect()->route('admin.harvest.sources')->with('status', 'Source removed. Published catalogue rows were left alone.');
    }

    private function sourceForm(HarvestSource $source): View
    {
        $fields = [];

        foreach (HarvestTargets::enabled() as $target) {
            $fields[$target] = HarvestTargets::get($target)['preview'];
        }

        return view('admin.harvest.source', [
            'source' => $source,
            'targets' => HarvestTargets::enabled(),
            'labels' => HarvestTargets::labels(),
            'connectorKinds' => ConnectorRegistry::options(),
            'targetFields' => $fields,
        ]);
    }

    /**
     * @return array<string, int>
     */
    private function counts(string $status): array
    {
        $counts = [];

        foreach (self::STATUSES as $each) {
            $counts[$each] = HarvestItem::query()->where('status', $each)->count();
        }

        $counts['weak'] = HarvestItem::query()
            ->where('status', HarvestItem::STATUS_PENDING)
            ->get(['id', 'target', 'confidence'])
            ->filter(fn (HarvestItem $item) => $item->isWeak())
            ->count();

        return $counts + ['active' => $counts[$status] ?? 0];
    }

    /**
     * @return array<string, array{label: string, icon: string, pending: int}> target => tab
     */
    private function tabs(): array
    {
        $rows = [];

        foreach (HarvestTargets::enabled() as $target) {
            $rows[$target] = [
                'label' => HarvestTargets::label($target),
                'icon' => HarvestTargets::icon($target),
                'pending' => HarvestItem::query()->where('target', $target)->where('status', HarvestItem::STATUS_PENDING)->count(),
            ];
        }

        return $rows;
    }

    /**
     * @return array<string, mixed>
     */
    private function sourceStats(HarvestSource $source): array
    {
        $items = $source->items();

        return [
            'total' => (clone $items)->count(),
            'pending' => (clone $items)->where('status', HarvestItem::STATUS_PENDING)->count(),
            'approved' => (clone $items)->where('status', HarvestItem::STATUS_APPROVED)->count(),
            'rejected' => (clone $items)->where('status', HarvestItem::STATUS_REJECTED)->count(),
            'skipped' => (clone $items)->whereIn('status', [HarvestItem::STATUS_SKIPPED, HarvestItem::STATUS_FAILED])->count(),
        ];
    }

    private function target(Request $request): string
    {
        $target = (string) $request->query('target');

        return in_array($target, HarvestTargets::enabled(), true) ? $target : '';
    }

    private function status(Request $request): string
    {
        $status = (string) $request->query('status', HarvestItem::STATUS_PENDING);

        return in_array($status, self::STATUSES, true) ? $status : HarvestItem::STATUS_PENDING;
    }

    /**
     * @return array<string, mixed>
     */
    private function validateSource(Request $request): array
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'target' => ['required', 'in:'.implode(',', HarvestTargets::enabled())],
            'kind' => ['required', 'in:'.implode(',', array_keys(ConnectorRegistry::options()))],
            'url' => ['nullable', 'url:https', 'max:500'],
            'query' => ['nullable', 'string', 'max:5000'],
            'hosts' => ['nullable', 'string', 'max:500'],
            'params' => ['nullable', 'string', 'max:4000'],
            'on_change' => ['required', 'in:approve,auto,ignore'],
            'schedule' => ['required', 'in:hourly,daily,weekly'],
            'max_items' => ['required', 'integer', 'min:1', 'max:500'],
            'review_required' => ['boolean'],
            'enabled' => ['boolean'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $this->checkShape($validated);

        return [
            'name' => $validated['name'],
            'target' => $validated['target'],
            'kind' => $validated['kind'],
            'url' => $this->nullableText($validated['url'] ?? null),
            'query' => $this->nullableText($validated['query'] ?? null),
            'hosts' => $this->hosts((string) ($validated['hosts'] ?? '')),
            'params' => $this->params((string) ($validated['params'] ?? '')),
            'on_change' => $validated['on_change'],
            'schedule' => $validated['schedule'],
            'max_items' => (int) $validated['max_items'],
            'review_required' => $request->boolean('review_required'),
            'enabled' => $request->boolean('enabled'),
            'notes' => $this->nullableText($validated['notes'] ?? null),
        ];
    }

    /**
     * A source that cannot be fetched is worse than no source: it queues nothing
     * and looks like it did. Each connector shape needs one thing to be present.
     *
     * @param  array<string, mixed>  $validated
     */
    private function checkShape(array $validated): void
    {
        $needs = [
            'json' => ['url', 'an address to read the JSON from'],
            'html' => ['url', 'an address of the page to read'],
            'overpass' => ['query', 'the Overpass query to send'],
            'file' => ['query', 'the path to the file, inside the application folder'],
            'wiktionary' => ['params', 'the words to read, as {"words":["mingalabar","lonphy"]}'],
            'commons' => ['params', 'what to search for, as {"search":"Inle Lake video"}'],
        ];

        $rule = $needs[$validated['kind']] ?? null;

        if ($rule === null) {
            return;
        }

        [$field, $hint] = $rule;

        if (! $this->hasValue($validated, $field)) {
            throw ValidationException::withMessages([
                $field => 'A '.$validated['kind'].' source needs '.$hint.'.',
            ]);
        }

        if ($validated['kind'] !== 'file'
            && $this->hasValue($validated, 'url')
            && ! str_starts_with((string) $validated['url'], 'https://')) {
            throw ValidationException::withMessages([
                'url' => 'A harvest source must be addressed over https, so nothing is fetched in the clear.',
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function hasValue(array $validated, string $field): bool
    {
        $value = $validated[$field] ?? null;

        if (is_string($value)) {
            return trim($value) !== '' && $value !== '[]';
        }

        return filled($value);
    }

    /**
     * @return list<string>|null
     */
    private function hosts(string $raw): ?array
    {
        $hosts = array_values(array_filter(array_map(
            static fn (string $host): string => strtolower(trim($host)),
            preg_split('/[\s,;]+/u', $raw) ?: [],
        )));

        return $hosts === [] ? null : $hosts;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function params(string $raw): ?array
    {
        $raw = trim($raw);

        if ($raw === '') {
            return null;
        }

        $decoded = json_decode($raw, true);

        if (! is_array($decoded)) {
            throw ValidationException::withMessages([
                'params' => 'Parameters must be a JSON object, e.g. {"search":"bus route 30"}.',
            ]);
        }

        return $decoded;
    }

    private function nullableText(?string $value): ?string
    {
        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }
}
