@php
    $lastTest = $mail['last_test'] ?? null;
    $deliverable = in_array($mail['driver'], ['smtp', 'sendmail'], true);
@endphp

<section class="panel settings-panel">
    <div class="panel-head">
        <div>
            <h2 class="panel-title">Connection check</h2>
            <p class="settings-section-sub">
                Effective values after saved settings override the environment. Save changes before sending a test.
            </p>
        </div>
        <span class="badge {{ $deliverable ? 'is-green' : 'is-amber' }}">{{ strtoupper($mail['driver']) }}</span>
    </div>

    <div class="panel-body">
        @foreach ($mail['warnings'] as $warning)
            <div class="{{ $warning['level'] === 'error' ? 'error-box' : 'notice' }}">{{ $warning['message'] }}</div>
        @endforeach

        <dl class="kv mail-check-kv">
            <dt>Transport</dt>
            <dd>
                {{ $mail['driver'] }}
                @if ($mail['driver'] === 'smtp')
                    · {{ $mail['host'] }}:{{ $mail['port'] }} · {{ $mail['scheme'] }}
                @endif
            </dd>
            <dt>From</dt>
            <dd>
                @if ($mail['from_address'] !== '')
                    {{ $mail['from_address'] }}
                    @if ($mail['from_name'] !== '')
                        ({{ $mail['from_name'] }})
                    @endif
                @else
                    Not set
                @endif
            </dd>
            <dt>Reply-to</dt>
            <dd>{{ $mail['reply_to_address'] !== '' ? $mail['reply_to_address'] : 'Not set' }}</dd>
            <dt>SMTP password</dt>
            <dd>
                @if ($mail['password_set'])
                    <span class="badge is-green tiny">Saved</span>
                @else
                    <span class="badge is-red tiny">Not set</span>
                @endif
            </dd>
        </dl>

        <form method="POST" action="{{ route('admin.settings.mail.test') }}" class="mail-check-form">
            @csrf

            <div class="field field-wide">
                <div class="field-meta">
                    <label class="field-label" for="mail-test-recipient">Send a test email</label>
                </div>
                <input class="input" id="mail-test-recipient" type="email" name="recipient"
                       value="{{ old('recipient', auth()->user()?->email) }}" placeholder="you@example.com" required>
                @error('recipient')
                    <p class="field-error">{{ $message }}</p>
                @enderror
                <p class="field-help">Uses the saved transport. The result is shown here and recorded in the audit log.</p>
            </div>

            <div class="settings-actions">
                <button type="submit" class="btn btn-primary">Send test email</button>
                @if ($lastTest)
                    <span class="settings-meta">
                        Last test {{ $lastTest['ok'] ? 'succeeded' : 'failed' }}
                        {{ \Illuminate\Support\Carbon::parse($lastTest['at'])->diffForHumans() }}
                        @if (! $lastTest['ok'] && ! empty($lastTest['error']))
                            — {{ \Illuminate\Support\Str::limit($lastTest['error'], 160) }}
                        @endif
                    </span>
                @endif
            </div>
        </form>
    </div>
</section>
