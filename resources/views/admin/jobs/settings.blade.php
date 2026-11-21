@extends('admin.layouts.app')

@section('title', 'Job settings')
@section('heading', 'Jobs')
@section('subheading', 'Posting fees, lifetime defaults and platform limits')

@section('content')
    @include('admin.jobs.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-green">
            <span class="stat-label">Active postings</span>
            <span class="stat-value">{{ number_format($stats['active']) }}</span>
            <span class="stat-hint">Currently marked active</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Expiring this week</span>
            <span class="stat-value">{{ number_format($stats['expiring']) }}</span>
            <span class="stat-hint">Deadline within 7 days</span>
        </div>
        <div class="stat is-violet">
            <span class="stat-label">Fees collected</span>
            <span class="stat-value">{{ number_format($stats['fees']) }}</span>
            <span class="stat-hint">{{ \App\Modules\Wallet\Support\Money::label($limits['currency']) }} across all postings</span>
        </div>
        <div class="stat">
            <span class="stat-label">Saved jobs</span>
            <span class="stat-value">{{ number_format($stats['saved']) }}</span>
            <span class="stat-hint">Bookmarks across all job seekers</span>
        </div>
        <div class="stat">
            <span class="stat-label">Active alerts</span>
            <span class="stat-value">{{ number_format($stats['alerts']) }}</span>
            <span class="stat-hint">Enabled category/keyword alerts</span>
        </div>
    </div>

    <form method="POST" action="{{ route('admin.jobs.settings.update') }}">
        @csrf
        @method('PUT')

        @if ($errors->any())
            <div class="error-box" style="margin-bottom:14px;">
                Please fix the highlighted fields and try again. {{ $errors->first() }}
            </div>
        @endif

        <section class="panel">
            <div class="panel-head">
                <div>
                    <h2 class="panel-title">Posting rules</h2>
                    <p class="cell-sub" style="margin:6px 0 0;">
                        Employers pay the fee from their Atutu wallet when they publish a posting.
                        Saved values override the environment defaults on the next request.
                    </p>
                </div>
            </div>
            <div class="panel-body">
                <div class="form-grid">
                    <div class="field">
                        <label for="posting_fee">Posting fee ({{ \App\Modules\Wallet\Support\Money::label($limits['currency']) }})</label>
                        <input class="input" id="posting_fee" type="number" name="posting_fee" min="0" max="10000000" step="1" value="{{ old('posting_fee', $values['posting_fee']) }}" required>
                        <span class="help">Charged once per post and non-refundable.</span>
                    </div>
                    <div class="field">
                        <label for="posting_days">Default posting lifetime (days)</label>
                        <input class="input" id="posting_days" type="number" name="posting_days" min="1" max="365" step="1" value="{{ old('posting_days', $values['posting_days']) }}" required>
                        <span class="help">Used when a posting is published and when an expired one is reopened.</span>
                    </div>
                    <div class="field">
                        <label for="renew_fee">Renewal fee ({{ \App\Modules\Wallet\Support\Money::label($limits['currency']) }})</label>
                        <input class="input" id="renew_fee" type="number" name="renew_fee" min="0" max="10000000" step="1" value="{{ old('renew_fee', $values['renew_fee']) }}" required>
                        <span class="help">Charged when an employer extends a posting and gets another full lifetime.</span>
                    </div>
                    <div class="field">
                        <label for="featured_fee">Featured boost fee ({{ \App\Modules\Wallet\Support\Money::label($limits['currency']) }})</label>
                        <input class="input" id="featured_fee" type="number" name="featured_fee" min="0" max="10000000" step="1" value="{{ old('featured_fee', $values['featured_fee']) }}" required>
                        <span class="help">Charged to pin a posting to the top of browse and search results.</span>
                    </div>
                    <div class="field">
                        <label for="featured_days">Featured boost duration (days)</label>
                        <input class="input" id="featured_days" type="number" name="featured_days" min="1" max="90" step="1" value="{{ old('featured_days', $values['featured_days']) }}" required>
                        <span class="help">How long a paid feature lasts before the posting returns to normal ranking.</span>
                    </div>
                    <div class="field">
                        <label for="expiry_reminder_days">Expiry reminder lead time (days)</label>
                        <input class="input" id="expiry_reminder_days" type="number" name="expiry_reminder_days" min="1" max="30" step="1" value="{{ old('expiry_reminder_days', $values['expiry_reminder_days']) }}" required>
                        <span class="help">Employers are notified this many days before a posting expires.</span>
                    </div>
                </div>

                <div class="settings-actions">
                    <button type="submit" class="btn btn-primary">Save changes</button>
                    <span class="settings-meta">Saved settings override environment defaults and take effect on the next request.</span>
                </div>
            </div>
        </section>
    </form>

    <section class="panel">
        <div class="panel-head">
            <div>
                <h2 class="panel-title">Platform limits</h2>
                <p class="cell-sub" style="margin:6px 0 0;">These values are controlled by the deployment environment.</p>
            </div>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Setting</th>
                        <th>Value</th>
                        <th>Environment variable</th>
                    </tr>
                </thead>
                <tbody>
                    <tr>
                        <td class="cell-main">Currency</td>
                        <td>{{ \App\Modules\Wallet\Support\Money::label($limits['currency']) }}</td>
                        <td class="mono cell-sub">ATUTU_CURRENCY</td>
                    </tr>
                    <tr>
                        <td class="cell-main">Maximum posting lifetime</td>
                        <td>{{ number_format($limits['max_posting_days']) }} days</td>
                        <td class="mono cell-sub">ATUTU_JOB_MAX_POSTING_DAYS</td>
                    </tr>
                    <tr>
                        <td class="cell-main">App list page size</td>
                        <td>{{ number_format($limits['list_limit']) }} postings</td>
                        <td class="mono cell-sub">ATUTU_JOB_LIST_LIMIT</td>
                    </tr>
                    <tr>
                        <td class="cell-main">Alert fan-out cap</td>
                        <td>{{ number_format($limits['alert_limit']) }} recipients per posting</td>
                        <td class="mono cell-sub">ATUTU_JOB_ALERT_LIMIT</td>
                    </tr>
                </tbody>
            </table>
        </div>
    </section>
@endsection
