@extends('admin.layouts.app')

@section('title', $discount->exists ? 'Edit discount' : 'New discount')
@section('heading', 'Shop')
@section('subheading', ($discount->exists ? 'Edit discount · '.$discount->name : 'New discount · Create an automatic checkout discount'))

@section('content')
    @include('admin.shop.partials.tabs')

    <section class="panel">
        <form method="POST" action="{{ $discount->exists ? route('admin.discounts.update', $discount) : route('admin.discounts.store') }}">
            @csrf
            @if ($discount->exists)
                @method('PUT')
            @endif

            @if ($errors->any())
                <div class="panel-body">
                    <div class="error-box">{{ $errors->first() }}</div>
                </div>
            @endif

            <div class="form-grid">
                <div class="field">
                    <label for="name">Name</label>
                    <input class="input" id="name" type="text" name="name" value="{{ old('name', $discount->name) }}" maxlength="120" required>
                </div>
                <div class="field">
                    <label for="priority">Priority</label>
                    <input class="input" id="priority" type="number" name="priority" value="{{ old('priority', $discount->priority ?? 0) }}" min="0" max="1000">
                    <div class="field-help">Higher priority discounts apply first.</div>
                </div>
                <div class="field">
                    <label for="type">Discount type</label>
                    <select class="select" id="type" name="type" style="width:100%;min-height:42px;">
                        <option value="percent" @selected(old('type', $discount->type) === 'percent')>Percentage</option>
                        <option value="fixed" @selected(old('type', $discount->type) === 'fixed')>Fixed amount</option>
                    </select>
                </div>
                <div class="field">
                    <label for="value">Value</label>
                    <input class="input" id="value" type="number" name="value" value="{{ old('value', $discount->value) }}" min="1" required>
                </div>
                <div class="field">
                    <label for="min_subtotal">Minimum spend</label>
                    <input class="input" id="min_subtotal" type="number" name="min_subtotal" value="{{ old('min_subtotal', $discount->min_subtotal) }}" min="0">
                </div>
                <div class="field">
                    <label for="max_discount">Maximum discount</label>
                    <input class="input" id="max_discount" type="number" name="max_discount" value="{{ old('max_discount', $discount->max_discount) }}" min="1" placeholder="No cap">
                </div>
                <div class="field">
                    <label for="applies_to">Applies to</label>
                    <select class="select" id="applies_to" name="applies_to" style="width:100%;min-height:42px;">
                        @foreach (\App\Modules\Shop\Models\Discount::SCOPES as $scope)
                            <option value="{{ $scope }}" @selected(old('applies_to', $discount->applies_to) === $scope)>{{ ucfirst($scope) }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="field">
                    <label for="shop_category_id">Category (if scope = category)</label>
                    <select class="select" id="shop_category_id" name="shop_category_id" style="width:100%;min-height:42px;">
                        <option value="">None</option>
                        @foreach ($categories as $category)
                            <option value="{{ $category->id }}" @selected((int) old('shop_category_id', $discount->shop_category_id) === $category->id)>{{ $category->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="field">
                    <label for="product_id">Product (if scope = product)</label>
                    <select class="select" id="product_id" name="product_id" style="width:100%;min-height:42px;">
                        <option value="">None</option>
                        @foreach ($products as $product)
                            <option value="{{ $product->id }}" @selected((int) old('product_id', $discount->product_id) === $product->id)>{{ $product->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="field">
                    <label for="vendor_id">Seller (if scope = vendor)</label>
                    <select class="select" id="vendor_id" name="vendor_id" style="width:100%;min-height:42px;">
                        <option value="">None</option>
                        @foreach ($vendors as $vendor)
                            <option value="{{ $vendor->id }}" @selected((int) old('vendor_id', $discount->vendor_id) === $vendor->id)>{{ $vendor->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="field">
                    <label for="starts_at">Starts at</label>
                    <input class="input" id="starts_at" type="datetime-local" name="starts_at" value="{{ old('starts_at', $discount->starts_at?->format('Y-m-d\TH:i')) }}">
                </div>
                <div class="field">
                    <label for="ends_at">Ends at</label>
                    <input class="input" id="ends_at" type="datetime-local" name="ends_at" value="{{ old('ends_at', $discount->ends_at?->format('Y-m-d\TH:i')) }}">
                </div>
                <div class="field full">
                    <label for="description">Description</label>
                    <textarea class="input" id="description" name="description" rows="3" maxlength="500">{{ old('description', $discount->description) }}</textarea>
                </div>
            </div>

            <div class="form-actions" style="align-items:center;">
                <input type="hidden" name="is_active" value="0">
                <label class="check" style="margin:0;">
                    <input type="checkbox" name="is_active" value="1" @checked((bool) old('is_active', $discount->is_active ?? true))>
                    Apply automatically
                </label>
                <button class="btn btn-primary" type="submit">{{ $discount->exists ? 'Save changes' : 'Create discount' }}</button>
                <a class="btn btn-muted" href="{{ route('admin.discounts.index') }}">Cancel</a>
            </div>
        </form>
    </section>
@endsection
