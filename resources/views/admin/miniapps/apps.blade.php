@extends('admin.layouts.app')

@section('title', 'Mini apps')
@section('heading', 'Mini apps')
@section('subheading', 'The launcher registry members see in the app')

@php
    $icons = \App\Modules\MiniApps\Support\MiniAppIconSet::all();
    $pickerKeys = \App\Modules\MiniApps\Support\MiniAppIconSet::pickerKeys();

    $safeColor = fn (?string $value): string => preg_match('/^#[0-9a-fA-F]{6}$/', (string) $value) === 1
        ? (string) $value
        : '#3390EC';

    $isEditing = $editing !== null;
    $editingColor = $pinnedColor ?? $safeColor(old('color', $editing?->color));
    $previewIconKey = old('icon', $editing?->icon) ?: 'apps';
    $previewName = old('name', $editing?->name) ?: 'New mini app';
    $previewDesc = old('description', $editing?->description) ?: 'Short description shown under the tile name.';
    $previewColor = $pinnedColor ?? (old('color', $editing?->color) ?: '#3390EC');

    $nextPosition = $launcherApps->isEmpty() ? 0 : (int) $launcherApps->max('position') + 1;
    $rankById = $launcherApps->values()->mapWithKeys(fn ($app, $index) => [$app->id => $index + 1]);
    $firstId = $launcherApps->first()?->id;
    $lastId = $launcherApps->last()?->id;

    $stateUrl = fn (string $value): string => route('admin.miniapps.apps', array_filter([
        'q' => $search !== '' ? $search : null,
        'state' => $value === 'all' ? null : $value,
    ]));

    $chevronUp = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m18 15-6-6-6 6"/></svg>';
    $chevronDown = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>';
    $copyIcon = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="9" y="9" width="12" height="12" rx="2"/><path d="M5 15H4a2 2 0 0 1-2-2V4a2 2 0 0 1 2-2h9a2 2 0 0 1 2 2v1"/></svg>';
@endphp

@section('content')
    @include('admin.miniapps.partials.tabs')

    <div class="stat-grid">
        <div class="stat">
            <span class="stat-label">Mini apps</span>
            <span class="stat-value">{{ number_format($stats['total']) }}</span>
            <span class="stat-hint">In the registry</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Live in launcher</span>
            <span class="stat-value">{{ number_format($stats['active']) }}</span>
            <div class="ma-meter" aria-hidden="true">
                <span style="width: {{ $stats['total'] > 0 ? round($stats['active'] / $stats['total'] * 100) : 0 }}%;"></span>
            </div>
            <span class="stat-hint">{{ $stats['total'] > 0 ? round($stats['active'] / $stats['total'] * 100) : 0 }}% of the registry is visible to members</span>
        </div>
        <div class="stat is-gray">
            <span class="stat-label">Hidden</span>
            <span class="stat-value">{{ number_format($stats['hidden']) }}</span>
            <span class="stat-hint">Kept in the registry, not shown</span>
        </div>
    </div>

    <div class="ma-workspace">
        <section class="panel" id="app-form">
            <div class="panel-head">
                <div class="panel-heading">
                    <h2 class="panel-title">{{ $isEditing ? 'Edit mini app' : 'Add a mini app' }}</h2>
                    @if ($isEditing)
                        <span class="badge is-violet tiny mono">{{ $editing->slug }}</span>
                    @endif
                </div>
                @if ($isEditing)
                    <a class="btn btn-sm btn-muted" href="{{ route('admin.miniapps.apps') }}">Cancel edit</a>
                @else
                    <span class="badge is-gray">Slug auto-generated</span>
                @endif
            </div>

            <form id="ma-form" method="POST" action="{{ $isEditing ? route('admin.miniapps.apps.update', $editing) : route('admin.miniapps.apps.store') }}">
                @csrf
                @if ($isEditing)
                    @method('PATCH')
                @endif

                <div class="form-grid">
                    <div class="field">
                        <label for="ma-name">Name</label>
                        <input class="input" id="ma-name" name="name" data-field="name" value="{{ old('name', $editing?->name) }}" maxlength="120" required autocomplete="off">
                    </div>

                    <div class="field">
                        <label for="ma-slug">Slug</label>
                        <input class="input mono" id="ma-slug" name="slug" data-field="slug" value="{{ old('slug', $editing?->slug) }}" maxlength="80" placeholder="auto" autocomplete="off">
                        <div class="field-help" id="ma-slug-hint">Leave blank to generate from the name.</div>
                    </div>

                    <div class="field full">
                        <label for="ma-description">
                            Description
                            <span class="ma-counter" id="ma-desc-count">{{ mb_strlen((string) old('description', $editing?->description)) }} / 300</span>
                        </label>
                        <textarea class="input" id="ma-description" name="description" data-field="description" maxlength="300" rows="3">{{ old('description', $editing?->description) }}</textarea>
                    </div>

                    <div class="field full">
                        <label id="ma-icon-label">Icon</label>
                        <div class="ma-icon-picker" role="group" aria-labelledby="ma-icon-label">
                            @foreach ($pickerKeys as $key)
                                <button type="button"
                                        class="ma-icon-option {{ $previewIconKey === $key ? 'is-selected' : '' }}"
                                        data-icon="{{ $key }}"
                                        title="{{ $key }}"
                                        aria-label="Use {{ $key }}"
                                        aria-pressed="{{ $previewIconKey === $key ? 'true' : 'false' }}">
                                    {!! $icons[$key] !!}
                                </button>
                            @endforeach
                        </div>
                        <div class="ma-icon-custom">
                            <input class="input mono" id="ma-icon" name="icon" data-field="icon" value="{{ old('icon', $editing?->icon) }}" maxlength="60" placeholder="apps" list="ma-icon-keys" autocomplete="off">
                            <datalist id="ma-icon-keys">
                                @foreach ($pickerKeys as $key)
                                    <option value="{{ $key }}"></option>
                                @endforeach
                            </datalist>
                            <span class="ma-icon-fallback" id="ma-icon-fallback" hidden>Unknown key — members see the grid icon</span>
                        </div>
                        <div class="field-help">Tile glyph key. Pick one above or type a Material icon name.</div>
                    </div>

                    <div class="field">
                        <label for="ma-color">Colour</label>
                        <div class="color-field">
                            <input type="color" id="ma-color-picker" data-field="color-picker" value="{{ $editingColor }}" aria-label="Pick tile colour" @disabled($pinnedColor !== null)>
                            <input class="input mono ma-color-text" id="ma-color" name="color" data-field="color" value="{{ $previewColor }}" maxlength="9" placeholder="#3390EC" autocomplete="off" {{ $pinnedColor !== null ? 'readonly' : '' }}>
                        </div>
                        @if ($pinnedColor !== null)
                            <div class="field-help">Pinned to this module's accent — members see the same colour on the tile and everywhere inside the module.</div>
                        @else
                            <div class="ma-swatches">
                                @foreach ($freeColors as $swatch)
                                    <button type="button" class="ma-swatch" data-color="{{ $swatch }}" style="background: {{ $swatch }};" title="{{ $swatch }}" aria-label="Use colour {{ $swatch }}"></button>
                                @endforeach
                            </div>
                            <div class="field-help">Module accents are reserved. New tiles pick from the free colours, and one colour can never serve two tiles.</div>
                        @endif
                    </div>

                    <div class="field">
                        <label for="ma-position">Position</label>
                        <input class="input" id="ma-position" type="number" min="0" max="9999" name="position" value="{{ old('position', $editing?->position ?? $nextPosition) }}">
                        <div class="field-help">Lower numbers appear first. Use the arrows in the registry to reorder.</div>
                    </div>

                    <div class="field full">
                        <label class="switch-row" for="ma-active">
                            <span class="switch">
                                <input type="hidden" name="is_active" value="0">
                                <input id="ma-active" type="checkbox" name="is_active" value="1" data-field="is_active" @checked(old('is_active', $editing?->is_active ?? true))>
                                <span class="switch-track" aria-hidden="true"></span>
                            </span>
                            <span class="switch-text">
                                <strong>Show in the member launcher</strong>
                                <small>Hidden apps stay in the registry but members never see the tile.</small>
                            </span>
                        </label>
                    </div>
                </div>

                <div class="form-actions">
                    <button class="btn btn-primary" type="submit">{{ $isEditing ? 'Save mini app' : 'Create mini app' }}</button>
                    @if ($isEditing)
                        <a class="btn btn-muted" href="{{ route('admin.miniapps.apps') }}">Cancel</a>
                    @endif
                    <span class="ma-form-note">Changes reach the member app immediately.</span>
                </div>
            </form>
        </section>

        <aside class="ma-side">
            <section class="panel ma-preview-panel">
                <div class="panel-head">
                    <h2 class="panel-title">Tile preview</h2>
                    <span class="badge {{ old('is_active', $editing?->is_active ?? true) ? 'is-green' : 'is-gray' }}" id="ma-preview-status">
                        {{ old('is_active', $editing?->is_active ?? true) ? 'Live in launcher' : 'Hidden' }}
                    </span>
                </div>
                <div class="panel-body">
                    <div class="ma-tile-card">
                        <span class="ma-tile-icon ma-tile-icon-lg" id="ma-preview-icon" style="background: {{ $editingColor }}1f; color: {{ $editingColor }};">
                            {!! $icons[$previewIconKey] ?? $icons['apps'] !!}
                        </span>
                        <strong class="ma-tile-card-name" id="ma-preview-name">{{ $previewName }}</strong>
                        <small class="ma-tile-card-desc" id="ma-preview-desc">{{ $previewDesc }}</small>
                        <span class="badge is-gray mono" id="ma-preview-color">{{ $previewColor }}</span>
                    </div>
                    <p class="ma-preview-note">This is how the tile renders in the member launcher.</p>
                </div>
            </section>

            <section class="panel">
                <div class="panel-head">
                    <h2 class="panel-title">Launcher order</h2>
                    <span class="badge is-gray">{{ number_format($launcherApps->count()) }} tiles</span>
                </div>
                <div class="panel-body ma-preview-body">
                    <div class="ma-phone">
                        <div class="ma-phone-head">
                            <span class="ma-phone-title">Mini apps</span>
                            <span class="ma-phone-sub">Tap a tile to edit it</span>
                        </div>
                        <div class="ma-phone-grid">
                            @forelse ($launcherApps as $tile)
                                <a class="ma-tile {{ $editing?->id === $tile->id ? 'is-editing' : '' }} {{ $tile->is_active ? '' : 'is-hidden' }}"
                                   href="{{ route('admin.miniapps.apps', ['edit' => $tile->id]) }}#app-form"
                                   data-app-id="{{ $tile->id }}"
                                   title="{{ $tile->is_active ? $tile->name : $tile->name.' (hidden from members)' }}">
                                    <span class="ma-tile-icon" style="background: {{ $safeColor($tile->color) }}1f; color: {{ $safeColor($tile->color) }};">
                                        {!! $icons[$tile->icon ?? 'apps'] ?? $icons['apps'] !!}
                                    </span>
                                    <span class="ma-tile-name">{{ $tile->name }}</span>
                                </a>
                            @empty
                                <p class="ma-preview-note">Tiles you create will appear here.</p>
                            @endforelse
                        </div>
                    </div>
                    <p class="ma-preview-note">Order matches the registry. Hidden tiles are dimmed.</p>
                </div>
            </section>
        </aside>
    </div>

    <section class="panel">
        <div class="panel-head">
            <div class="panel-heading">
                <h2 class="panel-title">Registry</h2>
                <span class="badge is-gray">{{ number_format($apps->count()) }}</span>
            </div>
            <form class="filters" method="GET" action="{{ route('admin.miniapps.apps') }}" role="search">
                <input class="input" type="search" name="q" id="ma-search" value="{{ $search }}" placeholder="Search name, slug or description" aria-label="Search mini apps" autocomplete="off">
                @if ($state !== 'all')
                    <input type="hidden" name="state" value="{{ $state }}">
                @endif
                <button class="btn btn-primary" type="submit">Search</button>
                @if ($search !== '')
                    <a class="btn btn-muted" href="{{ $stateUrl($state) }}">Clear</a>
                @endif
            </form>
        </div>

        <div class="panel-toolbar">
            <div class="filters">
                <a class="ma-chip {{ $state === 'all' ? 'is-active' : '' }}" href="{{ $stateUrl('all') }}">All <span>{{ number_format($stats['total']) }}</span></a>
                <a class="ma-chip {{ $state === 'active' ? 'is-active' : '' }}" href="{{ $stateUrl('active') }}">Live <span>{{ number_format($stats['active']) }}</span></a>
                <a class="ma-chip {{ $state === 'hidden' ? 'is-active' : '' }}" href="{{ $stateUrl('hidden') }}">Hidden <span>{{ number_format($stats['hidden']) }}</span></a>
            </div>
            <span class="help">Reordering swaps neighbours in the launcher.</span>
        </div>

        <div class="table-wrap">
            <table class="table" id="ma-table">
                <thead>
                    <tr>
                        <th>Order</th>
                        <th>Mini app</th>
                        <th>Slug</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($apps as $app)
                        <tr data-search="{{ mb_strtolower($app->name.' '.$app->slug.' '.($app->description ?? '')) }}">
                            <td>
                                <div class="ma-order">
                                    <span class="ma-rank">{{ $rankById[$app->id] ?? '—' }}</span>
                                    <form method="POST" action="{{ route('admin.miniapps.apps.move', $app) }}" class="ma-move">
                                        @csrf
                                        @method('PATCH')
                                        <button type="submit" name="direction" value="up" class="btn btn-sm btn-muted btn-icon"
                                                @disabled($search !== '' || $app->id === $firstId)
                                                title="{{ $search !== '' ? 'Clear the search to reorder' : 'Move up' }}"
                                                aria-label="Move {{ $app->name }} up">
                                            {!! $chevronUp !!}
                                        </button>
                                        <button type="submit" name="direction" value="down" class="btn btn-sm btn-muted btn-icon"
                                                @disabled($search !== '' || $app->id === $lastId)
                                                title="{{ $search !== '' ? 'Clear the search to reorder' : 'Move down' }}"
                                                aria-label="Move {{ $app->name }} down">
                                            {!! $chevronDown !!}
                                        </button>
                                    </form>
                                </div>
                            </td>
                            <td>
                                <div class="tree-cell">
                                    <span class="ma-app-icon" style="background: {{ $safeColor($app->color) }}1f; color: {{ $safeColor($app->color) }};">
                                        {!! $icons[$app->icon ?? 'apps'] ?? $icons['apps'] !!}
                                    </span>
                                    <div class="tree-text">
                                        <div class="cell-main">
                                            {{ $app->name }}
                                            @if ($editing?->id === $app->id)
                                                <span class="badge is-violet tiny">Editing</span>
                                            @endif
                                        </div>
                                        <div class="cell-sub ma-desc">{{ $app->description ?: 'No description' }}</div>
                                    </div>
                                </div>
                            </td>
                            <td>
                                <span class="ma-slug">
                                    <span class="mono">{{ $app->slug }}</span>
                                    <button type="button" class="btn btn-sm btn-muted btn-icon ma-copy" data-copy="{{ $app->slug }}" title="Copy slug" aria-label="Copy slug {{ $app->slug }}">
                                        {!! $copyIcon !!}
                                    </button>
                                </span>
                            </td>
                            <td>
                                <form method="POST" action="{{ route('admin.miniapps.apps.toggle', $app) }}" class="ma-status">
                                    @csrf
                                    @method('PATCH')
                                    <label class="switch" title="{{ $app->is_active ? 'Hide from members' : 'Show to members' }}">
                                        <input type="checkbox" @checked($app->is_active) onchange="this.form.submit()" aria-label="{{ $app->is_active ? 'Hide' : 'Show' }} {{ $app->name }} in the launcher">
                                        <span class="switch-track" aria-hidden="true"></span>
                                    </label>
                                    <span class="ma-status-label">{{ $app->is_active ? 'Live' : 'Hidden' }}</span>
                                    <noscript><button class="btn btn-sm" type="submit">Save</button></noscript>
                                </form>
                            </td>
                            <td>
                                <div class="row-actions">
                                    <a class="btn btn-sm btn-muted" href="{{ route('admin.miniapps.releases', ['slug' => $app->slug]) }}">Releases</a>
                                    <a class="btn btn-sm btn-muted" href="{{ route('admin.miniapps.apps', ['edit' => $app->id]) }}#app-form">Edit</a>
                                    <form method="POST" action="{{ route('admin.miniapps.apps.destroy', $app) }}" onsubmit="return confirm('Delete this mini app from the registry?');">
                                        @csrf
                                        @method('DELETE')
                                        <button class="btn btn-sm btn-danger" type="submit">Delete</button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5">
                                <div class="empty-rich">
                                    @if ($search !== '' || $state !== 'all')
                                        <strong>No mini apps match these filters.</strong>
                                        <span>Try another name or clear the filters.</span>
                                        <a class="btn btn-sm btn-muted" href="{{ route('admin.miniapps.apps') }}">Clear filters</a>
                                    @else
                                        <strong>No mini apps yet.</strong>
                                        <span>Add the first tile members will see in their launcher.</span>
                                        <a class="btn btn-sm btn-primary" href="#app-form">Add a mini app</a>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @endforelse
                    <tr id="ma-search-empty" hidden>
                        <td colspan="5" class="empty">No rows match your search.</td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div class="panel-foot">
            <div class="ma-foot">
                <span><strong id="ma-visible-count">{{ $apps->count() }}</strong> listed</span>
                <span class="ma-foot-hint">Position 1 appears first in the member launcher.</span>
            </div>
        </div>
    </section>

    <script>
        (function () {
            const form = document.getElementById('ma-form');
            if (!form) return;

            const icons = @json($icons);
            const fields = {
                name: form.querySelector('[data-field="name"]'),
                slug: form.querySelector('[data-field="slug"]'),
                description: form.querySelector('[data-field="description"]'),
                icon: form.querySelector('[data-field="icon"]'),
                color: form.querySelector('[data-field="color"]'),
                colorPicker: form.querySelector('[data-field="color-picker"]'),
                active: form.querySelector('[data-field="is_active"]'),
            };

            const previewIcon = document.getElementById('ma-preview-icon');
            const previewName = document.getElementById('ma-preview-name');
            const previewDesc = document.getElementById('ma-preview-desc');
            const previewColor = document.getElementById('ma-preview-color');
            const previewStatus = document.getElementById('ma-preview-status');
            const descCount = document.getElementById('ma-desc-count');
            const slugHint = document.getElementById('ma-slug-hint');
            const iconFallback = document.getElementById('ma-icon-fallback');
            const pickerOptions = Array.from(document.querySelectorAll('.ma-icon-option'));

            const editingTile = document.querySelector('.ma-tile.is-editing');
            const editingTileIcon = editingTile ? editingTile.querySelector('.ma-tile-icon') : null;
            const editingTileName = editingTile ? editingTile.querySelector('.ma-tile-name') : null;

            function normalizeHex(value) {
                value = (value || '').trim();
                if (/^#[0-9a-f]{6}$/i.test(value)) return value;
                if (/^#[0-9a-f]{3}$/i.test(value)) {
                    return '#' + value[1] + value[1] + value[2] + value[2] + value[3] + value[3];
                }
                return null;
            }

            function tint(hex, alpha) {
                const n = parseInt(hex.slice(1), 16);
                return 'rgba(' + ((n >> 16) & 255) + ', ' + ((n >> 8) & 255) + ', ' + (n & 255) + ', ' + alpha + ')';
            }

            function paintIcon(element, hex) {
                if (!element) return;
                element.style.background = tint(hex, 0.14);
                element.style.color = hex;
            }

            function renderIcon() {
                const key = (fields.icon.value || '').trim();
                const svg = icons[key] || icons.apps || '';

                previewIcon.innerHTML = svg;
                if (editingTileIcon) editingTileIcon.innerHTML = svg;
                if (iconFallback) iconFallback.hidden = key === '' || !!icons[key];

                pickerOptions.forEach(function (button) {
                    const selected = button.dataset.icon === key;
                    button.classList.toggle('is-selected', selected);
                    button.setAttribute('aria-pressed', selected ? 'true' : 'false');
                });
            }

            function renderColor() {
                const hex = normalizeHex(fields.color.value) || '#3390EC';

                paintIcon(previewIcon, hex);
                paintIcon(editingTileIcon, hex);
                previewColor.textContent = fields.color.value.trim() || '#3390EC';

                document.querySelectorAll('.ma-swatch').forEach(function (swatch) {
                    swatch.classList.toggle('is-selected', swatch.dataset.color.toLowerCase() === hex.toLowerCase());
                });
            }

            function renderText() {
                const name = fields.name.value.trim();
                const description = fields.description.value.trim();

                previewName.textContent = name || 'New mini app';
                previewDesc.textContent = description || 'Short description shown under the tile name.';
                if (editingTileName) editingTileName.textContent = name || 'Untitled';
                descCount.textContent = fields.description.value.length + ' / 300';
            }

            function renderStatus() {
                const active = fields.active.checked;

                previewStatus.textContent = active ? 'Live in launcher' : 'Hidden';
                previewStatus.classList.toggle('is-green', active);
                previewStatus.classList.toggle('is-gray', !active);
                if (editingTile) editingTile.classList.toggle('is-hidden', !active);
            }

            function slugify(value) {
                return value.toLowerCase().normalize('NFKD')
                    .replace(/[\u0300-\u036f]/g, '')
                    .replace(/[^a-z0-9]+/g, '-')
                    .replace(/^-+|-+$/g, '')
                    .slice(0, 80);
            }

            function renderSlugHint() {
                if (!slugHint) return;
                const slug = fields.slug.value.trim();

                if (slug !== '') {
                    slugHint.textContent = 'Used as the API key: ' + slug;
                    return;
                }

                const auto = slugify(fields.name.value);
                slugHint.textContent = auto ? 'Auto-generated: ' + auto : 'Leave blank to generate from the name.';
            }

            fields.name.addEventListener('input', function () {
                renderText();
                renderSlugHint();
            });
            fields.slug.addEventListener('input', renderSlugHint);
            fields.description.addEventListener('input', renderText);
            fields.icon.addEventListener('input', renderIcon);
            fields.active.addEventListener('change', renderStatus);

            fields.color.addEventListener('input', function () {
                const hex = normalizeHex(fields.color.value);
                if (hex) fields.colorPicker.value = hex;
                renderColor();
            });

            fields.colorPicker.addEventListener('input', function () {
                fields.color.value = fields.colorPicker.value.toUpperCase();
                renderColor();
            });

            pickerOptions.forEach(function (button) {
                button.addEventListener('click', function () {
                    fields.icon.value = button.dataset.icon;
                    renderIcon();
                });
            });

            document.querySelectorAll('.ma-swatch').forEach(function (swatch) {
                swatch.addEventListener('click', function () {
                    fields.color.value = swatch.dataset.color;
                    fields.colorPicker.value = swatch.dataset.color;
                    renderColor();
                });
            });

            renderText();
            renderIcon();
            renderColor();
            renderStatus();
            renderSlugHint();

            // Live row filter on top of the server-side search.
            const search = document.getElementById('ma-search');
            const rows = Array.from(document.querySelectorAll('#ma-table tbody tr[data-search]'));
            const visibleCount = document.getElementById('ma-visible-count');
            const noMatchRow = document.getElementById('ma-search-empty');

            function filterRows() {
                const query = search.value.trim().toLowerCase();
                let shown = 0;

                rows.forEach(function (row) {
                    const match = query === '' || row.dataset.search.indexOf(query) !== -1;
                    row.hidden = !match;
                    if (match) shown += 1;
                });

                if (noMatchRow) noMatchRow.hidden = shown > 0 || rows.length === 0;
                if (visibleCount) visibleCount.textContent = shown;
            }

            if (search) search.addEventListener('input', filterRows);

            // Copy slug helper with a non-secure-context fallback.
            function copyText(value) {
                if (navigator.clipboard && window.isSecureContext) {
                    return navigator.clipboard.writeText(value).then(function () { return true; }, function () { return false; });
                }

                const area = document.createElement('textarea');
                area.value = value;
                area.setAttribute('readonly', '');
                area.style.position = 'fixed';
                area.style.opacity = '0';
                document.body.appendChild(area);
                area.select();

                let copied = false;
                try {
                    copied = document.execCommand('copy');
                } catch (error) {
                    copied = false;
                } finally {
                    area.remove();
                }

                return Promise.resolve(copied);
            }

            document.querySelectorAll('.ma-copy').forEach(function (button) {
                button.addEventListener('click', function () {
                    copyText(button.dataset.copy).then(function (copied) {
                        if (!copied) return;
                        const original = button.innerHTML;
                        button.classList.add('is-done');
                        button.innerHTML = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m5 12 5 5L20 7"/></svg>';
                        setTimeout(function () {
                            button.innerHTML = original;
                            button.classList.remove('is-done');
                        }, 1400);
                    });
                });
            });
        })();
    </script>
@endsection
