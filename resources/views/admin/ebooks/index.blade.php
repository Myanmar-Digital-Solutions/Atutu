@extends('admin.layouts.app')

@section('title', 'eBooks desk')
@section('heading', 'eBooks desk')
@section('subheading', 'Borrowing rates, the Friday shelf, serial runs, files on disk and the paper copy')

@section('content')
    @if (session('error'))
        <div class="flash is-error" role="alert">{{ session('error') }}</div>
    @endif

    <div class="stat-grid">
        <div class="stat">
            <span class="stat-label">E-book titles</span>
            <span class="stat-value">{{ number_format($stats['titles']) }}</span>
            <span class="stat-hint">{{ number_format($stats['titles_live']) }} listed · {{ number_format($stats['authors']) }} bylines</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Open loans</span>
            <span class="stat-value">{{ number_format($stats['rentals_open']) }}</span>
            <span class="stat-hint"><a href="{{ route('admin.ebooks.rentals', ['state' => 'open']) }}">Borrowing ledger</a></span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Due to be billed</span>
            <span class="stat-value">{{ number_format($stats['rentals_due']) }}</span>
            <span class="stat-hint">{{ number_format($stats['rentals_overdue']) }} past their end date</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Collected today</span>
            <span class="stat-value">{{ number_format($stats['billed_today']) }}</span>
            <span class="stat-hint">{{ number_format($stats['plans_active']) }} borrowing plans on sale</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">{{ \App\Modules\EBooks\Models\EBookPromotion::freeDayLabel() }} shelf</span>
            <span class="stat-value">{{ number_format($freeDay['on_today']) }}</span>
            <span class="stat-hint">{{ $freeDay['enabled'] ? 'Free-day switch is on' : 'Free-day switch is off' }}</span>
        </div>
        <div class="stat is-gray">
            <span class="stat-label">Serials running</span>
            <span class="stat-value">{{ number_format($stats['series_active']) }}</span>
            <span class="stat-hint"><a href="{{ route('admin.ebooks.series') }}">{{ number_format($stats['episodes_scheduled']) }} scheduled · {{ number_format($stats['episodes_draft']) }} draft</a></span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Audio library</span>
            <span class="stat-value">{{ number_format($stats['audio_hours']) }}h</span>
            <span class="stat-hint">{{ number_format($stats['stored_mb']) }} MB stored</span>
        </div>
        <div class="stat is-green">
            <span class="stat-label">Paper copies</span>
            <span class="stat-value">{{ number_format($stats['print_ready']) }}</span>
            <span class="stat-hint"><a href="{{ route('admin.ebooks.print') }}">Wun Zinn to Home links</a></span>
        </div>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">What this desk runs</h2>
            <span class="badge is-gray">Prices and stock stay in Shop</span>
        </div>
        <div class="panel-body">
            <div class="profile-actions">
                <a class="btn btn-sm" href="{{ route('admin.ebooks.plans') }}">Borrowing plans</a>
                <a class="btn btn-sm btn-muted" href="{{ route('admin.ebooks.rentals') }}>Loans</a>
                <a class="btn btn-sm btn-muted" href="{{ route('admin.ebooks.promotions') }}">Friday shelf</a>
                <a class="btn btn-sm btn-muted" href="{{ route('admin.ebooks.series') }}">Serials &amp; magazines</a>
                <a class="btn btn-sm btn-muted" href="{{ route('admin.ebooks.files') }}">Files</a>
                <a class="btn btn-sm btn-muted" href="{{ route('admin.ebooks.print') }}">Paper copies</a>
                <a class="btn btn-sm btn-muted" href="{{ route('admin.shop.ebooks.index') }}">Catalogue in Shop</a>
                <a class="btn btn-sm btn-muted" href="{{ url('/web/?mini=books-home') }}" target="_blank" rel="noopener">Members' Books tile</a>
            </div>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Loans the cycle owes a decision on</h2>
            <a class="btn btn-sm btn-muted" href="{{ route('admin.ebooks.rentals', ['state' => 'due']) }}">Open the ledger</a>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Title</th>
                        <th>Member</th>
                        <th>Plan</th>
                        <th class="num">Days billed</th>
                        <th class="num">Billed</th>
                        <th>Ends</th>
                        <th>Next bill</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($dueRentals as $rental)
                        <tr>
                            <td>
                                <div class="cell-main">
                                    <a href="{{ route('admin.shop.products.show', $rental->product_id) }}">{{ $rental->product?->name ?: 'Title #'.$rental->product_id }}</a>
                                </div>
                                <div class="cell-sub">{{ $rental->product?->author_name ?: '—' }}</div>
                            </td>
                            <td>
                                <div class="cell-main">{{ $rental->user?->name ?: 'Member #'.$rental->user_id }}</div>
                                <div class="cell-sub">{{ $rental->user?->username ? '@'.$rental->user->username : ($rental->user?->phone ?: '—') }}</div>
                            </td>
                            <td><span class="badge is-gray">{{ $rental->plan?->name ?: 'Default rate' }}</span></td>
                            <td class="num">{{ number_format($rental->days_billed) }}</td>
                            <td class="num">{{ number_format($rental->amount_billed) }}</td>
                            <td class="cell-sub">{{ $rental->ends_at?->format('Y-m-d H:i') ?: '—' }}</td>
                            <td class="cell-sub">
                                {{ $rental->next_bill_at?->format('Y-m-d') ?: '—' }}
                                @if ($rental->next_bill_at?->isPast())
                                    <span class="badge is-amber tiny">now due</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" class="empty">Nothing is overdue and nothing is due. The scheduler has the rest.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Chapters waiting to publish</h2>
            <a class="btn btn-sm btn-muted" href="{{ route('admin.ebooks.series') }}">Serial desk</a>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Run</th>
                        <th class="num">Chapter</th>
                        <th>Title</th>
                        <th>Cadence</th>
                        <th>Scheduled for</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($upcoming as $episode)
                        <tr>
                            <td class="cell-main">
                                <a href="{{ route('admin.ebooks.series.show', $episode->series_id) }}">{{ $episode->series?->product?->name ?: 'Run #'.$episode->series_id }}</a>
                            </td>
                            <td class="num">{{ number_format($episode->number) }}</td>
                            <td>
                                <div class="cell-main">{{ $episode->title }}</div>
                                <div class="cell-sub">{{ $episode->title_my ?: '—' }}</div>
                            </td>
                            <td><span class="badge is-gray">{{ $episode->series?->cadence ?: 'irregular' }}</span></td>
                            <td class="cell-sub">{{ $episode->published_at?->format('Y-m-d H:i') ?: 'no date set' }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="empty">No chapter is queued. Schedule the next one on its run.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Files behind the titles</h2>
            <a class="btn btn-sm btn-muted" href="{{ route('admin.ebooks.files') }}">Attach a file</a>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Artefact</th>
                        <th class="num">Rows</th>
                        <th class="num">Stored</th>
                        <th>Notes</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach (\App\Modules\EBooks\Models\EBookFile::KINDS as $kind)
                        @php($row = $files->get($kind))
                        <tr>
                            <td><span class="badge is-gray">{{ ucfirst($kind) }}</span></td>
                            <td class="num">{{ number_format((int) ($row->aggregate ?? 0)) }}</td>
                            <td class="num">{{ number_format((int) round(((int) ($row->total_kb ?? 0)) / 1024)) }} MB</td>
                            <td class="cell-sub">
                                {{ match ($kind) {
                                    'pdf' => 'Opens inside the Atutu reader.',
                                    'epub' => 'Handed to the reader app; reflowable pages.',
                                    'audio' => 'Counts against the ten-title offline audio quota.',
                                    default => 'The free sample pages a shopper sees first.',
                                } }}
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>
@endsection
