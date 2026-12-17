@php
    use App\Modules\Suite\Support\SuiteApps;

    // A tile says three things in this order: what the app is, what it is for, and
    // whether this workspace may open it. The last is the only one worth colour.
    $status = ! $tile['built']
        ? ['class' => 'is-gray', 'label' => 'Not open yet']
        : match ($tile['locked_reason']) {
            null => ['class' => 'is-green', 'label' => ucfirst((string) $tile['role'])],
            'plan' => ['class' => 'is-amber', 'label' => 'Not in this plan'],
            'unsubscribed' => ['class' => 'is-amber', 'label' => 'Needs a paid plan'],
            default => ['class' => 'is-gray', 'label' => 'Switched off'],
        };

    $mark = SuiteApps::mark($tile['key']);
    $open = $tile['built'] && $tile['open'];
    // A promised app goes somewhere too — its own page says what is coming. A built
    // app this seat may not open stays put, because the reason is the plan, not a page.
    $goes = $open || ! $tile['built'];
    $tag = $goes ? 'a' : 'div';
@endphp

<{{ $tag }} class="suite-tile {{ $open ? '' : ($tile['built'] ? 'is-locked' : 'is-soon') }}"
    @if ($goes) href="{{ $tile['route'] }}" @endif>
    @if ($tile['built'] && $open)
        <form method="POST" action="{{ route('suite.app.favorite', ['app' => $tile['key']]) }}"
              onclick="event.stopPropagation()">
            @csrf
            <input type="hidden" name="favorite" value="{{ $tile['favorite'] ? '0' : '1' }}">
            <button class="suite-star {{ $tile['favorite'] ? 'is-on' : '' }}" type="submit"
                    title="{{ $tile['favorite'] ? 'Remove from your apps' : 'Add to your apps' }}"
                    aria-label="{{ $tile['favorite'] ? 'Unstar' : 'Star' }} {{ $tile['name'] }}">
                @include('suite.partials.icon', ['name' => 'star', 'fill' => $tile['favorite']])
            </button>
        </form>
    @endif

    <span class="suite-tile-head">
        <span class="suite-mark">
            @if ($mark['icon'])
                @include('suite.partials.icon', ['name' => $mark['icon'], 'size' => 16])
            @else
                {{ $mark['initials'] }}
            @endif
        </span>
        <span class="suite-tile-name">{{ $tile['name'] }}</span>
    </span>

    <span class="suite-tile-blurb">{{ $tile['blurb'] }}</span>

    <span class="suite-tile-foot">
        <span class="badge tiny {{ $status['class'] }}">{{ $status['label'] }}</span>
        @if ($open && $tile['can_write'])
            <span class="badge tiny is-blue">Can edit</span>
        @endif
    </span>
</{{ $tag }}>
