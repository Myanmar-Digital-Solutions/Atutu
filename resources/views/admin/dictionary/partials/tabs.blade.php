@php
    $dictionaryTabs = [
        ['route' => 'admin.dictionary.index', 'label' => 'Overview', 'active' => request()->routeIs('admin.dictionary.index')],
        ['route' => 'admin.dictionary.entries', 'label' => 'Entries', 'active' => request()->routeIs('admin.dictionary.entries')],
        ['route' => 'admin.dictionary.favorites', 'label' => 'Favourites', 'active' => request()->routeIs('admin.dictionary.favorites')],
        ['route' => 'admin.dictionary.quiz', 'label' => 'Quiz', 'active' => request()->routeIs('admin.dictionary.quiz')],
        ['route' => 'admin.dictionary.duplicates', 'label' => 'Duplicates', 'active' => request()->routeIs('admin.dictionary.duplicates')],
    ];
@endphp

<nav class="tabs" aria-label="Dictionary sections">
    @foreach ($dictionaryTabs as $tab)
        <a class="tab {{ $tab['active'] ? 'is-active' : '' }}" href="{{ route($tab['route']) }}">{{ $tab['label'] }}</a>
    @endforeach
</nav>
