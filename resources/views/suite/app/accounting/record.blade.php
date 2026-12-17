@extends('suite.layouts.app')

@php
    /*
     * One record, read the same way in every part of Books: the head names it, the
     * left column holds what happened, the right column holds the facts about it.
     * A record screen never runs a query of its own beyond the one it was built on,
     * so what it shows is what the API already answers.
     */
    $blocks = $blocks ?? [];
    $aside = $aside ?? [];
@endphp

@section('title', $recordTitle ?? $pageTitle)

@section('chips')
    @foreach ($chips ?? [] as $chip)
        <span class="suite-chip {{ $chip['tone'] ?? '' }}">{{ $chip['label'] }}</span>
    @endforeach
@endsection

@section('tools')
    <a class="btn btn-ghost btn-sm" href="{{ $back ?? '' }}">
        @include('suite.partials.icon', ['name' => 'chevron', 'size' => 13])
        {{ $backLabel ?? 'Back to the list' }}
    </a>
@endsection

@section('lede')
    @if (! empty($lede))
        <p class="suite-lede">{{ $lede }}</p>
    @endif
@endsection

@section('content')
    @include('suite.partials.kpis', ['kpis' => $kpis ?? []])

    @if (! empty($note))
        <div class="suite-note {{ $note['tone'] ?? '' }}">{{ $note['text'] }}</div>
    @endif

    <div class="su-split">
        <div>
            @foreach ($blocks as $block)
                @php $padded = empty($block['lines']) && ! empty($block['facts']); @endphp

                <section class="su-card">
                    <div class="su-card-head">
                        <h2 class="su-card-title">
                            @if (! empty($block['icon']))
                                @include('suite.partials.icon', ['name' => $block['icon'], 'size' => 15])
                            @endif
                            {{ $block['title'] }}
                        </h2>
                        @if (! empty($block['sub']))
                            <span class="su-card-sub">{{ $block['sub'] }}</span>
                        @endif
                    </div>

                    <div class="su-card-body{{ $padded ? '' : ' flush' }}">
                        @if (! empty($block['lines']))
                            <dl class="su-lines">
                                @foreach ($block['lines'] as $line)
                                    <div>
                                        <dt>{{ $line['label'] }}</dt>
                                        <dd class="su-money {{ ($line['strong'] ?? false) ? 'su-strong' : '' }}">{{ $line['value'] }}</dd>
                                    </div>
                                @endforeach
                            </dl>
                        @elseif ($padded)
                            @include('suite.partials.facts', ['facts' => $block['facts']])
                        @else
                            @include('suite.partials.table', [
                                'columns' => $block['columns'] ?? [],
                                'rows' => $block['rows'] ?? [],
                                'totals' => $block['totals'] ?? null,
                                'empty' => $block['blank'] ?? 'Nothing here yet.',
                            ])
                        @endif
                    </div>
                </section>
            @endforeach
        </div>

        <div>
            @foreach ($aside as $card)
                <section class="su-card">
                    <div class="su-card-head">
                        <h2 class="su-card-title">{{ $card['title'] }}</h2>
                        @if (! empty($card['sub']))
                            <span class="su-card-sub">{{ $card['sub'] }}</span>
                        @endif
                    </div>
                    <div class="su-card-body">
                        @include('suite.partials.facts', ['facts' => $card['facts'] ?? []])

                        @if (! empty($card['lines']))
                            <dl class="su-lines">
                                @foreach ($card['lines'] as $line)
                                    <div>
                                        <dt>{{ $line['label'] }}</dt>
                                        <dd class="su-money {{ ($line['strong'] ?? false) ? 'su-strong' : '' }}">{{ $line['value'] }}</dd>
                                    </div>
                                @endforeach
                            </dl>
                        @endif

                        @if (! empty($card['links']))
                            <div class="su-links">
                                @foreach ($card['links'] as $link)
                                    <a href="{{ $link['url'] }}">
                                        @include('suite.partials.icon', ['name' => 'chevron-right', 'size' => 12])
                                        {{ $link['label'] }}
                                    </a>
                                @endforeach
                            </div>
                        @endif
                    </div>
                </section>
            @endforeach
        </div>
    </div>
@endsection
