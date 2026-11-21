@php
    $active = $current ?? ($sort ?? null);
    $direction = $dir ?? request('dir', 'desc');
    $nextDir = $active === $key && $direction === 'asc' ? 'desc' : 'asc';
    $params = array_merge(request()->query(), ['sort' => $key, 'dir' => $nextDir]);
    unset($params['page']);
    $sortUrl = request()->url().'?'.http_build_query($params);
@endphp
<th class="sortable{{ ! empty($numeric) ? ' num' : '' }}">
    <a class="th-sort {{ $active === $key ? 'is-sorted' : '' }}" href="{{ $sortUrl }}">
        {{ $label }}<span class="sort-arrow">{{ $active === $key ? ($direction === 'asc' ? '↑' : '↓') : '↕' }}</span>
    </a>
</th>
