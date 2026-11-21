<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Sign in · Restaurant partner</title>
    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=instrument-sans:400,500,600,700" rel="stylesheet">
    <link rel="stylesheet" href="{{ asset('admin.css') }}?v={{ filemtime(public_path('admin.css')) }}">
</head>
<body class="login-body">
<main class="login-card">
    <div class="login-brand">
        <span class="brand-mark">A</span>
        <span class="brand-text">
            <strong>Atutu</strong>
            <small>Restaurant partner</small>
        </span>
    </div>

    <h1 class="login-title">Kitchen sign in</h1>
    <p class="login-sub">Use the phone number registered to your restaurant. We send a one-time code, the same way the Atutu app signs you in.</p>

    @if ($errors->any())
        <div class="error-box">{{ $errors->first() }}</div>
    @endif

    @if (session('status'))
        <div class="flash" role="status">{{ session('status') }}
            @if (session('partner_debug_code'))
                <span class="mono"> code: {{ session('partner_debug_code') }}</span>
            @endif
        </div>
    @endif

    @if ($codeSent)
        <form method="POST" action="{{ route('partner.login.attempt') }}">
            @csrf
            <input type="hidden" name="phone" value="{{ $phone }}">
            <div class="field">
                <label>Phone</label>
                <div class="cell-main mono">{{ $phone }}</div>
            </div>
            <div class="field">
                <label for="code">6-digit code</label>
                <input class="input" id="code" name="code" type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="6" required autofocus>
            </div>
            <button class="btn btn-primary btn-block" type="submit">Open the kitchen</button>
        </form>

        <form method="POST" action="{{ route('partner.otp') }}" style="margin-top: 10px;">
            @csrf
            <input type="hidden" name="phone" value="{{ $phone }}">
            <button class="btn btn-ghost btn-block" type="submit">Send a new code</button>
        </form>

        <p class="login-foot"><a class="panel-link" href="{{ route('partner.login') }}">Use another number</a></p>
    @else
        <form method="POST" action="{{ route('partner.otp') }}">
            @csrf
            <div class="field">
                <label for="phone">Phone number</label>
                <input class="input" id="phone" name="phone" type="tel" value="{{ old('phone', $phone) }}" placeholder="09123456789" required autofocus autocomplete="tel">
            </div>
            <button class="btn btn-primary btn-block" type="submit">Send code</button>
        </form>

        <p class="login-foot">Restaurant access is limited to the account that owns the storefront. Contact support if your restaurant is not linked yet.</p>
    @endif
</main>
</body>
</html>
