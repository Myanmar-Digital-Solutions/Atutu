@extends('admin.layouts.app')

@section('title', $moduleLabel.' · Settings')
@section('heading', $moduleLabel)
@section('subheading', $group['description'] ?? 'Module settings')

@section('content')
    @includeIf('admin.'.$module.'.partials.tabs')

    <div class="settings-main">
        @include('admin.settings.partials.form', [
            'actionRoute' => route('admin.'.$module.'.settings.update'),
        ])
    </div>
@endsection
