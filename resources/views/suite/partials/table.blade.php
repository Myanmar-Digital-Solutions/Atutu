@php
    /*
     * One list, drawn the same way in every app: a sticky 36px header in the same
     * 12px the rows are set in, and 24px of air on the leading edge so the first
     * column lines up with the card it sits in.
     *
     * columns: list of ['label' => string|null, 'class' => 'num'|""]
     * rows:    list of ['url' => string|null, 'cells' => list of
     *            ['v' => string|null, 'sub' => string|null, 'class' => '', 'pill' =>
     *             'ok'|'warn'|'bad'|'gray', 'strong' => bool, 'initial' => string|null]]
     * totals:  the footer line, one cell per column, or null for a list that adds up
     *            to nothing.
     * empty:   the line to show when there is nothing to list.
     */
    $rows = $rows ?? [];
    $columns = $columns ?? [];
    $totals = $totals ?? null;
@endphp

<div class="su-tablewrap">
    <table class="table su-table">
        <thead>
            <tr>
                @foreach ($columns as $column)
                    <th class="{{ $column['class'] ?? '' }}">
                        @if (! empty($column['sort']))
                            <a class="su-sort {{ request('sort') === $column['sort'] ? 'is-on' : '' }}"
                               href="{{ url(request()->fullUrlWithQuery(['sort' => $column['sort'], 'page' => null])) }}">
                                {{ $column['label'] }}
                                @include('suite.partials.icon', ['name' => 'sort', 'size' => 11])
                            </a>
                        @else
                            {{ $column['label'] }}
                        @endif
                    </th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @foreach ($rows as $row)
                <tr @if (! empty($row['url'])) data-href="{{ $row['url'] }}" tabindex="0" @endif>
                    @foreach (array_values($row['cells'] ?? []) as $index => $cell)
                        <td class="{{ $cell['class'] ?? '' }}{{ $index === 0 ? ' su-lead' : '' }}">
                            @if (! empty($cell['initial']))
                                <span class="su-cell-face">
                                    <span class="avatar">{{ $cell['initial'] }}</span>
                                    <span class="su-cell-text">
                                        @include('suite.partials.cell', [
                                            'cell' => $cell,
                                            'url' => $index === 0 && ! empty($row['url']) ? $row['url'] : null,
                                        ])
                                    </span>
                                </span>
                            @else
                                @include('suite.partials.cell', [
                                    'cell' => $cell,
                                    'url' => $index === 0 && ! empty($row['url']) ? $row['url'] : null,
                                ])
                            @endif
                        </td>
                    @endforeach
                </tr>
            @endforeach
        </tbody>

        @if ($totals !== null)
            <tfoot>
                <tr>
                    @foreach (array_values($totals) as $index => $total)
                        <td class="{{ ($columns[$index]['class'] ?? '') }}{{ $index === 0 ? ' su-lead' : '' }}">
                            <span class="su-strong">{{ $total }}</span>
                        </td>
                    @endforeach
                </tr>
            </tfoot>
        @endif
    </table>

    @if ($rows === [])
        <div class="su-blank">
            @include('suite.partials.icon', ['name' => 'search', 'size' => 16])
            <span>{{ $empty ?? 'Nothing here yet.' }}</span>
        </div>
    @endif
</div>
