{{--
    The desk bell. It subscribes to the signed-in person's own private channel and
    refetches this surface's inbox whenever that channel pings, because a fan-out
    arrives as a bare "something changed" with no row attached.

    Include with a surface: admin, merchant, partner or suite. The surface picks the
    endpoints and, through BackOfficeLink, which page each row opens.
--}}
@php
    $bellSurface = $bellSurface ?? 'admin';
    $bellInbox = route($bellSurface.'.notifications.inbox');
    $bellReverb = config('broadcasting.default') === 'reverb'
        ? config('broadcasting.connections.reverb', [])
        : null;
@endphp
<div class="bell" data-bell
     data-inbox="{{ $bellInbox }}"
     data-read-base="{{ Illuminate\Support\Str::beforeLast($bellInbox, 'inbox') }}"
     data-read-all="{{ route($bellSurface.'.notifications.read_all') }}"
     data-auth="{{ asset('back-office/broadcasting/auth') }}"
     data-user="{{ auth()->id() }}"
     data-csrf="{{ csrf_token() }}"
     data-socket="{{ $bellReverb === null ? '' : json_encode([
         'key' => $bellReverb['key'] ?? null,
         'port' => $bellReverb['options']['port'] ?? 8080,
         'host' => $bellReverb['options']['host'] ?? '127.0.0.1',
     ]) }}">
    <button type="button" class="bell-btn" data-bell-button aria-haspopup="true" aria-expanded="false">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 8a6 6 0 0 0-12 0c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.7 21a2 2 0 0 1-3.4 0"/></svg>
        <span class="bell-badge" data-bell-badge hidden>0</span>
    </button>
    <div class="bell-panel" data-bell-panel hidden>
        <div class="bell-head">
            <strong>Notifications</strong>
            <span class="bell-state" data-bell-state></span>
        </div>
        <div class="bell-list" data-bell-list></div>
        <div class="bell-foot">
            <button type="button" class="btn btn-ghost btn-sm" data-bell-mark-all>Mark all read</button>
            @if (Route::has($bellSurface.'.notifications.feed'))
                <a class="btn btn-sm" href="{{ route($bellSurface.'.notifications.feed') }}">All notifications</a>
            @endif
        </div>
    </div>
</div>
<script src="{{ asset('backoffice-realtime.js') }}?v={{ filemtime(public_path('backoffice-realtime.js')) }}" defer></script>
