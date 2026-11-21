@extends('admin.layouts.app')

@section('title', 'Moment settings')
@section('heading', 'Moments')
@section('subheading', 'Friends-only posts, audiences and moderation')

@section('content')
    @include('admin.moments.partials.tabs')

    <div class="stat-grid">
        <div class="stat is-green">
            <span class="stat-label">Active posts</span>
            <span class="stat-value">{{ number_format($stats['active']) }}</span>
            <span class="stat-hint">Visible to their audiences</span>
        </div>
        <div class="stat is-red">
            <span class="stat-label">Removed posts</span>
            <span class="stat-value">{{ number_format($stats['removed']) }}</span>
            <span class="stat-hint">In the moderation trash</span>
        </div>
        <div class="stat is-amber">
            <span class="stat-label">Past grace period</span>
            <span class="stat-value">{{ number_format($stats['awaiting_purge']) }}</span>
            <span class="stat-hint">Removed over 30 days ago</span>
        </div>
        <div class="stat is-blue">
            <span class="stat-label">Media files</span>
            <span class="stat-value">{{ number_format($stats['media']) }}</span>
            <span class="stat-hint">Attachments on disk</span>
        </div>
    </div>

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
                        <td class="cell-main">Post body length</td>
                        <td>{{ number_format($limits['body_max']) }} characters</td>
                        <td class="mono cell-sub">ATUTU_MOMENT_BODY_MAX</td>
                    </tr>
                    <tr>
                        <td class="cell-main">Comment length</td>
                        <td>{{ number_format($limits['comment_max']) }} characters</td>
                        <td class="mono cell-sub">ATUTU_MOMENT_COMMENT_MAX</td>
                    </tr>
                    <tr>
                        <td class="cell-main">Images per post</td>
                        <td>{{ number_format($limits['max_images']) }} images</td>
                        <td class="mono cell-sub">ATUTU_MOMENT_MAX_IMAGES</td>
                    </tr>
                    <tr>
                        <td class="cell-main">Audience list size</td>
                        <td>{{ number_format($limits['max_audience']) }} friends</td>
                        <td class="mono cell-sub">ATUTU_MOMENT_MAX_AUDIENCE</td>
                    </tr>
                    <tr>
                        <td class="cell-main">Reminders per post</td>
                        <td>{{ number_format($limits['max_reminders']) }} friends</td>
                        <td class="mono cell-sub">ATUTU_MOMENT_MAX_REMINDERS</td>
                    </tr>
                    <tr>
                        <td class="cell-main">Media file size</td>
                        <td>{{ number_format($limits['media_max_kb'] / 1024, 1) }} MB ({{ number_format($limits['media_max_kb']) }} KB)</td>
                        <td class="mono cell-sub">ATUTU_MOMENT_MEDIA_MAX_KB</td>
                    </tr>
                    <tr>
                        <td class="cell-main">Media disk</td>
                        <td><span class="mono">{{ $limits['media_disk'] }}</span></td>
                        <td class="mono cell-sub">ATUTU_MOMENT_MEDIA_DISK</td>
                    </tr>
                    <tr>
                        <td class="cell-main">Signed media URL lifetime</td>
                        <td>{{ number_format($limits['media_url_ttl'] / 3600, 1) }} hours</td>
                        <td class="mono cell-sub">ATUTU_MOMENT_MEDIA_URL_TTL</td>
                    </tr>
                    <tr>
                        <td class="cell-main">Feed page size</td>
                        <td>{{ number_format($limits['feed_limit']) }} posts</td>
                        <td class="mono cell-sub">config/atutu.php</td>
                    </tr>
                </tbody>
            </table>
        </div>
    </section>

    <section class="panel">
        <div class="panel-head">
            <div>
                <h2 class="panel-title">Moderation workflow</h2>
                <p class="cell-sub" style="margin:6px 0 0;">Removed posts stay recoverable until the purge command runs.</p>
            </div>
            <a class="btn btn-sm" href="{{ route('admin.moments.reports') }}">Review reports</a>
        </div>
        <div class="panel-body">
            <div class="form-grid">
                <div class="field">
                    <label>Soft delete grace period</label>
                    <div class="detail-value">30 days</div>
                    <span class="help">Removed posts and their media are permanently deleted after this window.</span>
                </div>
                <div class="field">
                    <label>Purge command</label>
                    <div class="mono">php artisan moments:purge-deleted</div>
                    <span class="help">Runs on schedule and accepts <span class="mono">--grace-days</span> to override the default.</span>
                </div>
                <div class="field">
                    <label>Restore window</label>
                    <div class="detail-value" style="font-size: 14px;">Removed posts can be restored from the Posts tab until they are purged.</div>
                    <span class="help">Restoring keeps the original audience, likes and comments.</span>
                </div>
            </div>
        </div>
    </section>
@endsection
