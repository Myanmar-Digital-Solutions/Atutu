@extends('admin.layouts.app')

@section('title', 'Mingalarpar · Settings')
@section('heading', 'Mingalarpar')
@section('subheading', 'Marketplace availability, offer limits and redemption rules')

@section('content')
    @include('admin.mingalarpar.partials.tabs')

    <div class="settings-main">
        @include('admin.settings.partials.form', [
            'actionRoute' => route('admin.mingalarpar.settings.update'),
        ])
    </div>
@endsection
