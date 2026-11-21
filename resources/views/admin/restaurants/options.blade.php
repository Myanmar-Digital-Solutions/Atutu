@extends('admin.layouts.app')

@section('title', $product->name.' options')
@section('heading', 'Restaurants')
@section('subheading', $vendor->name.' · '.$product->name.' options')

@section('content')
    <p>
        <a class="panel-link" href="{{ route('admin.restaurants.show', $vendor) }}">&larr; Back to {{ $vendor->name }}</a>
    </p>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Add an option group</h2>
            <span class="badge is-gray">Size, Spice level, Extras…</span>
        </div>
        <form method="POST" action="{{ route('admin.restaurants.products.groups.store', [$vendor, $product]) }}">
            @csrf
            <div class="panel-body">
                <div class="form-grid">
                    <div class="field">
                        <label for="group-name">Group name</label>
                        <input class="input" id="group-name" name="name" maxlength="120" required placeholder="Size">
                    </div>
                    <div class="field">
                        <label for="group-description">Helper text</label>
                        <input class="input" id="group-description" name="description" maxlength="255" placeholder="Choose one">
                    </div>
                    <div class="field">
                        <label for="group-min">Min select</label>
                        <input class="input" id="group-min" name="min_select" type="number" min="0" max="20" value="0">
                    </div>
                    <div class="field">
                        <label for="group-max">Max select</label>
                        <input class="input" id="group-max" name="max_select" type="number" min="1" max="20" value="1">
                    </div>
                    <div class="field">
                        <label>Required</label>
                        <label class="check"><input type="checkbox" name="is_required" value="1"> Customers must choose</label>
                    </div>
                </div>
            </div>
            <div class="panel-body" style="padding-top: 0;">
                <button class="btn btn-primary" type="submit">Add group</button>
            </div>
        </form>
    </section>

    @forelse ($product->optionGroups->sortBy([['position', 'asc'], ['id', 'asc']]) as $group)
        <section class="panel">
            <div class="panel-head">
                <div>
                    <h2 class="panel-title">{{ $group->name }}</h2>
                    <span class="cell-sub">
                        {{ $group->description ?: 'No helper text' }}
                        · pick {{ $group->minimumSelections() }}–{{ $group->maximumSelections() }}
                        · {{ $group->is_required ? 'required' : 'optional' }}
                    </span>
                </div>
                <form method="POST" action="{{ route('admin.restaurants.products.groups.destroy', [$vendor, $product, $group]) }}" onsubmit="return confirm('Remove {{ $group->name }} and all of its options?');">
                    @csrf
                    @method('DELETE')
                    <button class="btn btn-sm btn-danger" type="submit">Delete group</button>
                </form>
            </div>

            <div class="panel-body">
                <form method="POST" action="{{ route('admin.restaurants.products.groups.update', [$vendor, $product, $group]) }}">
                    @csrf
                    @method('PUT')
                    <div class="form-grid">
                        <div class="field">
                            <label>Name</label>
                            <input class="input" name="name" maxlength="120" required value="{{ $group->name }}">
                        </div>
                        <div class="field">
                            <label>Min select</label>
                            <input class="input" name="min_select" type="number" min="0" max="20" value="{{ $group->minimumSelections() }}">
                        </div>
                        <div class="field">
                            <label>Max select</label>
                            <input class="input" name="max_select" type="number" min="1" max="20" value="{{ $group->maximumSelections() }}">
                        </div>
                        <div class="field">
                            <label>Required</label>
                            <label class="check"><input type="checkbox" name="is_required" value="1" @checked($group->is_required)> Customers must choose</label>
                        </div>
                    </div>
                    <button class="btn btn-primary btn-sm" type="submit" style="margin-top: 10px;">Save group</button>
                </form>
            </div>

            <div class="table-wrap">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Option</th>
                            <th class="num">Price delta</th>
                            <th>Default</th>
                            <th>Status</th>
                            <th>Manage</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($group->options->sortBy([['position', 'asc'], ['id', 'asc']]) as $option)
                            <tr>
                                <td class="cell-main">{{ $option->name }}</td>
                                <td class="num">{{ $option->price_delta > 0 ? '+' : '' }}{{ number_format((int) $option->price_delta) }}</td>
                                <td>
                                    @if ($option->is_default)
                                        <span class="badge is-blue">Default</span>
                                    @else
                                        <span class="cell-sub">—</span>
                                    @endif
                                </td>
                                <td>
                                    <span class="badge {{ $option->is_active ? 'is-green' : 'is-gray' }}">
                                        {{ $option->is_active ? 'Active' : 'Hidden' }}
                                    </span>
                                </td>
                                <td>
                                    <details>
                                        <summary>Edit</summary>
                                        <form method="POST" action="{{ route('admin.restaurants.products.options.update', [$vendor, $product, $group, $option]) }}" style="margin-top: 8px;">
                                            @csrf
                                            @method('PUT')
                                            <div class="form-grid">
                                                <div class="field">
                                                    <label>Name</label>
                                                    <input class="input" name="name" maxlength="120" required value="{{ $option->name }}">
                                                </div>
                                                <div class="field">
                                                    <label>Price delta</label>
                                                    <input class="input" name="price_delta" type="number" min="-1000000" max="1000000" value="{{ (int) $option->price_delta }}">
                                                </div>
                                                <div class="field">
                                                    <label>Flags</label>
                                                    <label class="check"><input type="checkbox" name="is_default" value="1" @checked($option->is_default)> Default</label>
                                                    <label class="check"><input type="checkbox" name="is_active" value="1" @checked($option->is_active)> Active</label>
                                                </div>
                                            </div>
                                            <button class="btn btn-primary btn-sm" type="submit" style="margin-top: 10px;">Save</button>
                                        </form>
                                        <form method="POST" action="{{ route('admin.restaurants.products.options.destroy', [$vendor, $product, $group, $option]) }}" onsubmit="return confirm('Remove {{ $option->name }}?');" style="margin-top: 8px;">
                                            @csrf
                                            @method('DELETE')
                                            <button class="btn btn-sm btn-danger" type="submit">Delete option</button>
                                        </form>
                                    </details>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="5" class="empty">No options yet. Add the choices customers can pick.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            <form method="POST" action="{{ route('admin.restaurants.products.options.store', [$vendor, $product, $group]) }}">
                @csrf
                <div class="panel-body">
                    <div class="form-grid">
                        <div class="field">
                            <label>New option</label>
                            <input class="input" name="name" maxlength="120" required placeholder="Large">
                        </div>
                        <div class="field">
                            <label>Price delta</label>
                            <input class="input" name="price_delta" type="number" min="-1000000" max="1000000" value="0">
                        </div>
                        <div class="field">
                            <label>Flags</label>
                            <label class="check"><input type="checkbox" name="is_default" value="1"> Default</label>
                            <label class="check"><input type="checkbox" name="is_active" value="1" checked> Active</label>
                        </div>
                    </div>
                </div>
                <div class="panel-body" style="padding-top: 0;">
                    <button class="btn btn-sm" type="submit">Add option</button>
                </div>
            </form>
        </section>
    @empty
        <section class="panel">
            <div class="panel-body empty" style="padding: 32px 20px; text-align: center;">
                This dish has no option groups yet. Add one above to let customers pick a size, spice level or extras.
            </div>
        </section>
    @endforelse
@endsection
