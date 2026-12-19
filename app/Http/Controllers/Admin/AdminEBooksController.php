<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\InteractsWithAdminPanel;
use App\Modules\EBooks\Models\EBookEpisode;
use App\Modules\EBooks\Models\EBookFile;
use App\Modules\EBooks\Models\EBookPrintEdition;
use App\Modules\EBooks\Models\EBookPromotion;
use App\Modules\EBooks\Models\EBookRental;
use App\Modules\EBooks\Models\EBookRentalPlan;
use App\Modules\EBooks\Models\EBookSeries;
use App\Modules\EBooks\Services\EBookRentalService;
use App\Modules\EBooks\Support\EBookStorage;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use App\Modules\Shop\Models\Product;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * The desk behind the Books tile. Shop already sells the catalogue, so nothing here touches
 * prices, stock or `products.digital_path`; this panel runs the reading side — what borrowing
 * costs, what is free today, which serial is waiting on its next chapter, which files a title
 * actually ships, and how a reader orders the paper copy.
 */
class AdminEBooksController extends Controller
{
    use InteractsWithAdminPanel;

    public function index(): View
    {
        $titles = fn (): Builder => Product::query()->where('product_type', Product::TYPE_EBOOK);

        $files = EBookFile::query()
            ->selectRaw('kind, COUNT(*) as aggregate, COALESCE(SUM(size_kb), 0) as total_kb')
            ->groupBy('kind')
            ->get()
            ->keyBy('kind');

        $stats = [
            'titles' => $titles()->count(),
            'titles_live' => $titles()->where('is_active', true)->count(),
            'authors' => $titles()->where(fn (Builder $q) => $q->whereNotNull('author_name')->where('author_name', '!=', ''))->distinct()->count('author_name'),
            'audio_hours' => (int) round(((int) EBookFile::query()->where('kind', EBookFile::KIND_AUDIO)->sum('duration_seconds')) / 3600),
            'stored_mb' => (int) round(((int) EBookFile::query()->sum('size_kb')) / 1024),
            'rentals_open' => EBookRental::query()->live()->count(),
            'rentals_due' => EBookRental::query()->due()->count(),
            'rentals_overdue' => EBookRental::query()->overdueEnd()->count(),
            'billed_today' => (int) EBookRental::query()->whereDate('last_billed_at', today())->sum('amount_billed'),
            'plans_active' => EBookRentalPlan::query()->active()->count(),
            'series_active' => EBookSeries::query()->active()->count(),
            'episodes_scheduled' => EBookEpisode::query()->where('status', EBookEpisode::STATUS_SCHEDULED)->count(),
            'episodes_draft' => EBookEpisode::query()->where('status', EBookEpisode::STATUS_DRAFT)->count(),
            'promotions_live' => EBookPromotion::query()->live()->count(),
            'print_ready' => EBookPrintEdition::query()->orderable()->count(),
        ];

        $freeDay = [
            'enabled' => (bool) config('atutu.ebooks.free_day.enabled', true),
            'weekday' => (int) config('atutu.ebooks.free_day.weekday', 5),
            'on_today' => EBookPromotion::query()->live()->where('kind', EBookPromotion::KIND_FREE_DAY)->count(),
        ];

        $dueRentals = EBookRental::query()
            ->with(['user:id,name,username', 'product:id,name,author_name', 'plan:id,name,kind'])
            ->where('status', EBookRental::STATUS_ACTIVE)
            ->where(fn (Builder $query) => $query->whereNotNull('next_bill_at')->where('next_bill_at', '<=', now())
                ->orWhere('ends_at', '<=', now()))
            ->orderBy('ends_at')
            ->limit(10)
            ->get();

        $upcoming = EBookEpisode::query()
            ->with('series:id,slug,kind,cadence')
            ->where('status', EBookEpisode::STATUS_SCHEDULED)
            ->orderBy('published_at')
            ->limit(10)
            ->get();

        return view('admin.ebooks.index', compact('stats', 'files', 'freeDay', 'dueRentals', 'upcoming'));
    }

    /* ----------------------------------------------------------------- Borrowing * */

    public function plans(): View
    {
        return view('admin.ebooks.plans', [
            'plans' => EBookRentalPlan::query()->withCount('rentals')->orderBy('position')->orderBy('id')->get(),
            'defaults' => [
                'currency' => (string) config('atutu.ebooks.currency', 'MMK'),
                'daily_rate' => (float) config('atutu.ebooks.rental.daily_rate', 37.5),
                'period_days' => (int) config('atutu.ebooks.rental.period_days', 14),
                'club_titles' => (int) config('atutu.ebooks.rental.club_titles', 4),
            ],
        ]);
    }

    public function storePlan(Request $request, AuditLogger $audit): RedirectResponse
    {
        $data = $this->validatedPlan($request);
        $data['slug'] = $this->uniqueSlug(EBookRentalPlan::class, $data['name']);

        $plan = EBookRentalPlan::query()->create($data);

        $audit->log('admin.ebook_plan_created', $request->user(), $plan, ['kind' => $plan->kind]);

        return redirect()->route('admin.ebooks.plans')->with('status', 'Borrowing plan "'.$plan->name.'" created.');
    }

    public function updatePlan(Request $request, EBookRentalPlan $plan, AuditLogger $audit): RedirectResponse
    {
        $plan->fill($this->validatedPlan($request))->save();

        $audit->log('admin.ebook_plan_updated', $request->user(), $plan, ['kind' => $plan->kind]);

        return redirect()->route('admin.ebooks.plans')->with('status', 'Borrowing plan "'.$plan->name.'" updated.');
    }

    public function togglePlan(Request $request, EBookRentalPlan $plan, AuditLogger $audit): RedirectResponse
    {
        $plan->is_active = ! $plan->is_active;
        $plan->save();

        $audit->log('admin.ebook_plan_visibility', $request->user(), $plan, ['is_active' => $plan->is_active]);

        return back()->with('status', 'Plan "'.$plan->name.'" is now '.($plan->is_active ? 'on sale' : 'hidden').'.');
    }

    public function destroyPlan(Request $request, EBookRentalPlan $plan, AuditLogger $audit): RedirectResponse
    {
        if ($plan->rentals()->where('status', EBookRental::STATUS_ACTIVE)->exists()) {
            return back()->with('error', 'This plan still has open loans. Close them before deleting it.');
        }

        $name = $plan->name;
        $id = $plan->id;
        $plan->delete();

        $audit->log('admin.ebook_plan_deleted', $request->user(), null, ['plan_id' => $id, 'name' => $name]);

        return redirect()->route('admin.ebooks.plans')->with('status', 'Borrowing plan "'.$name.'" deleted.');
    }

    public function rentals(Request $request): View
    {
        $state = (string) $request->query('state', 'open');
        if (! in_array($state, ['all', 'open', 'due', 'overdue', 'expired', 'cancelled'], true)) {
            $state = 'open';
        }

        $search = trim((string) $request->query('q'));

        $rentals = EBookRental::query()
            ->with(['user:id,name,username,phone', 'product:id,name,author_name', 'plan:id,name,kind,daily_rate'])
            ->when($state === 'open', fn (Builder $query) => $query->live())
            ->when($state === 'due', fn (Builder $query) => $query->due())
            ->when($state === 'overdue', fn (Builder $query) => $query->overdueEnd())
            ->when($state === 'expired', fn (Builder $query) => $query->where('status', EBookRental::STATUS_EXPIRED))
            ->when($state === 'cancelled', fn (Builder $query) => $query->where('status', EBookRental::STATUS_CANCELLED))
            ->when($search !== '', fn (Builder $query) => $query->where(function (Builder $query) use ($search): void {
                $query->whereHas('product', fn (Builder $q) => $q->where('name', 'like', "%{$search}%"))
                    ->orWhereHas('user', fn (Builder $q) => $q->where('name', 'like', "%{$search}%")->orWhere('phone', 'like', "%{$search}%"));
            }))
            ->orderByDesc('id')
            ->paginate(60)
            ->withQueryString();

        return view('admin.ebooks.rentals', [
            'rentals' => $rentals,
            'state' => $state,
            'search' => $search,
            'counts' => [
                'open' => EBookRental::query()->live()->count(),
                'due' => EBookRental::query()->due()->count(),
                'overdue' => EBookRental::query()->overdueEnd()->count(),
                'expired' => EBookRental::query()->where('status', EBookRental::STATUS_EXPIRED)->count(),
            ],
            'cycle' => [
                'daily_rate' => (float) config('atutu.ebooks.rental.daily_rate', 37.5),
                'period_days' => (int) config('atutu.ebooks.rental.period_days', 14),
                'club_titles' => (int) config('atutu.ebooks.rental.club_titles', 4),
                'max_active' => (int) config('atutu.ebooks.rental.max_active', 12),
                'grace_days' => (int) config('atutu.ebooks.rental.grace_days', 3),
                'remind_hours' => (int) config('atutu.ebooks.rental.remind_hours', 48),
            ],
        ]);
    }

    /**
     * Closing a loan at the desk stops the clock without moving money. A member who cancels from
     * their own shelf is refunded the unused days by the rental service; an editor ending a loan
     * is bookkeeping, not a refund decision, so the wallet stays untouched and the audit row
     * records who closed it.
     */
    public function closeRental(Request $request, EBookRental $rental, AuditLogger $audit): RedirectResponse
    {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:200'],
        ]);

        if ($rental->status !== EBookRental::STATUS_ACTIVE) {
            return back()->with('error', 'This loan is already '.$rental->status.'.');
        }

        $rental->forceFill([
            'status' => EBookRental::STATUS_CANCELLED,
            'ends_at' => now(),
            'next_bill_at' => null,
            'auto_renew' => false,
            'cancelled_at' => now(),
            'cancel_reason' => trim((string) ($validated['reason'] ?? '')) ?: 'Closed by the desk',
        ])->save();

        $audit->log('admin.ebook_rental_closed', $request->user(), $rental, [
            'product_id' => (int) $rental->product_id,
            'member_id' => (int) $rental->user_id,
        ]);

        return back()->with('status', 'Loan #'.$rental->id.' closed. No refund was moved.');
    }

    public function settle(Request $request, EBookRentalService $rentals, AuditLogger $audit): RedirectResponse
    {
        $summary = $rentals->settleDue(200);

        $audit->log('admin.ebook_rentals_settled', $request->user(), null, $summary);

        return redirect()
            ->route('admin.ebooks.rentals')
            ->with('status', 'Cycle run: '.$summary['billed'].' billed, '.$summary['reminded'].' reminded, '.$summary['expired'].' closed.');
    }

    /* ------------------------------------------------------------ The Friday shelf * */

    public function promotions(Request $request): View
    {
        $kind = (string) $request->query('kind', 'all');
        if (! in_array($kind, ['all', ...EBookPromotion::KINDS], true)) {
            $kind = 'all';
        }

        return view('admin.ebooks.promotions', [
            'promotions' => EBookPromotion::query()
                ->with('product:id,name,author_name,price')
                ->when($kind !== 'all', fn (Builder $query) => $query->where('kind', $kind))
                ->orderBy('position')
                ->orderByDesc('id')
                ->paginate(60)
                ->withQueryString(),
            'kind' => $kind,
            'books' => Product::query()
                ->where('product_type', Product::TYPE_EBOOK)
                ->orderByDesc('id')
                ->limit(400)
                ->get(['id', 'name', 'price']),
            'settings' => [
                'enabled' => (bool) config('atutu.ebooks.free_day.enabled', true),
                'weekday' => (int) config('atutu.ebooks.free_day.weekday', 5),
                'currency' => (string) config('atutu.ebooks.currency', 'MMK'),
            ],
            'live' => EBookPromotion::query()->live()->count(),
        ]);
    }

    public function storePromotion(Request $request, AuditLogger $audit): RedirectResponse
    {
        $promotion = EBookPromotion::query()->create($this->validatedPromotion($request));

        $audit->log('admin.ebook_promotion_created', $request->user(), $promotion, [
            'kind' => $promotion->kind,
            'product_id' => (int) $promotion->product_id,
        ]);

        return redirect()->route('admin.ebooks.promotions')->with('status', 'Offer saved.');
    }

    public function updatePromotion(Request $request, EBookPromotion $promotion, AuditLogger $audit): RedirectResponse
    {
        $promotion->fill($this->validatedPromotion($request))->save();

        $audit->log('admin.ebook_promotion_updated', $request->user(), $promotion, ['kind' => $promotion->kind]);

        return redirect()->route('admin.ebooks.promotions')->with('status', 'Offer updated.');
    }

    public function togglePromotion(Request $request, EBookPromotion $promotion, AuditLogger $audit): RedirectResponse
    {
        $promotion->is_active = ! $promotion->is_active;
        $promotion->save();

        $audit->log('admin.ebook_promotion_visibility', $request->user(), $promotion, ['is_active' => $promotion->is_active]);

        return back()->with('status', 'Offer '.($promotion->is_active ? 'switched on' : 'switched off').'.');
    }

    public function destroyPromotion(Request $request, EBookPromotion $promotion, AuditLogger $audit): RedirectResponse
    {
        $id = $promotion->id;
        $promotion->delete();

        $audit->log('admin.ebook_promotion_deleted', $request->user(), null, ['promotion_id' => $id]);

        return redirect()->route('admin.ebooks.promotions')->with('status', 'Offer removed.');
    }

    /* ------------------------------------------------ Serials, magazines, cartoons * */

    public function series(Request $request): View
    {
        $kind = (string) $request->query('kind', 'all');
        if (! in_array($kind, ['all', ...EBookSeries::KINDS], true)) {
            $kind = 'all';
        }

        return view('admin.ebooks.series', [
            'runs' => EBookSeries::query()
                ->with(['product:id,name,author_name', 'publisher:id,name'])
                ->withCount('episodes')
                ->when($kind !== 'all', fn (Builder $query) => $query->where('kind', $kind))
                ->orderBy('position')
                ->orderByDesc('id')
                ->paginate(60)
                ->withQueryString(),
            'kind' => $kind,
            'books' => Product::query()
                ->where('product_type', Product::TYPE_EBOOK)
                ->orderByDesc('id')
                ->limit(400)
                ->get(['id', 'name']),
            'kinds' => EBookSeries::KINDS,
            'cadences' => EBookSeries::CADENCES,
        ]);
    }

    public function storeSeries(Request $request, AuditLogger $audit): RedirectResponse
    {
        $validated = $request->validate([
            'product_id' => ['required', 'integer', Rule::exists('products', 'id')],
            'kind' => ['required', Rule::in(EBookSeries::KINDS)],
            'cadence' => ['required', Rule::in(EBookSeries::CADENCES)],
            'name' => ['required', 'string', 'max:180'],
            'summary' => ['nullable', 'string', 'max:500'],
            'summary_my' => ['nullable', 'string', 'max:500'],
            'free_episodes' => ['nullable', 'integer', 'min:0', 'max:200'],
            'position' => ['nullable', 'integer', 'min:0', 'max:100000'],
        ]);

        $series = EBookSeries::query()->create([
            'product_id' => (int) $validated['product_id'],
            'slug' => $this->uniqueSlug(EBookSeries::class, $validated['name']),
            'kind' => $validated['kind'],
            'cadence' => $validated['cadence'],
            'summary' => $validated['summary'] ?? null,
            'summary_my' => $validated['summary_my'] ?? null,
            'free_episodes' => (int) ($validated['free_episodes'] ?? 1),
            'position' => (int) ($validated['position'] ?? 0),
            'is_active' => $request->boolean('is_active', true),
        ]);

        $audit->log('admin.ebook_series_created', $request->user(), $series, ['kind' => $series->kind]);

        return redirect()
            ->route('admin.ebooks.series.show', $series)
            ->with('status', 'Serial started. Add its first chapter now.');
    }

    public function toggleSeries(Request $request, EBookSeries $series, AuditLogger $audit): RedirectResponse
    {
        $series->is_active = ! $series->is_active;
        $series->save();

        $audit->log('admin.ebook_series_visibility', $request->user(), $series, ['is_active' => $series->is_active]);

        return back()->with('status', 'Serial is '.($series->is_active ? 'back on the shelf' : 'off the shelf').'.');
    }

    public function run(Request $request, EBookSeries $series): View
    {
        $status = (string) $request->query('status', 'all');
        if (! in_array($status, ['all', ...EBookEpisode::STATUSES], true)) {
            $status = 'all';
        }

        return view('admin.ebooks.run', [
            'series' => $series->load(['product:id,name,author_name', 'publisher:id,name']),
            'episodes' => $series->episodes()
                ->when($status !== 'all', fn (Builder $query) => $query->where('status', $status))
                ->orderByDesc('number')
                ->paginate(60)
                ->withQueryString(),
            'status' => $status,
            'nextNumber' => ((int) $series->episodes()->max('number')) + 1,
            'statuses' => EBookEpisode::STATUSES,
        ]);
    }

    public function storeEpisode(Request $request, EBookSeries $series, EBookStorage $storage, AuditLogger $audit): RedirectResponse
    {
        $data = $this->validatedEpisode($request, $series);
        $book = $series->product;

        $episode = $series->episodes()->create($data);

        if ($request->hasFile('file') && $book) {
            $stored = $storage->storeEpisodeFile($request->file('file'), $book, (int) $episode->id);
            $episode->forceFill([
                'file_path' => $stored['path'],
                'file_mime' => $stored['mime'],
                'file_size_kb' => $stored['size_kb'],
            ])->save();
        }

        $audit->log('admin.ebook_episode_created', $request->user(), $episode, [
            'series_id' => (int) $series->id,
            'number' => $episode->number,
        ]);

        return redirect()->route('admin.ebooks.series.show', $series)->with('status', 'Chapter '.$episode->number.' saved.');
    }

    public function updateEpisode(Request $request, EBookEpisode $episode, EBookStorage $storage, AuditLogger $audit): RedirectResponse
    {
        $series = $episode->series;
        $data = $this->validatedEpisode($request, $series, $episode);
        $episode->fill($data)->save();

        if ($request->hasFile('file') && $series?->product) {
            $previous = $episode->file_path;
            $stored = $storage->storeEpisodeFile($request->file('file'), $series->product, (int) $episode->id);
            $episode->forceFill([
                'file_path' => $stored['path'],
                'file_mime' => $stored['mime'],
                'file_size_kb' => $stored['size_kb'],
            ])->save();
            $storage->delete($previous);
        }

        $audit->log('admin.ebook_episode_updated', $request->user(), $episode, ['number' => $episode->number]);

        return redirect()->route('admin.ebooks.series.show', $series)->with('status', 'Chapter '.$episode->number.' updated.');
    }

    public function publishEpisode(Request $request, EBookEpisode $episode, AuditLogger $audit): RedirectResponse
    {
        $publish = $episode->status !== EBookEpisode::STATUS_PUBLISHED;

        // "Publish now" has to pull a still-future schedule forward, otherwise the row says live
        // while the reader's published scope keeps hiding it until the dawn time it was given.
        $moment = $episode->published_at !== null && $episode->published_at->isPast()
            ? $episode->published_at
            : now();

        $episode->forceFill([
            'status' => $publish ? EBookEpisode::STATUS_PUBLISHED : EBookEpisode::STATUS_DRAFT,
            'published_at' => $publish ? $moment : null,
        ])->save();

        $audit->log('admin.ebook_episode_published', $request->user(), $episode, ['published' => $publish]);

        return back()->with('status', 'Chapter '.$episode->number.($publish ? ' is live.' : ' is back in draft.'));
    }

    public function destroyEpisode(Request $request, EBookEpisode $episode, EBookStorage $storage, AuditLogger $audit): RedirectResponse
    {
        $series = $episode->series;
        $number = $episode->number;
        $id = $episode->id;

        $storage->delete($episode->file_path);
        $episode->delete();

        $audit->log('admin.ebook_episode_deleted', $request->user(), null, ['episode_id' => $id, 'number' => $number]);

        return redirect()->route('admin.ebooks.series.show', $series)->with('status', 'Chapter '.$number.' deleted.');
    }

    /* ---------------------------------------------------------------- Files on disk * */

    public function files(Request $request): View
    {
        $kind = (string) $request->query('kind', 'all');
        if (! in_array($kind, ['all', ...EBookFile::KINDS], true)) {
            $kind = 'all';
        }

        $product = (int) $request->query('product', 0);

        return view('admin.ebooks.files', [
            'rows' => EBookFile::query()
                ->with('product:id,name,author_name')
                ->when($kind !== 'all', fn (Builder $query) => $query->where('kind', $kind))
                ->when($product > 0, fn (Builder $query) => $query->where('product_id', $product))
                ->orderByDesc('id')
                ->paginate(60)
                ->withQueryString(),
            'kind' => $kind,
            'product' => $product,
            'books' => Product::query()
                ->where('product_type', Product::TYPE_EBOOK)
                ->orderByDesc('id')
                ->limit(400)
                ->get(['id', 'name']),
            'totals' => [
                'mb' => (int) round(((int) EBookFile::query()->sum('size_kb')) / 1024),
                'titles' => EBookFile::query()->distinct('product_id')->count('product_id'),
            ],
            // Whole-table counts: the page only holds 60 rows, and a stat that changed as you
            // turned pages would be read as the library shrinking.
            'counts' => EBookFile::query()->selectRaw('kind, COUNT(*) as aggregate')->groupBy('kind')->pluck('aggregate', 'kind'),
            'kinds' => EBookFile::KINDS,
        ]);
    }

    public function storeFile(Request $request, EBookStorage $storage, AuditLogger $audit): RedirectResponse
    {
        $kind = (string) $request->input('kind', EBookFile::KIND_PDF);

        $validated = $request->validate([
            'product_id' => ['required', 'integer', Rule::exists('products', 'id')],
            'kind' => ['required', Rule::in(EBookFile::KINDS)],
            'label' => ['nullable', 'string', 'max:160'],
            'language' => ['nullable', 'string', 'max:8'],
            'pages' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'duration_seconds' => ['nullable', 'integer', 'min:0', 'max:864000'],
            'position' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'file' => ['required', 'file', 'max:'.$this->uploadLimitKb($kind)],
        ]);

        $book = Product::query()->findOrFail((int) $validated['product_id']);
        $stored = $storage->store($request->file('file'), $book, $validated['kind']);

        $file = EBookFile::query()->create([
            'product_id' => $book->id,
            'kind' => $validated['kind'],
            'path' => $stored['path'],
            'file_name' => $stored['name'],
            'mime' => $stored['mime'],
            'size_kb' => $stored['size_kb'],
            'pages' => ((int) ($validated['pages'] ?? 0)) ?: null,
            'duration_seconds' => ((int) ($validated['duration_seconds'] ?? 0)) ?: null,
            'label' => $validated['label'] ?? null,
            'language' => $validated['language'] ?? null,
            'position' => (int) ($validated['position'] ?? 0),
            'is_primary' => $request->boolean('is_primary'),
        ]);

        if ($file->is_primary) {
            $this->promotePrimary($file);
        }

        $audit->log('admin.ebook_file_added', $request->user(), $file, [
            'kind' => $file->kind,
            'product_id' => (int) $book->id,
            'size_kb' => (int) $file->size_kb,
        ]);

        return back()->with('status', 'File attached to '.$book->name.'.');
    }

    public function makeFilePrimary(Request $request, EBookFile $file, AuditLogger $audit): RedirectResponse
    {
        $this->promotePrimary($file);

        $audit->log('admin.ebook_file_primary', $request->user(), $file, ['kind' => $file->kind]);

        return back()->with('status', 'Readers now open this file first.');
    }

    public function destroyFile(Request $request, EBookFile $file, EBookStorage $storage, AuditLogger $audit): RedirectResponse
    {
        $id = $file->id;
        $kind = $file->kind;

        $storage->delete($file->path);
        $file->delete();

        $audit->log('admin.ebook_file_deleted', $request->user(), null, ['file_id' => $id, 'kind' => $kind]);

        return back()->with('status', 'File removed and its bytes deleted.');
    }

    /* --------------------------------------------------- Wun Zinn to Home (paper) * */

    public function print(Request $request): View
    {
        return view('admin.ebooks.print', [
            'editions' => EBookPrintEdition::query()
                ->with(['product:id,name,author_name', 'physical:id,name,price,stock_quantity,is_active'])
                ->orderByDesc('id')
                ->paginate(60)
                ->withQueryString(),
            'books' => Product::query()
                ->where('product_type', Product::TYPE_EBOOK)
                ->orderByDesc('id')
                ->limit(400)
                ->get(['id', 'name']),
            'paper' => Product::query()
                ->where('product_type', Product::TYPE_PHYSICAL)
                ->orderByDesc('id')
                ->limit(400)
                ->get(['id', 'name', 'price']),
            'settings' => [
                'enabled' => (bool) config('atutu.ebooks.print.enabled', true),
                'free_delivery' => (bool) config('atutu.ebooks.print.free_delivery', true),
                'currency' => (string) config('atutu.ebooks.currency', 'MMK'),
            ],
        ]);
    }

    public function storePrint(Request $request, AuditLogger $audit): RedirectResponse
    {
        $data = $this->validatedPrint($request);
        $data['product_id'] = $request->integer('product_id');

        $edition = EBookPrintEdition::query()->create($data);

        $audit->log('admin.ebook_print_created', $request->user(), $edition, [
            'product_id' => (int) $edition->product_id,
            'physical_product_id' => (int) $edition->physical_product_id,
        ]);

        return back()->with('status', 'Paper copy linked.');
    }

    public function updatePrint(Request $request, EBookPrintEdition $edition, AuditLogger $audit): RedirectResponse
    {
        $edition->fill($this->validatedPrint($request, $edition))->save();

        $audit->log('admin.ebook_print_updated', $request->user(), $edition);

        return back()->with('status', 'Paper copy updated.');
    }

    public function togglePrint(Request $request, EBookPrintEdition $edition, AuditLogger $audit): RedirectResponse
    {
        $edition->is_available = ! $edition->is_available;
        $edition->save();

        $audit->log('admin.ebook_print_availability', $request->user(), $edition, ['is_available' => $edition->is_available]);

        return back()->with('status', 'Paper copy '.($edition->is_available ? 'can be ordered again' : 'cannot be ordered').'.');
    }

    public function destroyPrint(Request $request, EBookPrintEdition $edition, AuditLogger $audit): RedirectResponse
    {
        $id = $edition->id;
        $edition->delete();

        $audit->log('admin.ebook_print_deleted', $request->user(), null, ['print_edition_id' => $id]);

        return back()->with('status', 'Link removed. The paper product itself stays in Shop.');
    }

    /* ------------------------------------------------------------------- internals * */

    /**
     * @return array<string, mixed>
     */
    private function validatedPlan(Request $request): array
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'name_my' => ['nullable', 'string', 'max:160'],
            'description' => ['nullable', 'string', 'max:400'],
            'description_my' => ['nullable', 'string', 'max:400'],
            'kind' => ['required', Rule::in(EBookRentalPlan::KINDS)],
            'daily_rate' => ['required', 'numeric', 'min:0.01', 'max:100000'],
            'period_days' => ['required', 'integer', 'min:1', 'max:365'],
            'title_limit' => ['required', 'integer', 'min:0', 'max:200'],
            'price' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'currency' => ['nullable', 'string', 'size:3'],
            'position' => ['nullable', 'integer', 'min:0', 'max:10000'],
        ]);

        return [
            'name' => $validated['name'],
            'name_my' => $validated['name_my'] ?? null,
            'description' => $validated['description'] ?? null,
            'description_my' => $validated['description_my'] ?? null,
            'kind' => $validated['kind'],
            'daily_rate' => (float) $validated['daily_rate'],
            'period_days' => (int) $validated['period_days'],
            // A per-title loan is one book; only a club collection carries a title count.
            'title_limit' => $validated['kind'] === EBookRentalPlan::KIND_CLUB
                ? max(1, (int) $validated['title_limit'])
                : 1,
            'price' => (int) ($validated['price'] ?? 0),
            'currency' => strtoupper($validated['currency'] ?? (string) config('atutu.ebooks.currency', 'MMK')),
            'position' => (int) ($validated['position'] ?? 0),
            'is_active' => $request->boolean('is_active', true),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function validatedPromotion(Request $request): array
    {
        $validated = $request->validate([
            'kind' => ['required', Rule::in(EBookPromotion::KINDS)],
            'product_id' => ['required', 'integer', Rule::exists('products', 'id')],
            'weekday' => ['nullable', 'integer', 'min:0', 'max:6'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date', 'after_or_equal:starts_at'],
            'price' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'title' => ['nullable', 'string', 'max:160'],
            'title_my' => ['nullable', 'string', 'max:200'],
            'position' => ['nullable', 'integer', 'min:0', 'max:10000'],
        ]);

        $kind = $validated['kind'];
        $book = Product::query()->findOrFail((int) $validated['product_id']);

        if ($kind === EBookPromotion::KIND_PRICE && (int) ($validated['price'] ?? 0) >= (int) $book->price) {
            // A "discount" that is not below the listing price would quietly charge full price,
            // so the desk has to say so instead of saving a row that does nothing.
            throw ValidationException::withMessages([
                'price' => ['That price is not below the listed '.number_format((int) $book->price).' for '.$book->name.'.'],
            ]);
        }

        return [
            'kind' => $kind,
            'product_id' => (int) $validated['product_id'],
            // A price offer is dated, a free day is weekday-shaped; neither needs both.
            'weekday' => $kind === EBookPromotion::KIND_FREE_DAY
                ? ($validated['weekday'] ?? (int) config('atutu.ebooks.free_day.weekday', 5))
                : null,
            'starts_at' => $kind === EBookPromotion::KIND_PRICE ? ($validated['starts_at'] ?? null) : null,
            'ends_at' => $kind === EBookPromotion::KIND_PRICE ? ($validated['ends_at'] ?? null) : null,
            'price' => $kind === EBookPromotion::KIND_PRICE ? (int) $validated['price'] : null,
            'title' => $validated['title'] ?? ($kind === EBookPromotion::KIND_FREE_DAY ? 'Free day' : 'Offer price'),
            'title_my' => $validated['title_my'] ?? null,
            'position' => (int) ($validated['position'] ?? 0),
            'is_active' => $request->boolean('is_active', true),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function validatedEpisode(Request $request, ?EBookSeries $series, ?EBookEpisode $ignore = null): array
    {
        $validated = $request->validate([
            'number' => [
                'required', 'integer', 'min:1', 'max:100000',
                Rule::unique('ebook_episodes', 'number')->where('series_id', (int) $series?->id)
                    ->ignore($ignore?->id),
            ],
            'title' => ['required', 'string', 'max:220'],
            'title_my' => ['nullable', 'string', 'max:255'],
            'format' => ['required', Rule::in([EBookEpisode::FORMAT_TEXT, EBookEpisode::FORMAT_HTML])],
            'body' => ['nullable', 'string', 'max:200000'],
            'issue_label' => ['nullable', 'string', 'max:80'],
            'status' => ['required', Rule::in(EBookEpisode::STATUSES)],
            'published_at' => ['nullable', 'date'],
            'pages' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'file' => ['nullable', 'file', 'max:262144'],
        ]);

        $status = $validated['status'];
        $publishedAt = $validated['published_at'] ?? null;

        if ($status === EBookEpisode::STATUS_PUBLISHED) {
            $publishedAt = $publishedAt ?? now();
        } elseif ($status === EBookEpisode::STATUS_DRAFT) {
            $publishedAt = null;
        }

        $body = (string) ($validated['body'] ?? '');

        return [
            'number' => (int) $validated['number'],
            'title' => $validated['title'],
            'title_my' => $validated['title_my'] ?? null,
            'format' => $validated['format'],
            'body' => $body !== '' ? $body : null,
            'issue_label' => $validated['issue_label'] ?? null,
            'pages' => ((int) ($validated['pages'] ?? 0)) ?: null,
            'status' => $status,
            'published_at' => $publishedAt,
            'word_count' => $validated['format'] === EBookEpisode::FORMAT_TEXT ? str_word_count(strip_tags($body)) : 0,
            'is_free' => $request->boolean('is_free', (bool) ($series?->free_episodes >= 1)),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function validatedPrint(Request $request, ?EBookPrintEdition $ignore = null): array
    {
        $validated = $request->validate([
            'product_id' => [
                'required', 'integer', Rule::exists('products', 'id'),
                Rule::unique('ebook_print_editions', 'product_id')->ignore($ignore?->id),
            ],
            'physical_product_id' => ['required', 'integer', Rule::exists('products', 'id'), 'different:product_id'],
            'note' => ['nullable', 'string', 'max:300'],
            'note_my' => ['nullable', 'string', 'max:300'],
            'delivery_fee' => ['nullable', 'integer', 'min:0', 'max:100000000'],
        ]);

        return [
            'product_id' => (int) $validated['product_id'],
            'physical_product_id' => (int) $validated['physical_product_id'],
            'note' => $validated['note'] ?? null,
            'note_my' => $validated['note_my'] ?? null,
            'free_delivery' => $request->boolean('free_delivery', (bool) config('atutu.ebooks.print.free_delivery', true)),
            // Null means "whatever the physical product's own shipping says"; a number overrides it.
            'delivery_fee' => $request->boolean('free_delivery') ? null : ((int) ($validated['delivery_fee'] ?? 0) ?: null),
            'is_available' => $request->boolean('is_available', true),
        ];
    }

    private function uploadLimitKb(string $kind): int
    {
        return match ($kind) {
            EBookFile::KIND_AUDIO => 1048576,
            default => 262144,
        };
    }

    /**
     * One primary file per kind, because the reader opens the primary and offers the rest.
     */
    private function promotePrimary(EBookFile $file): void
    {
        EBookFile::query()
            ->where('product_id', $file->product_id)
            ->where('kind', $file->kind)
            ->where('id', '!=', $file->id)
            ->update(['is_primary' => false]);

        $file->forceFill(['is_primary' => true])->save();
    }

    /**
     * @param  class-string<Model>  $model
     */
    private function uniqueSlug(string $model, string $source): string
    {
        $base = Str::slug($source, '-', 'my') ?: Str::slug(Str::random(8));
        $slug = $base;
        $n = 2;

        while ($model::query()->where('slug', $slug)->exists()) {
            $slug = $base.'-'.$n++;
        }

        return Str::limit($slug, 70, '');
    }
}
