<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Reset password · {{ $portalName }}</title>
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

    <h1 class="login-title">Reset password</h1>
    <p class="login-sub">Enter your account email and we will send a one-time reset link.</p>

    @if ($status)
        <div class="notice-box">{{ $status }}</div>
    @endif

    @if ($errors->any())
        <div class="error-box">{{ $errors->first() }}</div>
    @endif

    <form method="POST" action="{{ $formAction }}">
        @csrf
        <div class="field">
            <label for="email">Email</label>
            <input class="input" id="email" name="email" type="email" value="{{ old('email') }}" required autofocus autocomplete="username">
        </div>

        <button class="btn btn-primary btn-block" type="submit">Send reset link</button>
    </form>

    <p class="login-foot"><a href="{{ $loginUrl }}">Back to sign in</a></p>
</main>
</body>
</html>
