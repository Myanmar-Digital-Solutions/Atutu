@extends('admin.layouts.app')

@section('title', $coupon->exists ? 'Edit coupon' : 'New coupon')
@section('heading', 'Shop')
@section('subheading', ($coupon->exists ? 'Edit coupon · '.$coupon->code : 'New coupon · Create a promo code for checkout'))

@section('content')
    @include('admin.shop.partials.tabs')

    <section class="panel">
        <form method="POST" action="{{ $coupon->exists ? route('admin.coupons.update', $coupon) : route('admin.coupons.store') }}">
            @csrf
            @if ($coupon->exists)
                @method('PUT')
            @endif

            @if ($errors->any())
                <div class="panel-body">
                    <div class="error-box">{{ $errors->first() }}</div>
                </div>
            @endif

            <div class="form-grid">
                <div class="field">
                    <label for="code">Code</label>
                    <input class="input mono" id="code" type="text" name="code" value="{{ old('code', $coupon->code) }}" maxlength="40" placeholder="WELCOME10" required>
                    <div class="field-help">Stored in upper case. Customers enter it at checkout.</div>
                </div>
                <div class="field">
                    <label for="name">Name</label>
                    <input class="input" id="name" type="text" name="name" value="{{ old('name', $coupon->name) }}" maxlength="120" required>
                </div>
                <div class="field">
                    <label for="issuer">Issuer</label>
                    <select class="select" id="issuer" name="issuer" style="width:100%;min-height:42px;">
                        <option value="platform" @selected(old('issuer', $coupon->issuer ?? 'platform') === 'platform')>Platform</option>
                        <option value="vendor" @selected(old('issuer', $coupon->issuer ?? 'platform') === 'vendor')>Vendor</option>
                    </select>
                    <div class="field-help">Vendor coupons are locked to the selected seller's catalog.</div>
                </div>
                <div class="field">
                    <label for="type">Discount type</label>
                    <select class="select" id="type" name="type" style="width:100%;min-height:42px;">
                        <option value="percent" @selected(old('type', $coupon->type) === 'percent')>Percentage</option>
                        <option value="fixed" @selected(old('type', $coupon->type) === 'fixed')>Fixed amount</option>
                    </select>
                </div>
                <div class="field">
                    <label for="value">Value</label>
                    <input class="input" id="value" type="number" name="value" value="{{ old('value', $coupon->value) }}" min="1" required>
                    <div class="field-help">Percent (1–100) or amount in {{ \App\Modules\Wallet\Support\Money::label(config('atutu.shop.currency', 'MMK')) }}.</div>
                </div>
                <div class="field">
                    <label for="min_subtotal">Minimum spend</label>
                    <input class="input" id="min_subtotal" type="number" name="min_subtotal" value="{{ old('min_subtotal', $coupon->min_subtotal) }}" min="0">
                </div>
                <div class="field">
                    <label for="max_discount">Maximum discount</label>
                    <input class="input" id="max_discount" type="number" name="max_discount" value="{{ old('max_discount', $coupon->max_discount) }}" min="1" placeholder="No cap">
                </div>
                <div class="field">
                    <label for="usage_limit">Total usage limit</label>
                    <input class="input" id="usage_limit" type="number" name="usage_limit" value="{{ old('usage_limit', $coupon->usage_limit) }}" min="1" placeholder="Unlimited">
                </div>
                <div class="field">
                    <label for="per_user_limit">Uses per customer</label>
                    <input class="input" id="per_user_limit" type="number" name="per_user_limit" value="{{ old('per_user_limit', $coupon->per_user_limit ?? 1) }}" min="1" max="100" required>
                </div>
                <div class="field">
                    <label for="applies_to">Applies to</label>
                    <select class="select" id="applies_to" name="applies_to" style="width:100%;min-height:42px;">
                        @foreach (\App\Modules\Shop\Models\Coupon::SCOPES as $scope)
                            <option value="{{ $scope }}" @selected(old('applies_to', $coupon->applies_to) === $scope)>{{ ucfirst($scope) }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="field">
                    <label for="shop_category_id">Category (if scope = category)</label>
                    <select class="select" id="shop_category_id" name="shop_category_id" style="width:100%;min-height:42px;">
                        <option value="">None</option>
                        @foreach ($categories as $category)
                            <option value="{{ $category->id }}" @selected((int) old('shop_category_id', $coupon->shop_category_id) === $category->id)>{{ $category->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="field">
                    <label for="product_id">Product (if scope = product)</label>
                    <select class="select" id="product_id" name="product_id" style="width:100%;min-height:42px;">
                        <option value="">None</option>
                        @foreach ($products as $product)
                            <option value="{{ $product->id }}" @selected((int) old('product_id', $coupon->product_id) === $product->id)>{{ $product->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="field">
                    <label for="vendor_id">Seller (if scope = vendor)</label>
                    <select class="select" id="vendor_id" name="vendor_id" style="width:100%;min-height:42px;">
                        <option value="">None</option>
                        @foreach ($vendors as $vendor)
                            <option value="{{ $vendor->id }}" @selected((int) old('vendor_id', $coupon->vendor_id) === $vendor->id)>{{ $vendor->name }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="field">
                    <label for="starts_at">Starts at</label>
                    <input class="input" id="starts_at" type="datetime-local" name="starts_at" value="{{ old('starts_at', $coupon->starts_at?->format('Y-m-d\TH:i')) }}">
                </div>
                <div class="field">
                    <label for="ends_at">Ends at</label>
                    <input class="input" id="ends_at" type="datetime-local" name="ends_at" value="{{ old('ends_at', $coupon->ends_at?->format('Y-m-d\TH:i')) }}">
                </div>
                <div class="field full">
                    <label for="description">Description</label>
                    <textarea class="input" id="description" name="description" rows="3" maxlength="500">{{ old('description', $coupon->description) }}</textarea>
                </div>
            </div>

            <div class="form-actions" style="align-items:center;">
                <input type="hidden" name="is_active" value="0">
                <label class="check" style="margin:0;">
                    <input type="checkbox" name="is_active" value="1" @checked((bool) old('is_active', $coupon->is_active ?? true))>
                    Redeemable
                </label>
                <input type="hidden" name="members_only" value="0">
                <label class="check" style="margin:0;">
                    <input type="checkbox" name="members_only" value="1" @checked((bool) old('members_only', $coupon->members_only ?? false))>
                    Members only
                </label>
                <button class="btn btn-primary" type="submit">{{ $coupon->exists ? 'Save changes' : 'Create coupon' }}</button>
                <a class="btn btn-muted" href="{{ route('admin.coupons.index') }}">Cancel</a>
            </div>
        </form>
    </section>
@endsection
