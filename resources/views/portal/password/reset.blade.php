<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Choose a password · {{ $portalName }}</title>
    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=instrument-sans:400,500,600,700" rel="stylesheet">
    <link rel="stylesheet" href="{{ asset('admin.css') }}?v={{ filemtime(public_path('admin.css')) }}">
</head>
<body class="login-body">
<main class="login-card">
    <div class="login-brand">
        <span class="brand-mark">{{ strtoupper(substr($portalName, 0, 1)) }}</span>
        <span class="brand-text">
            <strong>{{ config('app.name') }}</strong>
            <small>{{ $portalName }}</small>
        </span>
    </div>

    <h1 class="login-title">Choose a new password</h1>
    <p class="login-sub">Use at least 8 characters. The reset link can only be used once.</p>

    @if ($status)
        <div class="notice-box">{{ $status }}</div>
    @endif

    @if ($errors->any())
        <div class="error-box">{{ $errors->first() }}</div>
    @endif

    <form method="POST" action="{{ $formAction }}">
        @csrf
        <input type="hidden" name="user" value="{{ $userId }}">
        <input type="hidden" name="token" value="{{ $token }}">

        <div class="field">
            <label for="password">New password</label>
            <input class="input" id="password" name="password" type="password" required autofocus autocomplete="new-password">
        </div>

        <div class="field">
            <label for="password_confirmation">Confirm new password</label>
            <input class="input" id="password_confirmation" name="password_confirmation" type="password" required autocomplete="new-password">
        </div>

        <button class="btn btn-primary btn-block" type="submit">Reset password</button>
    </form>

    <p class="login-foot"><a href="{{ $loginUrl }}">Back to sign in</a></p>
</main>
</body>
</html>
