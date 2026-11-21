@extends('admin.layouts.app')

@section('title', 'Edit '.$vendor->name)
@section('heading', 'Shop')
@section('subheading', $vendor->name.' · Edit shop profile')

@section('content')
    @include('admin.shop.partials.tabs')

    <form method="POST" action="{{ route('admin.vendors.update', $vendor) }}">
        @csrf
        @method('PUT')

        <div class="grid-2">
            <section class="panel">
                <div class="panel-head">
                    <h2 class="panel-title">Shop details</h2>
                    <span class="badge is-gray tiny">#{{ $vendor->id }}</span>
                </div>
                <div class="panel-body">
                    <div class="form-grid">
                        <div class="field full">
                            <label for="name">Shop name</label>
                            <input @class(['input', 'is-invalid' => $errors->has('name')]) id="name" type="text" name="name" value="{{ old('name', $vendor->name) }}" maxlength="120" required>
                            @error('name')<p class="field-error">{{ $message }}</p>@enderror
                        </div>

                        <div class="field full">
                            <label for="slug">Slug</label>
                            <input class="input mono" id="slug" type="text" value="{{ $vendor->slug }}" disabled>
                            <div class="field-help">The shop URL stays fixed so existing links keep working.</div>
                        </div>

                        <div class="field full">
                            <label for="logo_url">Logo URL</label>
                            <input @class(['input', 'is-invalid' => $errors->has('logo_url')]) id="logo_url" type="url" name="logo_url" value="{{ old('logo_url', $vendor->logo_url) }}" maxlength="500" placeholder="https://…/logo.jpg">
                            @error('logo_url')<p class="field-error">{{ $message }}</p>@enderror
                        </div>

                        <div class="field full">
                            <label for="description">Description</label>
                            <textarea @class(['input', 'is-invalid' => $errors->has('description')]) id="description" name="description" rows="4" maxlength="500" placeholder="What the buyer should know about this shop">{{ old('description', $vendor->description) }}</textarea>
                            <div class="field-help">Up to 500 characters.</div>
                            @error('description')<p class="field-error">{{ $message }}</p>@enderror
                        </div>
                    </div>
                </div>
            </section>

            <section class="panel">
                <div class="panel-head">
                    <h2 class="panel-title">Contact</h2>
                </div>
                <div class="panel-body">
                    <div class="form-grid">
                        <div class="field">
                            <label for="phone">Phone</label>
                            <input @class(['input', 'is-invalid' => $errors->has('phone')]) id="phone" type="text" name="phone" value="{{ old('phone', $vendor->phone) }}" maxlength="40">
                            @error('phone')<p class="field-error">{{ $message }}</p>@enderror
                        </div>

                        <div class="field">
                            <label for="viber">Viber</label>
                            <input @class(['input', 'is-invalid' => $errors->has('viber')]) id="viber" type="text" name="viber" value="{{ old('viber', $vendor->viber) }}" maxlength="40">
                            @error('viber')<p class="field-error">{{ $message }}</p>@enderror
                        </div>

                        <div class="field full">
                            <label for="telegram">Telegram</label>
                            <input @class(['input', 'is-invalid' => $errors->has('telegram')]) id="telegram" type="text" name="telegram" value="{{ old('telegram', $vendor->telegram) }}" maxlength="120" placeholder="Username or invite link">
                            @error('telegram')<p class="field-error">{{ $message }}</p>@enderror
                        </div>

                        <div class="field">
                            <label for="facebook">Facebook</label>
                            <input @class(['input', 'is-invalid' => $errors->has('facebook')]) id="facebook" type="text" name="facebook" value="{{ old('facebook', $vendor->facebook) }}" maxlength="255" placeholder="https://facebook.com/…">
                            @error('facebook')<p class="field-error">{{ $message }}</p>@enderror
                        </div>

                        <div class="field">
                            <label for="instagram">Instagram</label>
                            <input @class(['input', 'is-invalid' => $errors->has('instagram')]) id="instagram" type="text" name="instagram" value="{{ old('instagram', $vendor->instagram) }}" maxlength="255" placeholder="https://instagram.com/…">
                            @error('instagram')<p class="field-error">{{ $message }}</p>@enderror
                        </div>

                        <div class="field">
                            <label for="tiktok">TikTok</label>
                            <input @class(['input', 'is-invalid' => $errors->has('tiktok')]) id="tiktok" type="text" name="tiktok" value="{{ old('tiktok', $vendor->tiktok) }}" maxlength="255" placeholder="https://tiktok.com/@…">
                            @error('tiktok')<p class="field-error">{{ $message }}</p>@enderror
                        </div>

                        <div class="field">
                            <label for="website">Website</label>
                            <input @class(['input', 'is-invalid' => $errors->has('website')]) id="website" type="text" name="website" value="{{ old('website', $vendor->website) }}" maxlength="255" placeholder="https://…">
                            @error('website')<p class="field-error">{{ $message }}</p>@enderror
                        </div>
                    </div>
                </div>
            </section>

            <section class="panel">
                <div class="panel-head">
                    <h2 class="panel-title">Location &amp; identity</h2>
                </div>
                <div class="panel-body">
                    <div class="form-grid">
                        <div class="field full">
                            <label for="nrc_number">NRC number</label>
                            <input @class(['input mono', 'is-invalid' => $errors->has('nrc_number')]) id="nrc_number" type="text" name="nrc_number" value="{{ old('nrc_number', $vendor->nrc_number) }}" maxlength="40">
                            <div class="field-help">
                                The NRC photo is available on the
                                <a href="{{ route('admin.vendors.show', $vendor) }}">shop page</a>.
                            </div>
                            @error('nrc_number')<p class="field-error">{{ $message }}</p>@enderror
                        </div>

                        <div class="field full">
                            <label for="address">Shop address</label>
                            <input @class(['input', 'is-invalid' => $errors->has('address')]) id="address" type="text" name="address" value="{{ old('address', $vendor->address) }}" maxlength="255">
                            @error('address')<p class="field-error">{{ $message }}</p>@enderror
                        </div>

                        <div class="field">
                            <label for="city">City</label>
                            <input @class(['input', 'is-invalid' => $errors->has('city')]) id="city" type="text" name="city" value="{{ old('city', $vendor->city) }}" maxlength="120">
                            @error('city')<p class="field-error">{{ $message }}</p>@enderror
                        </div>
                    </div>
                </div>
            </section>

            <section class="panel">
                <div class="panel-head">
                    <h2 class="panel-title">Payout account</h2>
                </div>
                <div class="panel-body">
                    <div class="form-grid">
                        <div class="field full">
                            <label for="payout_method">Payout method</label>
                            <select @class(['select', 'is-invalid' => $errors->has('payout_method')]) id="payout_method" name="payout_method" style="width: 100%;min-height: 42px;" data-payout-method>
                                <option value="">Atutu wallet</option>
                                @foreach ([
                                    \App\Modules\Shop\Models\Vendor::PAYOUT_WALLET => 'Atutu Wallet',
                                    \App\Modules\Shop\Models\Vendor::PAYOUT_KBZPAY => 'KBZPay',
                                    \App\Modules\Shop\Models\Vendor::PAYOUT_WAVEPAY => 'WavePay',
                                    \App\Modules\Shop\Models\Vendor::PAYOUT_BANK => 'Bank transfer',
                                ] as $value => $label)
                                    <option value="{{ $value }}" @selected(old('payout_method', $vendor->payout_method) === $value)>{{ $label }}</option>
                                @endforeach
                            </select>
                            @error('payout_method')<p class="field-error">{{ $message }}</p>@enderror
                        </div>

                        <div class="field" data-payout-account @if (in_array(old('payout_method', $vendor->payout_method), [null, '', \App\Modules\Shop\Models\Vendor::PAYOUT_WALLET], true)) hidden @endif>
                            <label for="payout_account_name">Account name</label>
                            <input @class(['input', 'is-invalid' => $errors->has('payout_account_name')]) id="payout_account_name" type="text" name="payout_account_name" value="{{ old('payout_account_name', $vendor->payout_account_name) }}" maxlength="120">
                            @error('payout_account_name')<p class="field-error">{{ $message }}</p>@enderror
                        </div>

                        <div class="field" data-payout-account @if (in_array(old('payout_method', $vendor->payout_method), [null, '', \App\Modules\Shop\Models\Vendor::PAYOUT_WALLET], true)) hidden @endif>
                            <label for="payout_account_number">Account number</label>
                            <input @class(['input mono', 'is-invalid' => $errors->has('payout_account_number')]) id="payout_account_number" type="text" name="payout_account_number" value="{{ old('payout_account_number', $vendor->payout_account_number) }}" maxlength="60">
                            @error('payout_account_number')<p class="field-error">{{ $message }}</p>@enderror
                        </div>

                        <div class="field full">
                            <div class="field-help">Wallet payouts settle to the owner's Atutu wallet; provider account details are cleared when the wallet is selected.</div>
                        </div>
                    </div>
                </div>
            </section>

            <section class="panel">
                <div class="panel-head">
                    <h2 class="panel-title">Shipping</h2>
                    <span class="badge is-gray tiny">{{ \App\Modules\Wallet\Support\Money::label(config('atutu.shop.currency', 'MMK')) }}</span>
                </div>
                <div class="panel-body">
                    <div class="form-grid">
                        <div class="field">
                            <label for="shipping_fee">Shipping fee</label>
                            <input @class(['input', 'is-invalid' => $errors->has('shipping_fee')]) id="shipping_fee" type="number" name="shipping_fee" value="{{ old('shipping_fee', $vendor->shipping_fee) }}" min="0" step="1" placeholder="0">
                            @error('shipping_fee')<p class="field-error">{{ $message }}</p>@enderror
                        </div>

                        <div class="field">
                            <label for="free_shipping_threshold">Free shipping over</label>
                            <input @class(['input', 'is-invalid' => $errors->has('free_shipping_threshold')]) id="free_shipping_threshold" type="number" name="free_shipping_threshold" value="{{ old('free_shipping_threshold', $vendor->free_shipping_threshold) }}" min="0" step="1" placeholder="No free shipping">
                            @error('free_shipping_threshold')<p class="field-error">{{ $message }}</p>@enderror
                        </div>

                        <div class="field full">
                            <label for="delivery_note">Delivery note</label>
                            <input @class(['input', 'is-invalid' => $errors->has('delivery_note')]) id="delivery_note" type="text" name="delivery_note" value="{{ old('delivery_note', $vendor->delivery_note) }}" maxlength="255" placeholder="e.g. Ships within 2–3 days">
                            @error('delivery_note')<p class="field-error">{{ $message }}</p>@enderror
                        </div>
                    </div>
                </div>
            </section>
        </div>

        <div class="form-actions" style="margin-top: 18px;">
            <a class="btn btn-muted" href="{{ route('admin.vendors.show', $vendor) }}">Cancel</a>
            <button class="btn btn-primary" type="submit">Save changes</button>
        </div>
    </form>

    <script>
        (function () {
            var select = document.querySelector('[data-payout-method]');
            var accountFields = document.querySelectorAll('[data-payout-account]');

            if (!select) {
                return;
            }

            function sync() {
                var wallet = select.value === '' || select.value === 'wallet';
                accountFields.forEach(function (field) {
                    field.hidden = wallet;
                });
            }

            select.addEventListener('change', sync);
            sync();
        })();
    </script>
@endsection
