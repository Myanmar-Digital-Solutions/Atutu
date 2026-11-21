@extends('admin.layouts.app')

@section('title', $publisher->exists ? 'Edit publisher' : 'New publisher')
@section('heading', 'Shop')
@section('subheading', $publisher->exists ? 'Edit publisher · '.$publisher->name : 'New publisher · Add a publisher to the eBook directory')

@section('content')
    @include('admin.shop.partials.tabs')

    <form method="POST"
          action="{{ $publisher->exists ? route('admin.shop.publishers.update', $publisher) : route('admin.shop.publishers.store') }}">
        @csrf
        @if ($publisher->exists)
            @method('PUT')
        @endif

        <div class="product-editor">
            <div class="product-editor-main">
                <section class="panel">
                    <div class="panel-head">
                        <h2 class="panel-title">Publisher</h2>
                        <span class="badge is-gray tiny">{{ $publisher->exists ? 'Editing #'.$publisher->id : 'Draft' }}</span>
                    </div>
                    <div class="form-grid">
                        <div class="field">
                            <label for="name">Name</label>
                            <input @class(['input', 'is-invalid' => $errors->has('name')]) id="name" type="text" name="name" value="{{ old('name', $publisher->name) }}" maxlength="160" required>
                            @error('name')<p class="field-error">{{ $message }}</p>@enderror
                        </div>

                        <div class="field">
                            <label for="slug">Slug</label>
                            <input @class(['input mono', 'is-invalid' => $errors->has('slug')]) id="slug" type="text" name="slug" value="{{ old('slug', $publisher->slug) }}" maxlength="180" placeholder="auto-generated">
                            @error('slug')<p class="field-error">{{ $message }}</p>@enderror
                        </div>

                        <div class="field">
                            <label for="owner_phone">Owner phone</label>
                            <input @class(['input', 'is-invalid' => $errors->has('owner_phone')]) id="owner_phone" type="text" name="owner_phone" value="{{ old('owner_phone', $publisher->owner?->phone) }}" maxlength="20" placeholder="09xxxxxxxxx">
                            <div class="field-help">The Atutu account that receives this publisher's royalty share. Leave blank for a display-only publisher.</div>
                            @error('owner_phone')<p class="field-error">{{ $message }}</p>@enderror
                        </div>

                        <div class="field">
                            <label for="status">Status</label>
                            <select class="select" id="status" name="status" style="width: 100%;min-height: 42px;">
                                @foreach (\App\Modules\Shop\Models\Publisher::STATUSES as $option)
                                    <option value="{{ $option }}" @selected(old('status', $publisher->status) === $option)>{{ ucfirst($option) }}</option>
                                @endforeach
                            </select>
                            @error('status')<p class="field-error">{{ $message }}</p>@enderror
                        </div>

                        <div class="field">
                            <label for="website">Website</label>
                            <input @class(['input', 'is-invalid' => $errors->has('website')]) id="website" type="url" name="website" value="{{ old('website', $publisher->website) }}" maxlength="255" placeholder="https://…">
                            @error('website')<p class="field-error">{{ $message }}</p>@enderror
                        </div>

                        <div class="field">
                            <label for="logo_url">Logo URL</label>
                            <input @class(['input', 'is-invalid' => $errors->has('logo_url')]) id="logo_url" type="url" name="logo_url" value="{{ old('logo_url', $publisher->logo_url) }}" maxlength="500" placeholder="https://…/logo.png">
                            @error('logo_url')<p class="field-error">{{ $message }}</p>@enderror
                        </div>

                        <div class="field full">
                            <label for="description">Description</label>
                            <textarea @class(['input', 'is-invalid' => $errors->has('description')]) id="description" name="description" rows="4" maxlength="2000">{{ old('description', $publisher->description) }}</textarea>
                            @error('description')<p class="field-error">{{ $message }}</p>@enderror
                        </div>
                    </div>
                </section>
            </div>
        </div>

        <div class="product-actions">
            <a class="btn btn-muted" href="{{ route('admin.shop.publishers.index') }}">Cancel</a>
            <button class="btn btn-primary" type="submit">{{ $publisher->exists ? 'Save changes' : 'Create publisher' }}</button>
        </div>
    </form>
@endsection
