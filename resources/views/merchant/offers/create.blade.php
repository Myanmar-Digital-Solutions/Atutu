@extends('merchant.layouts.app')

@section('title', 'New offer')
@section('heading', 'New offer')
@section('subheading', 'Create a draft offer for '.$merchant->name)

@section('content')
    @include('merchant.offers.partials.form', [
        'offer' => null,
        'action' => route('merchant.offers.store'),
        'formMethod' => 'POST',
        'submitLabel' => 'Save draft',
        'coverPreviewUrl' => null,
    ])
@endsection
