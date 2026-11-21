@extends('admin.layouts.app')

@section('title', 'Settings · '.($group['label'] ?? 'General'))
@section('heading', 'Settings')
@section('subheading', $group['description'] ?? 'Configure the platform, appearance and integrations.')

@section('content')
    <div class="settings">
        <aside class="panel settings-nav" aria-label="Settings sections">
            <span class="settings-nav-label">Configuration</span>
            @foreach ($groups as $slug => $definition)
                <a href="{{ route('admin.settings.show', $slug) }}"
                   class="settings-nav-link {{ $slug === $groupSlug ? 'is-active' : '' }}">
                    <span>{{ $definition['label'] ?? $slug }}</span>
                    @if (! empty($definition['description']))
                        <small>{{ $definition['description'] }}</small>
                    @endif
                </a>
            @endforeach
        </aside>

        <div class="settings-main">
            @include('admin.settings.partials.form', [
                'actionRoute' => route('admin.settings.update', $groupSlug),
            ])

            @if ($groupSlug === 'mail' && ! empty($mail))
                @include('admin.settings.partials.mail-test', ['mail' => $mail])
            @endif
        </div>
    </div>
@endsection
