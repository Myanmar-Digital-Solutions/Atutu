@extends('admin.layouts.app')

@section('title', 'Mini app releases')
@section('heading', 'Mini apps')
@section('subheading', 'Bundles members download, and who is being offered each one')

@section('content')
    @include('admin.miniapps.partials.tabs')

    <div class="stat-grid">
        <div class="stat">
            <span class="stat-label">Releases</span>
            <span class="stat-value">{{ number_format($stats['releases']) }}</span>
            <span class="stat-hint">{{ number_format($stats['slugs']) }} mini app(s) shipped</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Live</span>
            <span class="stat-value">{{ number_format($stats['published']) }}</span>
            <span class="stat-hint">Offered to members now</span>
        </div>
        <div class="stat is-gray">
            <span class="stat-label">Drafts</span>
            <span class="stat-value">{{ number_format($stats['drafts']) }}</span>
            <span class="stat-hint">Packed, never offered</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Devices reporting</span>
            <span class="stat-value">{{ number_format($stats['members']) }}</span>
            <span class="stat-hint">Install reports received</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Failed installs</span>
            <span class="stat-value">{{ number_format($stats['failures']) }}</span>
            <span class="stat-hint">Refused or unverifiable</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Awaiting a bundle</span>
            <span class="stat-value">{{ number_format($awaiting->count()) }}</span>
            <span class="stat-hint">Downloadable, never packed</span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <div class="panel-heading">
                <h2 class="panel-title">Releases</h2>
                <span class="badge is-gray">{{ number_format($rows->count()) }}</span>
            </div>
            <form class="filters" method="GET" action="{{ route('admin.miniapps.releases') }}">
                <input class="input" type="search" name="q" value="{{ $search }}" placeholder="Slug, version or note">
                <select class="select" name="slug" onchange="this.form.submit()">
                    <option value="">All mini apps</option>
                    @foreach ($slugs as $option)
                        <option value="{{ $option }}" @selected($slug === $option)>{{ $option }}</option>
                    @endforeach
                </select>
                <select class="select" name="state" onchange="this.form.submit()">
                    <option value="all" @selected($state === 'all')>Any status</option>
                    <option value="published" @selected($state === 'published')>Live</option>
                    <option value="draft" @selected($state === 'draft')>Draft</option>
                    <option value="retired" @selected($state === 'retired')>Retired</option>
                </select>
                <select class="select" name="channel" onchange="this.form.submit()">
                    @foreach (\App\Modules\MiniApps\Models\MiniAppRelease::CHANNELS as $option)
                        <option value="{{ $option }}" @selected($channel === $option)>{{ ucfirst($option) }} audience</option>
                    @endforeach
                </select>
                <input class="input" type="text" name="host" value="{{ $host }}" placeholder="Host build" size="8" title="Which app build the offered column is computed for">
                <button class="btn" type="submit">Filter</button>
                @if ($search !== '' || $slug !== '' || $state !== 'all' || $channel !== 'stable' || request()->filled('host'))
                    <a class="btn btn-muted" href="{{ route('admin.miniapps.releases') }}">Reset</a>
                @endif
            </form>
        </div>

        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Bundle</th>
                        <th>Tier</th>
                        <th>Size</th>
                        <th>Audience</th>
                        <th>Integrity</th>
                        <th>Installs</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($rows as $row)
                        @php $release = $row['release']; @endphp
                        <tr>
                            <td>
                                <div class="cell-main">
                                    <a href="{{ route('admin.miniapps.releases', ['slug' => $release->slug]) }}">{{ $release->slug }}</a>
                                    <span class="mono">{{ $release->version }}</span>
                                    @if ($row['offered'])
                                        <span class="badge is-blue tiny">Offered to you</span>
                                    @endif
                                </div>
                                <div class="cell-sub">
                                    {{ $release->notes ?: ($release->published_at ? 'Published '.$release->published_at->format('M j, Y H:i') : 'Never published') }}
                                    @if (! $row['registered'])
                                        <span class="badge is-red tiny">No manifest</span>
                                    @endif
                                </div>
                            </td>
                            <td>
                                <div class="cell-main">
                                    @if ($release->tier === \App\Modules\MiniApps\Support\Bundle\BundleTier::WEB)
                                        <span class="badge is-violet tiny">WebView</span>
                                    @elseif ($release->tier === \App\Modules\MiniApps\Support\Bundle\BundleTier::SDUI)
                                        <span class="badge is-blue tiny">SDUI</span>
                                    @else
                                        <span class="badge is-gray tiny">Compiled</span>
                                    @endif
                                </div>
                                <div class="cell-sub mono">{{ $row['entry'] ?: 'no entry' }} · {{ $row['links'] }} link(s)</div>
                            </td>
                            <td class="num">
                                @if ($row['remote'])
                                    {{ number_format($release->artifact_bytes / 1024, 1) }} KB
                                    <div class="cell-sub mono">{{ number_format((int) $release->artifact_bytes) }} B</div>
                                @else
                                    <span class="cell-sub">in the binary</span>
                                @endif
                            </td>
                            <td>
                                <form class="inline-form" method="POST" action="{{ route('admin.miniapps.releases.channel', $release) }}">
                                    @csrf
                                    @method('PATCH')
                                    <select class="select" name="channel" onchange="this.form.submit()" title="Which members this release is offered in">
                                        @foreach (\App\Modules\MiniApps\Models\MiniAppRelease::CHANNELS as $option)
                                            <option value="{{ $option }}" @selected($release->channel === $option)>{{ $option }}</option>
                                        @endforeach
                                    </select>
                                </form>
                                <form class="inline-form" method="POST" action="{{ route('admin.miniapps.releases.rollout', $release) }}">
                                    @csrf
                                    @method('PATCH')
                                    <input class="input" type="number" name="percent" min="0" max="100" step="5" value="{{ (int) $release->rollout_percent }}" style="width:64px" aria-label="Rollout percent">
                                    <button class="btn btn-sm btn-muted" type="submit">Set</button>
                                </form>
                                <div class="cell-sub">
                                    @if ($release->min_host_version)
                                        needs host ≥ {{ $release->min_host_version }}
                                    @else
                                        any host build
                                    @endif
                                </div>
                            </td>
                            <td>
                                <div class="chips" style="padding:0">
                                    @if (! $row['remote'])
                                        <span class="badge is-gray tiny">Nothing to download</span>
                                    @else
                                        <span class="badge {{ $row['artifact'] ? 'is-green' : 'is-red' }} tiny">{{ $row['artifact'] ? 'Artifact ok' : 'Artifact missing' }}</span>
                                    @endif
                                    @if ($release->signature)
                                        <span class="badge {{ $row['pinned'] ? 'is-green' : 'is-amber' }} tiny" title="Key the phone verifies with">{{ $release->signing_key_id }}{{ $row['pinned'] ? ' pinned' : ' not pinned' }}</span>
                                    @else
                                        <span class="badge is-red tiny">Unsigned</span>
                                    @endif
                                </div>
                                <div class="cell-sub mono">{{ substr((string) $release->sha256, 0, 16) }}…</div>
                            </td>
                            <td class="num">
                                {{ number_format($row['members']) }}
                                @if ($row['failures'] > 0)
                                    <div><span class="badge is-red tiny">{{ number_format($row['failures']) }} failed</span></div>
                                @endif
                            </td>
                            <td>
                                <div class="row-actions">
                                    @if ($release->status === \App\Modules\MiniApps\Models\MiniAppRelease::STATUS_PUBLISHED)
                                        <form method="POST" action="{{ route('admin.miniapps.releases.retire', $release) }}" onsubmit="return confirm('Stop offering {{ $release->slug }} {{ $release->version }}? Phones that installed it keep it.');">
                                            @csrf
                                            @method('PATCH')
                                            <button class="btn btn-sm btn-danger" type="submit">Pull</button>
                                        </form>
                                    @else
                                        <form method="POST" action="{{ route('admin.miniapps.releases.publish', $release) }}">
                                            @csrf
                                            @method('PATCH')
                                            <button class="btn btn-sm" type="submit" title="Refused unless the bytes, hash and signature still match">Ship</button>
                                        </form>
                                    @endif
                                    <form method="POST" action="{{ route('admin.miniapps.releases.verify', $release) }}">
                                        @csrf
                                        <button class="btn btn-sm btn-muted" type="submit" title="Re-read the artifact and check the signature">Verify</button>
                                    </form>
                                    <span class="badge {{ $release->status === 'published' ? ($release->rollout_percent >= 100 ? 'is-green' : 'is-amber') : ($release->status === 'retired' ? 'is-red' : 'is-gray') }}">
                                        {{ $release->status === 'published' ? 'Live '.$release->rollout_percent.'%' : ucfirst($release->status) }}
                                    </span>
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="empty">No releases match this filter.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    @if ($awaiting->isNotEmpty())
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Downloadable, never packed</h2>
                <a class="btn btn-sm" href="{{ route('admin.miniapps.apps') }}">Mini app registry</a>
            </div>
            <div class="chips">
                @foreach ($awaiting as $app)
                    <span class="chip">
                        <span class="avatar">{{ strtoupper(substr($app['slug'], 0, 1)) }}</span>
                        {{ $app['name'] }}
                        <span class="mono">{{ $app['slug'] }}</span>
                        <span class="badge is-gray tiny">{{ $app['tier'] }}</span>
                    </span>
                @endforeach
            </div>
            <div class="panel-body">
                <p class="cell-sub">
                    These manifests ask the kernel to fetch them, so their tiles will keep offering a
                    download until a bundle is packed for them.
                </p>
            </div>
        </section>
    @endif

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Shipping a bundle</h2>
            <span class="badge {{ $signer->keyId() ? 'is-green' : 'is-amber' }}">
                {{ $signer->keyId() ? 'Signing with '.$signer->keyId() : 'No signing seed configured' }}
            </span>
        </div>
        <div class="panel-body">
            <p class="cell-sub">
                A release is packed, hashed and signed once; a fix is a new version rather than an edit,
                because the signature covers the bytes. Packed bundles land here as drafts
                (<span class="mono">php artisan mini-app:release &lt;slug&gt; &lt;directory&gt;</span>, or with
                <span class="mono">--publish</span>), and the levers above decide who is offered them.
            </p>
            <p class="cell-sub">
                @if (count($trusted) > 0)
                    The app binary verifies with {{ implode(', ', $trusted) }}.
                @else
                    No bundle key is pinned server-side, so no release can pass a phone's verification.
                @endif
                Pulling a release strands nobody: a member keeps the bundle already installed and simply
                stops being offered the file.
            </p>
        </div>
    </section>
@endsection
