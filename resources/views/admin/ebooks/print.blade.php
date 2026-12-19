@extends('admin.layouts.app')

@section('title', 'Paper copies')
@section('heading', 'Wun Zinn to Home')
@section('subheading', 'Which e-books can also be ordered as a physical book, brought without delivery charges')

@section('content')
    @if (session('error'))
        <div class="flash is-error" role="alert">{{ session('error') }}</div>
    @endif

    <div class="stat-grid">
        <div class="stat is-green">
            <span class="stat-label">Orderable copies</span>
            <span class="stat-value">{{ number_format($editions->total()) }}</span>
            <span class="stat-hint">{{ $settings['enabled'] ? 'Print rail is on' : 'Print rail is off in config' }}</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Delivery</span>
            <span class="stat-value">{{ $settings['free_delivery'] ? 'Free' : 'Charged' }}</span>
            <span class="stat-hint">A new link copies this default</span>
        </div>
        <div class="stat">
            <span class="stat-label">E-books to choose from</span>
            <span class="stat-value">{{ number_format($books->count()) }}</span>
            <span class="stat-hint">Newest listed titles</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Link a paper copy</h2>
            <span class="badge is-gray">The physical product stays a normal Shop item</span>
        </div>
        <form method="POST" action="{{ route('admin.ebooks.print.store') }}">
            @csrf
            <div class="panel-body">
                <div class="form-grid">
                    <div class="field">
                        <label for="print-book">E-book</label>
                        <select class="select" id="print-book" name="product_id" required>
                            @foreach ($books as $book)
                                <option value="{{ $book->id }}" @selected((int) old('product_id') === (int) $book->id)>{{ \Illuminate\Support\Str::limit($book->name, 70) }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="field">
                        <label for="print-physical">Physical product it sells</label>
                        <select class="select" id="print-physical" name="physical_product_id" required>
                            @foreach ($paper as $item)
                                <option value="{{ $item->id }}" @selected((int) old('physical_product_id') === (int) $item->id)>
                                    {{ \Illuminate\Support\Str::limit($item->name, 60) }} — {{ number_format((int) $item->price) }}
                                </option>
                            @endforeach
                        </select>
                        <div class="field-help">Create it under Shop first — stock, weight and address all come from there.</div>
                    </div>
                    <div class="field">
                        <label for="print-note">Note on the order button</label>
                        <input class="input" id="print-note" name="note" maxlength="300" value="{{ old('note') }}"
                               placeholder="Hardcover, 2 cm spine, shipped in two days">
                    </div>
                    <div class="field">
                        <label for="print-note-my">Note (Myanmar)</label>
                        <input class="input" id="print-note-my" name="note_my" maxlength="300" value="{{ old('note_my') }}"
                               placeholder="အိမ်အရောက်ပို့ — ပို့ခမကုန်ပါ">
                    </div>
                    <div class="field">
                        <label for="print-fee">Delivery charge override</label>
                        <input class="input" id="print-fee" name="delivery_fee" type="number" min="0" max="100000000"
                               value="{{ old('delivery_fee') }}" placeholder="Leave blank to use Shop shipping">
                    </div>
                    <div class="field">
                        <label>Terms</label>
                        <label class="cell-sub" style="display:flex;align-items:center;gap:8px;">
                            <input type="hidden" name="free_delivery" value="0">
                            <input type="checkbox" name="free_delivery" value="1" @checked(old('free_delivery', $settings['free_delivery']))>
                            No delivery charge to the door
                        </label>
                        <label class="cell-sub" style="display:flex;align-items:center;gap:8px;">
                            <input type="hidden" name="is_available" value="0">
                            <input type="checkbox" name="is_available" value="1" @checked(old('is_available', true))>
                            Offer it on the book page
                        </label>
                    </div>
                </div>
            </div>
            <div class="panel-foot">
                <button class="btn btn-primary" type="submit">Link the copy</button>
                <a class="btn btn-muted" href="{{ route('admin.ebooks.index') }}">Back to the desk</a>
            </div>
        </form>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Linked copies</h2>
            <a class="btn btn-sm btn-muted" href="{{ route('admin.shop.products.index', ['type' => 'physical']) }}">Physical catalogue</a>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>E-book</th>
                        <th>Paper product</th>
                        <th class="num">Delivery</th>
                        <th>Note</th>
                        <th>State</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($editions as $edition)
                        <tr>
                            <td>
                                <div class="cell-main">
                                    <a href="{{ route('admin.shop.products.show', $edition->product_id) }}">{{ $edition->product?->name ?: 'Title #'.$edition->product_id }}</a>
                                </div>
                                <div class="cell-sub">{{ $edition->product?->author_name ?: '—' }}</div>
                            </td>
                            <td>
                                <div class="cell-main">
                                    <a href="{{ route('admin.shop.products.show', $edition->physical_product_id) }}">{{ $edition->physical?->name ?: 'Product #'.$edition->physical_product_id }}</a>
                                </div>
                                <div class="cell-sub">
                                    {{ $edition->physical ? number_format((int) $edition->physical->price).' kyats' : '—' }}
                                    @if ($edition->physical && ! $edition->physical->is_active)
                                        <span class="badge is-amber tiny">hidden in Shop</span>
                                    @endif
                                </div>
                            </td>
                            <td class="num">
                                @if ($edition->free_delivery)
                                    <span class="badge is-green tiny">Free</span>
                                @else
                                    {{ number_format($edition->deliveryCost()) }}
                                    <div class="cell-sub">{{ $edition->delivery_fee === null ? 'Shop shipping' : 'desk override' }}</div>
                                @endif
                            </td>
                            <td class="cell-sub">{{ $edition->note ?: ($edition->note_my ?: '—') }}</td>
                            <td>
                                @if ($edition->is_available)
                                    <span class="badge is-green">Orderable</span>
                                @else
                                    <span class="badge is-gray">Withdrawn</span>
                                @endif
                            </td>
                            <td>
                                <div class="profile-actions">
                                    <details class="cell-details">
                                        <summary>Edit</summary>
                                        <form method="POST" action="{{ route('admin.ebooks.print.update', $edition) }}" class="stack-form">
                                            @csrf
                                            @method('PUT')
                                            <div class="form-grid">
                                                <div class="field">
                                                    <label>E-book</label>
                                                    <select class="select" name="product_id" required>
                                                        @foreach ($books as $book)
                                                            <option value="{{ $book->id }}" @selected((int) $edition->product_id === (int) $book->id)>{{ \Illuminate\Support\Str::limit($book->name, 60) }}</option>
                                                        @endforeach
                                                    </select>
                                                </div>
                                                <div class="field">
                                                    <label>Paper product</label>
                                                    <select class="select" name="physical_product_id" required>
                                                        @foreach ($paper as $item)
                                                            <option value="{{ $item->id }}" @selected((int) $edition->physical_product_id === (int) $item->id)>{{ \Illuminate\Support\Str::limit($item->name, 50) }}</option>
                                                        @endforeach
                                                    </select>
                                                </div>
                                                <div class="field">
                                                    <label>Note</label>
                                                    <input class="input" name="note" maxlength="300" value="{{ $edition->note }}">
                                                </div>
                                                <div class="field">
                                                    <label>Note (Myanmar)</label>
                                                    <input class="input" name="note_my" maxlength="300" value="{{ $edition->note_my }}">
                                                </div>
                                                <div class="field">
                                                    <label>Delivery charge override</label>
                                                    <input class="input" name="delivery_fee" type="number" min="0" value="{{ $edition->delivery_fee ?? '' }}">
                                                </div>
                                                <div class="field">
                                                    <label>Terms</label>
                                                    <label class="cell-sub" style="display:flex;align-items:center;gap:8px;">
                                                        <input type="hidden" name="free_delivery" value="0">
                                                        <input type="checkbox" name="free_delivery" value="1" @checked($edition->free_delivery)>
                                                        No delivery charge
                                                    </label>
                                                    <label class="cell-sub" style="display:flex;align-items:center;gap:8px;">
                                                        <input type="hidden" name="is_available" value="0">
                                                        <input type="checkbox" name="is_available" value="1" @checked($edition->is_available)>
                                                        Offer on the book page
                                                    </label>
                                                </div>
                                            </div>
                                            <div class="panel-foot">
                                                <button class="btn btn-sm btn-primary" type="submit">Save link</button>
                                            </div>
                                        </form>
                                    </details>
                                    <form method="POST" action="{{ route('admin.ebooks.print.toggle', $edition) }}">
                                        @csrf
                                        <button class="btn btn-sm btn-muted" type="submit">{{ $edition->is_available ? 'Withdraw' : 'Offer' }}</button>
                                    </form>
                                    <form method="POST" action="{{ route('admin.ebooks.print.destroy', $edition) }}" onsubmit="return confirm('Remove this link? The paper product stays in Shop.')">
                                        @csrf
                                        @method('DELETE')
                                        <button class="btn btn-sm btn-danger" type="submit">Unlink</button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="empty">No e-book has a paper copy yet. Link one above so readers can order it home.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @include('admin.partials.pagination', ['paginator' => $editions])
    </section>
@endsection
