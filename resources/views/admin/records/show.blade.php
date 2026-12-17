@extends('admin.layouts.app')

@section('title', $record['name'].' · '.$record['title'])
@section('heading', $record['name'])
@section('subheading', $record['title'])

@section('content')
    <section class="panel">
        @include('admin.records.partial', ['record' => $record])
    </section>
@endsection
