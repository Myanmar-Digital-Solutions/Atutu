<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\InteractsWithAdminPanel;
use App\Modules\MarketPrices\Models\MarketPriceAlert;
use App\Modules\MarketPrices\Models\MarketPriceCategory;
use App\Modules\MarketPrices\Models\MarketPriceItem;
use App\Modules\MarketPrices\Models\MarketPriceQuote;
use App\Modules\MarketPrices\Services\MarketPriceService;
use App\Modules\MarketPrices\Support\ItemBarcode;
use App\Modules\MarketPrices\Support\MarketPriceImageStorage;
use App\Modules\Security\Services\AuditLogger;
use App\Modules\Shared\Http\Controllers\Controller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminMarketPricesController extends Controller
{
    use InteractsWithAdminPanel;

    public function __construct(private readonly MarketPriceService $prices) {}

    public function index(Request $request): View
    {
        $today = Carbon::today();

        $stats = [
            'items' => MarketPriceItem::query()->where('is_active', true)->count(),
            'categories' => MarketPriceCategory::query()->count(),
            'quotes' => MarketPriceQuote::query()->approved()->count(),
            'pending' => MarketPriceQuote::query()->pending()->count(),
            'recent' => MarketPriceQuote::query()
                ->approved()
                ->where('recorded_on', '>=', $today->copy()->subDays(6)->toDateString())
                ->count(),
            'reports_today' => MarketPriceQuote::query()
                ->where('source', MarketPriceQuote::SOURCE_USER)
                ->whereDate('created_at', $today)
                ->count(),
            'alerts' => MarketPriceAlert::query()->active()->count(),
        ];

        $categories = MarketPriceCategory::query()
            ->withCount(['items' => fn ($query) => $query->where('is_active', true)])
            ->orderBy('position')
            ->get();

        $pending = MarketPriceQuote::query()
            ->pending()
            ->with(['item.category', 'submitter'])
            ->latest('id')
            ->limit(8)
            ->get();

        $recent = MarketPriceQuote::query()
            ->approved()
            ->with('item')
            ->orderByDesc('recorded_on')
            ->orderByDesc('id')
            ->limit(8)
            ->get();

        $series = $this->dailySeries($request, 'market_price_quotes', 'created_at', 'COUNT(*)', 14, function ($query): void {
            $query->where('status', MarketPriceQuote::STATUS_APPROVED);
        });

        $meta = $this->prices->meta(null, null);

        return view('admin.market-prices.index', compact(
            'stats',
            'categories',
            'pending',
            'recent',
            'series',
            'meta',
        ));
    }

    public function items(Request $request): View
    {
        $filters = [
            'q' => trim((string) $request->query('q')),
            'category' => trim((string) $request->query('category')),
            'state' => (string) $request->query('state', ''),
            'featured' => (string) $request->query('featured', ''),
            'sort' => in_array($request->query('sort'), ['name', 'newest', 'position'], true)
                ? (string) $request->query('sort')
                : 'position',
        ];

        $items = MarketPriceItem::query()
            ->with('category')
            ->when($filters['q'] !== '', fn (Builder $query) => $query->search($filters['q']))
            ->when($filters['category'] !== '', fn (Builder $query) => $query->whereHas(
                'category',
                fn (Builder $query) => $query->where('slug', $filters['category']),
            ))
            ->when($filters['state'] === 'active', fn (Builder $query) => $query->where('is_active', true))
            ->when($filters['state'] === 'inactive', fn (Builder $query) => $query->where('is_active', false))
            ->when($filters['featured'] === 'featured', fn (Builder $query) => $query->where('is_featured', true))
            ->when($filters['sort'] === 'name', fn (Builder $query) => $query->orderBy('name'))
            ->when($filters['sort'] === 'newest', fn (Builder $query) => $query->latest('id'))
            ->when($filters['sort'] === 'position', fn (Builder $query) => $query->orderBy('position')->orderBy('name'))
            ->paginate(100)
            ->withQueryString();

        $editing = $request->filled('edit')
            ? MarketPriceItem::query()->find($request->integer('edit'))
            : null;

        $latest = $this->prices->latestMap(
            $items->pluck('id')->all(),
            $this->prices->resolveRegion(null),
        );

        $stats = [
            'total' => MarketPriceItem::query()->count(),
            'active' => MarketPriceItem::query()->where('is_active', true)->count(),
            'featured' => MarketPriceItem::query()->where('is_featured', true)->count(),
            'categories' => MarketPriceCategory::query()->count(),
        ];

        return view('admin.market-prices.items', [
            'items' => $items,
            'categories' => MarketPriceCategory::query()->orderBy('position')->get(),
            'editing' => $editing,
            'filters' => $filters,
            'latest' => $latest,
            'stats' => $stats,
            'currency' => $this->prices->currency(),
            'regions' => $this->prices->regions(),
        ]);
    }

    public function storeItem(Request $request, AuditLogger $audit, MarketPriceImageStorage $images): RedirectResponse
    {
        $data = $this->validateItem($request);
        $this->assertImage($request, $images);
        $data['slug'] = $this->uniqueItemSlug($data['slug'] ?? null, $data['name'], null);

        $item = MarketPriceItem::query()->create($data);

        $this->storeImage($request, $item, $images);

        $audit->log('admin.market_price_item_created', $request->user(), $item, [
            'slug' => $item->slug,
        ]);

        return back()->with('status', 'Item “'.$item->name.'” added.');
    }

    public function updateItem(Request $request, MarketPriceItem $item, AuditLogger $audit, MarketPriceImageStorage $images): RedirectResponse
    {
        $data = $this->validateItem($request, $item);
        $this->assertImage($request, $images);
        $data['slug'] = $this->uniqueItemSlug($data['slug'] ?? null, $data['name'], $item->id);

        $item->update($data);

        if ($request->boolean('remove_image')) {
            $previous = $item->image_url;

            $item->forceFill(['image_url' => null])->save();

            $images->delete($previous);
        } else {
            $this->storeImage($request, $item, $images);
        }

        $audit->log('admin.market_price_item_updated', $request->user(), $item, [
            'slug' => $item->slug,
        ]);

        return redirect()
            ->route('admin.prices.items')
            ->with('status', 'Item “'.$item->name.'” updated.');
    }

    public function destroyItem(Request $request, MarketPriceItem $item, AuditLogger $audit, MarketPriceImageStorage $images): RedirectResponse
    {
        $audit->log('admin.market_price_item_deleted', $request->user(), $item, [
            'slug' => $item->slug,
            'quotes' => $item->quotes()->count(),
        ]);

        $images->delete($item->image_url);

        $item->delete();

        return back()->with('status', 'Item deleted.');
    }

    public function toggleItem(Request $request, MarketPriceItem $item, AuditLogger $audit): RedirectResponse
    {
        $item->update(['is_active' => ! $item->is_active]);

        $audit->log('admin.market_price_item_toggled', $request->user(), $item, [
            'is_active' => $item->is_active,
        ]);

        return back()->with('status', $item->is_active ? 'Item published.' : 'Item hidden.');
    }

    public function exportItems(Request $request): StreamedResponse
    {
        $query = MarketPriceItem::query()->with('category')->orderBy('category_id')->orderBy('position');

        if ($request->filled('category')) {
            $query->whereHas('category', fn (Builder $builder) => $builder->where('slug', $request->query('category')));
        }

        if ($request->filled('state')) {
            $query->where('is_active', $request->query('state') === 'active');
        }

        $rows = $query->cursor()->map(fn (MarketPriceItem $item) => [
            $item->category?->slug,
            $item->slug,
            $item->name,
            $item->name_myanmar,
            $item->unit,
            $item->unit_myanmar,
            $item->price_currency,
            $item->has_sell_price ? 'yes' : 'no',
            $item->keywords,
            $item->is_featured ? 'yes' : 'no',
            $item->is_active ? 'yes' : 'no',
            $item->position,
        ]);

        return $this->csvDownload('atutu-market-price-items-'.now()->format('Ymd-His').'.csv', [
            'Category',
            'Slug',
            'Name',
            'Name Myanmar',
            'Unit',
            'Unit Myanmar',
            'Price Currency',
            'Has Sell Price',
            'Keywords',
            'Featured',
            'Active',
            'Position',
        ], $rows);
    }

    public function importItems(Request $request, AuditLogger $audit): RedirectResponse
    {
        $request->validate([
            'file' => ['required', 'file', 'mimes:csv,txt', 'max:2048'],
        ]);

        $handle = fopen($request->file('file')->getRealPath(), 'r');

        if ($handle === false) {
            return back()->withErrors(['file' => 'The CSV file could not be read.']);
        }

        $header = fgetcsv($handle);
        $header = is_array($header)
            ? array_map(fn ($value) => Str::of((string) $value)->replace("\u{FEFF}", '')->trim()->lower()->snake()->toString(), $header)
            : [];

        $aliases = [
            'name_myanmar' => 'name_myanmar',
            'myanmar' => 'name_myanmar',
            'unit_myanmar' => 'unit_myanmar',
            'unit_myanmar_name' => 'unit_myanmar',
            'category' => 'category',
        ];

        $index = [];

        foreach ($header as $position => $column) {
            $column = $aliases[$column] ?? $column;

            if (! isset($index[$column])) {
                $index[$column] = $position;
            }
        }

        if (! isset($index['name'], $index['category'])) {
            fclose($handle);

            return back()->withErrors(['file' => 'The CSV needs at least Name and Category columns.']);
        }

        $categories = MarketPriceCategory::query()->pluck('id', 'slug');
        $created = 0;
        $updated = 0;
        $errors = [];
        $line = 1;

        while (($row = fgetcsv($handle)) !== false) {
            $line++;

            if ($line > 5001) {
                $errors[] = 'Stopped at 5,000 rows.';
                break;
            }

            $value = fn (string $key) => isset($index[$key]) ? trim((string) ($row[$index[$key]] ?? '')) : '';
            $name = $value('name');
            $category = $value('category');

            if ($name === '' || ! isset($categories[$category])) {
                $errors[] = 'Line '.$line.': name and a known category are required.';

                continue;
            }

            $slug = $value('slug') !== '' ? Str::slug($value('slug')) : Str::slug($name);

            if ($slug === '') {
                $slug = 'item-'.Str::lower(Str::random(6));
            }

            $payload = [
                'category_id' => $categories[$category],
                'name' => $name,
                'name_myanmar' => $value('name_myanmar') ?: $name,
                'unit' => $value('unit') ?: 'piece',
                'unit_myanmar' => $value('unit_myanmar'),
                'keywords' => $value('keywords') ?: null,
                'is_featured' => in_array(strtolower($value('featured')), ['1', 'yes', 'true'], true),
                'is_active' => ! in_array(strtolower($value('active')), ['0', 'no', 'false'], true),
                'position' => max(0, (int) $value('position')),
            ];

            // A sheet exported before the two-sided columns existed should not reset rows
            // that already carry them, so each column is only written when the header has it.
            if (isset($index['price_currency'])) {
                $currency = strtoupper($value('price_currency'));
                $payload['price_currency'] = preg_match('/^[A-Z]{3}$/', $currency) === 1 ? $currency : null;
            }

            if (isset($index['has_sell_price'])) {
                $payload['has_sell_price'] = in_array(strtolower($value('has_sell_price')), ['1', 'yes', 'true'], true);
            }

            $item = MarketPriceItem::query()->updateOrCreate(['slug' => $slug], $payload);

            $item->wasRecentlyCreated ? $created++ : $updated++;
        }

        fclose($handle);

        $audit->log('admin.market_price_items_imported', $request->user(), null, [
            'created' => $created,
            'updated' => $updated,
            'errors' => count($errors),
        ]);

        $status = sprintf('Imported %d new and updated %d items.', $created, $updated);
        $redirect = back()->with('status', $status);

        return $errors === []
            ? $redirect
            : $redirect->withErrors(array_slice($errors, 0, 10));
    }

    public function quotes(Request $request): View
    {
        $filters = $this->quoteFilters($request);
        $quotes = $this->quoteQuery($request)
            ->with(['item.category', 'submitter', 'reviewer'])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(100)
            ->withQueryString();

        $stats = [
            'pending' => MarketPriceQuote::query()->pending()->count(),
            'approved' => MarketPriceQuote::query()->approved()->count(),
            'rejected' => MarketPriceQuote::query()->where('status', MarketPriceQuote::STATUS_REJECTED)->count(),
            'community' => MarketPriceQuote::query()->where('source', MarketPriceQuote::SOURCE_USER)->count(),
        ];

        return view('admin.market-prices.quotes', [
            'quotes' => $quotes,
            'filters' => $filters,
            'stats' => $stats,
            'items' => MarketPriceItem::query()->with('category')->orderBy('name')->get(),
            'regions' => $this->prices->regions(),
            'currency' => $this->prices->currency(),
        ]);
    }

    public function storeQuote(Request $request, AuditLogger $audit): RedirectResponse
    {
        $policy = $this->prices->policy();

        $data = $this->withSellSide($request->validate([
            'item_id' => ['required', 'integer', 'exists:market_price_items,id'],
            'region' => ['required', 'string', Rule::in(array_map(fn (array $row) => $row['key'], $this->prices->regions()))],
            'price' => ['required', 'integer', 'min:'.$policy['report_min'], 'max:'.$policy['report_max']],
            'shop_name' => ['nullable', 'string', 'max:120'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90', 'required_with:longitude'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180', 'required_with:latitude'],
            'recorded_on' => ['required', 'date', 'before_or_equal:today'],
            'note' => ['nullable', 'string', 'max:255'],
        ]), $policy, $request);

        $quote = $this->prices->recordQuote([
            ...$data,
            'source' => MarketPriceQuote::SOURCE_ADMIN,
        ], $request->user());

        $audit->log('admin.market_price_quote_created', $request->user(), $quote, [
            'item_id' => $quote->item_id,
            'region' => $quote->region,
            'price' => $quote->price,
            'sell_price' => $quote->sell_price,
            'recorded_at' => $quote->recorded_at?->toIso8601String(),
        ]);

        return back()->with('status', 'Price published for '.$quote->item?->name.'.');
    }

    /**
     * The sell side and the reading clock, carried only when the desk fills them in.
     *
     * `recorded_at` is read on the market's own clock, so a quote stamped with a morning
     * date and an afternoon clock would rank against the wrong reading; the two are
     * checked against each other instead of one silently winning.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $policy
     * @return array<string, mixed>
     */
    private function withSellSide(array $data, array $policy, Request $request): array
    {
        if (($sell = $request->input('sell_price')) !== null && $sell !== '') {
            $data['sell_price'] = $request->validate([
                'sell_price' => ['integer', 'min:'.$policy['report_min'], 'max:'.$policy['report_max']],
            ])['sell_price'];
        }

        $clock = trim((string) $request->input('recorded_at', ''));

        if ($clock !== '') {
            $data['recorded_at'] = $request->validate(['recorded_at' => ['date']])['recorded_at'];

            if (Carbon::parse($data['recorded_at'], $this->prices->timezone())->toDateString()
                !== Carbon::parse($data['recorded_on'])->toDateString()) {
                throw ValidationException::withMessages([
                    'recorded_at' => 'The clock and the market day are not the same day.',
                ]);
            }
        }

        return $data;
    }

    public function approveQuote(Request $request, MarketPriceQuote $quote, AuditLogger $audit): RedirectResponse
    {
        $this->prices->approve($quote, $request->user());

        $audit->log('admin.market_price_quote_approved', $request->user(), $quote, [
            'item_id' => $quote->item_id,
            'region' => $quote->region,
            'price' => $quote->price,
        ]);

        return back()->with('status', 'Price report approved.');
    }

    public function rejectQuote(Request $request, MarketPriceQuote $quote, AuditLogger $audit): RedirectResponse
    {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $this->prices->reject($quote, $request->user(), $validated['reason'] ?? null);

        $audit->log('admin.market_price_quote_rejected', $request->user(), $quote, [
            'reason' => $validated['reason'] ?? null,
        ]);

        return back()->with('status', 'Price report rejected.');
    }

    public function destroyQuote(Request $request, MarketPriceQuote $quote, AuditLogger $audit): RedirectResponse
    {
        $audit->log('admin.market_price_quote_deleted', $request->user(), $quote, [
            'item_id' => $quote->item_id,
            'region' => $quote->region,
            'price' => $quote->price,
        ]);

        $quote->delete();

        return back()->with('status', 'Price entry deleted.');
    }

    public function exportQuotes(Request $request): StreamedResponse
    {
        $rows = $this->quoteQuery($request)
            ->with(['item.category', 'submitter'])
            ->orderByDesc('recorded_on')
            ->orderByDesc('id')
            ->cursor()
            ->map(fn (MarketPriceQuote $quote) => [
                $quote->recorded_on?->toDateString(),
                $quote->item?->category?->slug,
                $quote->item?->name,
                $quote->item?->unit,
                $quote->region,
                $quote->price,
                $quote->sell_price,
                $quote->shop_name,
                $quote->source,
                $quote->status,
                $quote->submitter?->name,
                $quote->reviewed_at?->toDateTimeString(),
                $quote->rejection_reason,
                $quote->note,
                $quote->recorded_at === null ? '' : $this->prices->myanmarTime($quote->readingAt()),
            ]);

        return $this->csvDownload('atutu-market-price-quotes-'.now()->format('Ymd-His').'.csv', [
            'Recorded on',
            'Category',
            'Item',
            'Unit',
            'Region',
            'Price',
            'Sell price',
            'Shop',
            'Source',
            'Status',
            'Submitted by',
            'Reviewed at',
            'Rejection reason',
            'Note',
            'Reading clock',
        ], $rows);
    }

    public function alerts(Request $request): View
    {
        $search = trim((string) $request->query('q'));
        $region = (string) $request->query('region', '');

        $alerts = MarketPriceAlert::query()
            ->with(['user', 'item.category'])
            ->when($search !== '', fn (Builder $query) => $query->whereHas(
                'item',
                fn (Builder $builder) => $builder->search($search),
            ))
            ->when($region !== '', fn (Builder $query) => $query->where('region', $region))
            ->orderByDesc('updated_at')
            ->paginate(100)
            ->withQueryString();

        $stats = [
            'total' => MarketPriceAlert::query()->count(),
            'active' => MarketPriceAlert::query()->active()->count(),
            'subscribers' => MarketPriceAlert::query()->distinct()->count('user_id'),
            'items' => MarketPriceAlert::query()->distinct()->count('item_id'),
            'notified' => MarketPriceAlert::query()->whereNotNull('last_notified_at')->count(),
        ];

        return view('admin.market-prices.alerts', [
            'alerts' => $alerts,
            'stats' => $stats,
            'search' => $search,
            'region' => $region,
            'regions' => $this->prices->regions(),
        ]);
    }

    public function destroyAlert(Request $request, MarketPriceAlert $alert, AuditLogger $audit): RedirectResponse
    {
        $audit->log('admin.market_price_alert_deleted', $request->user(), $alert, [
            'user_id' => $alert->user_id,
            'item_id' => $alert->item_id,
        ]);

        $alert->delete();

        return back()->with('status', 'Price alert removed.');
    }

    private function assertImage(Request $request, MarketPriceImageStorage $images): void
    {
        if (! $request->hasFile('image')) {
            return;
        }

        $request->validate([
            'image' => ['image', 'mimes:jpg,jpeg,png,webp', 'max:'.$images->maxKb()],
        ]);
    }

    private function storeImage(Request $request, MarketPriceItem $item, MarketPriceImageStorage $images): void
    {
        if (! $request->hasFile('image')) {
            return;
        }

        $previous = $item->image_url;

        $item->forceFill(['image_url' => $images->store($request->file('image'), $item)])->save();

        $images->delete($previous);
    }

    /**
     * @return array<string, mixed>
     */
    private function validateItem(Request $request, ?MarketPriceItem $item = null): array
    {
        $validated = $request->validate([
            'category_id' => ['required', 'integer', 'exists:market_price_categories,id'],
            'name' => ['required', 'string', 'max:120'],
            'name_myanmar' => ['required', 'string', 'max:160'],
            'slug' => [
                'nullable',
                'string',
                'max:80',
                'regex:/^[a-z0-9-]+$/',
                Rule::unique('market_price_items', 'slug')->ignore($item?->id),
            ],
            'unit' => ['required', 'string', 'max:40'],
            'unit_myanmar' => ['nullable', 'string', 'max:60'],
            'price_currency' => ['nullable', 'string', 'regex:/^[A-Za-z]{3}$/'],
            'has_sell_price' => ['nullable', 'boolean'],
            'keywords' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:255'],
            'is_featured' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],
            'position' => ['nullable', 'integer', 'min:0', 'max:9999'],
        ]);

        return [
            'category_id' => (int) $validated['category_id'],
            'name' => $validated['name'],
            'name_myanmar' => $validated['name_myanmar'],
            'slug' => $validated['slug'] ?? null,
            'unit' => $validated['unit'],
            'unit_myanmar' => $validated['unit_myanmar'] ?? '',
            'price_currency' => isset($validated['price_currency'])
                ? Str::upper(trim((string) $validated['price_currency']))
                : null,
            'has_sell_price' => $request->boolean('has_sell_price'),
            'keywords' => $validated['keywords'] ?? null,
            'description' => $validated['description'] ?? null,
            'is_featured' => $request->boolean('is_featured'),
            'is_active' => $request->boolean('is_active', true),
            'position' => (int) ($validated['position'] ?? 0),
            'barcode' => $this->barcodeInput($request, $item),
        ];
    }

    /**
     * The printed code as the catalogue stores it, or a message an admin can act on.
     *
     * The value is checked and stored in its normalised GTIN form, which is what lets
     * a 12-digit UPC-A and the 13-digit EAN-13 printed on the same pack be seen as one
     * code by the clash test below and by the scanner.
     *
     * An empty box clears the column — a bag of loose produce should not keep an old
     * code — but a payload that never mentions the field leaves it alone, because the
     * panel always posts the box and only a partial write can arrive without it.
     */
    private function barcodeInput(Request $request, ?MarketPriceItem $item): ?string
    {
        if (! $request->has('barcode')) {
            return $item?->barcode;
        }

        $value = trim((string) $request->input('barcode'));

        if ($value === '') {
            return null;
        }

        $canonical = ItemBarcode::normalize($value);

        if ($canonical === null) {
            throw ValidationException::withMessages([
                'barcode' => 'That is not a shop barcode. Use the 8, 12, 13 or 14 digits printed under it — the last one is a check digit, so a mistyped code is refused rather than quietly stored.',
            ]);
        }

        $taken = MarketPriceItem::query()
            ->where('barcode', $canonical)
            ->when($item !== null, fn (Builder $query) => $query->whereKeyNot($item->id))
            ->first();

        if ($taken !== null) {
            throw ValidationException::withMessages([
                'barcode' => 'Another item already has that code: “'.$taken->name.'” ('.$taken->slug.'). Two items on one code would give a scanned pack two prices.',
            ]);
        }

        return $canonical;
    }

    private function uniqueItemSlug(?string $slug, string $name, ?int $ignoreId): string
    {
        $base = trim((string) $slug) !== '' ? Str::slug((string) $slug) : Str::slug($name);

        if ($base === '') {
            $base = 'item-'.Str::lower(Str::random(6));
        }

        $candidate = $base;
        $suffix = 2;

        while (MarketPriceItem::query()
            ->where('slug', $candidate)
            ->when($ignoreId !== null, fn (Builder $query) => $query->whereKeyNot($ignoreId))
            ->exists()) {
            $candidate = $base.'-'.$suffix;
            $suffix++;
        }

        return $candidate;
    }

    /**
     * @return array<string, string>
     */
    private function quoteFilters(Request $request): array
    {
        return [
            'status' => (string) $request->query('status', 'all'),
            'source' => (string) $request->query('source', ''),
            'region' => (string) $request->query('region', ''),
            'item' => (string) $request->query('item', ''),
            'q' => trim((string) $request->query('q')),
            'from' => (string) $request->query('from', ''),
            'to' => (string) $request->query('to', ''),
        ];
    }

    private function quoteQuery(Request $request): Builder
    {
        $filters = $this->quoteFilters($request);
        $query = MarketPriceQuote::query()
            ->when(in_array($filters['status'], [MarketPriceQuote::STATUS_PENDING, MarketPriceQuote::STATUS_APPROVED, MarketPriceQuote::STATUS_REJECTED], true), fn (Builder $builder) => $builder->where('status', $filters['status']))
            ->when($filters['source'] !== '', fn (Builder $builder) => $builder->where('source', $filters['source']))
            ->when($filters['region'] !== '', fn (Builder $builder) => $builder->where('region', $filters['region']))
            ->when($filters['item'] !== '', fn (Builder $builder) => $builder->where('item_id', (int) $filters['item']))
            ->when($filters['q'] !== '', fn (Builder $builder) => $builder->where('shop_name', 'like', '%'.$filters['q'].'%'));

        return $this->applyDateRange($query, $request, 'recorded_on');
    }
}
