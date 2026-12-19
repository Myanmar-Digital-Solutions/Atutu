@extends('admin.layouts.app')

@php
    $bytes = fn (?int $value): string => \App\Modules\Cloud\Support\CloudBytes::format($value);
    $money = fn (?int $value): string => \App\Modules\Wallet\Support\Money::format((int) $value, $quota->currency());
@endphp

@section('title', 'Cloud storage configuration')
@section('heading', 'Cloud storage')
@section('subheading', 'The numbers the app is using right now, and where each one is changed')

@section('content')
    @include('admin.cloud.partials.tabs')

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Edit these values</h2>
            <a class="btn btn-primary" href="{{ route('admin.settings.show', 'cloud') }}">Settings › Cloud Storage</a>
        </div>
        <div class="panel-body">
            <p class="help">
                This page is a readout, not a form. Every value below is what the running app is using this second —
                environment default unless a value was saved in Settings, which overrides it without a restart.
            </p>
        </div>
    </section>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Price and allowance</h2>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <tbody>
                        <tr>
                            <th>Product enabled</th>
                            <td>{{ $config['enabled'] ? 'yes' : 'no — purchases and uploads are refused' }}</td>
                        </tr>
                        <tr>
                            <th>Free allowance</th>
                            <td>{{ $config['free_gb'] }} GB per member</td>
                        </tr>
                        <tr>
                            <th>Per gigabyte</th>
                            <td>{{ $money($config['rate']) }} a month</td>
                        </tr>
                        <tr>
                            <th>Yearly discount</th>
                            <td>{{ $config['yearly_discount_pct'] }}%</td>
                        </tr>
                        <tr>
                            <th>Purchase size</th>
                            <td>{{ $config['min_gb'] }}–{{ $config['max_gb'] }} GB per purchase</td>
                        </tr>
                        <tr>
                            <th>Storage disk</th>
                            <td class="mono">{{ $config['disk'] }}/{{ $config['prefix'] }}/…</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">When a member is over</h2>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <tbody>
                        <tr>
                            <th>Policy</th>
                            <td><span class="badge {{ $config['policy'] === 'trim' ? 'is-red' : ($config['policy'] === 'grace' ? 'is-amber' : 'is-blue') }}">{{ $config['policy'] }}</span></td>
                        </tr>
                        <tr>
                            <th>Grace before trimming</th>
                            <td>{{ $config['grace_days'] }} days</td>
                        </tr>
                        <tr>
                            <th>Trim order</th>
                            <td>{{ $config['trim_order'] }}</td>
                        </tr>
                        <tr>
                            <th>Favourites protected</th>
                            <td>{{ $config['protect_favorites'] ? 'yes — never trimmed' : 'no — a favourite can be trimmed' }}</td>
                        </tr>
                        <tr>
                            <th>Trash window</th>
                            <td>{{ $config['trash_days'] }} days, still charged</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>
    </div>

    <div class="grid-2">
        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">What counts against the allowance</h2>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <tbody>
                        <tr>
                            <th>Locker uploads</th>
                            <td><span class="badge is-green tiny">always counted</span></td>
                        </tr>
                        @foreach (['docscan' => 'DocScan exports', 'grabit' => 'GrabIT deliveries', 'chat' => 'Chat attachments', 'moments' => 'Moments media', 'voice' => 'Voice notes and call recordings'] as $key => $label)
                            <tr>
                                <th>{{ $label }}</th>
                                <td>
                                    <span class="badge {{ ($config['meter'][$key] ?? false) ? 'is-green' : 'is-gray' }} tiny">
                                        {{ ($config['meter'][$key] ?? false) ? 'counted' : 'not counted' }}
                                    </span>
                                </td>
                            </tr>
                        @endforeach
                        <tr>
                            <th>Reading reused for</th>
                            <td>{{ (int) ($config['meter']['cache_ttl'] ?? 0) }} seconds</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <section class="panel">
            <div class="panel-head">
                <h2 class="panel-title">Billing window and request limits</h2>
            </div>
            <div class="table-wrap">
                <table class="table">
                    <tbody>
                        <tr>
                            <th>Monthly / yearly window</th>
                            <td>{{ (int) ($config['billing']['period_days'] ?? 30) }} / {{ (int) ($config['billing']['yearly_period_days'] ?? 365) }} days</td>
                        </tr>
                        <tr>
                            <th>Renew ahead</th>
                            <td>{{ (int) ($config['billing']['renewal_ahead_days'] ?? 3) }} days before expiry</td>
                        </tr>
                        <tr>
                            <th>Renewal grace</th>
                            <td>{{ (int) ($config['billing']['grace_days'] ?? 3) }} days after a failed charge</td>
                        </tr>
                        <tr>
                            <th>Failed charges before the window ends</th>
                            <td>{{ (int) ($config['billing']['max_renewal_failures'] ?? 3) }}</td>
                        </tr>
                        <tr>
                            <th>Auto-renew default</th>
                            <td>{{ ($config['billing']['auto_renew_default'] ?? true) ? 'on' : 'off' }}</td>
                        </tr>
                        <tr>
                            <th>Largest file</th>
                            <td class="mono">{{ $bytes($config['max_file_bytes']) }}</td>
                        </tr>
                        <tr>
                            <th>Most files per member</th>
                            <td>{{ number_format($config['max_files']) }}</td>
                        </tr>
                        <tr>
                            <th>Download link lifetime</th>
                            <td>{{ $config['url_minutes'] }} minutes</td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>
    </div>

    <section class="panel">
        <div class="panel-head">
            <h2 class="panel-title">Scheduled work</h2>
            <span class="help">Nothing here needs a cron entry beyond the platform's usual schedule runner.</span>
        </div>
        <div class="table-wrap">
            <table class="table">
                <thead>
                    <tr>
                        <th>Command</th>
                        <th>Runs</th>
                        <th>What it does</th>
                    </tr>
                </thead>
                <tbody>
                    <tr>
                        <td class="mono">cloud:renew</td>
                        <td>hourly</td>
                        <td>Charges the wallet for a window that reached its renewal date and extends it.</td>
                    </tr>
                    <tr>
                        <td class="mono">cloud:expire</td>
                        <td>hourly</td>
                        <td>Closes windows whose grace ran out, then applies the member's over-quota policy.</td>
                    </tr>
                    <tr>
                        <td class="mono">cloud:remind</td>
                        <td>daily</td>
                        <td>Tells a member their window ends soon, or that they are holding more than they pay for.</td>
                    </tr>
                    <tr>
                        <td class="mono">cloud:enforce</td>
                        <td>hourly</td>
                        <td>Locks, trims and purges for members over allowance, and empties expired trash.</td>
                    </tr>
                    <tr>
                        <td class="mono">cloud:reconcile</td>
                        <td>daily</td>
                        <td>Re-counts every member's bytes from the rows themselves, correcting a cached reading.</td>
                    </tr>
                </tbody>
            </table>
        </div>
    </section>
@endsection
