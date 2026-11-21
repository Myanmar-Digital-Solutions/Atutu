<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Sign in · {{ config('app.name') }} Admin</title>
    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=instrument-sans:400,500,600,700" rel="stylesheet">
    <link rel="stylesheet" href="{{ asset('admin.css') }}">
</head>
<body class="login-body">
<main class="login-card">
    <div class="login-brand">
        <span class="brand-mark">A</span>
        <span class="brand-text">
            <strong>{{ config('app.name') }}</strong>
            <small>Admin console</small>
        </span>
    </div>

    <h1 class="login-title">Sign in</h1>
    <p class="login-sub">Administrator credentials are required to continue.</p>

    @if ($errors->any())
        <div class="error-box">{{ $errors->first() }}</div>
    @endif

    <form method="POST" action="{{ route('admin.login.attempt') }}">
        @csrf
        <div class="field">
            <label for="email">Email</label>
            <input class="input" id="email" name="email" type="email" value="{{ old('email') }}" required autofocus autocomplete="username">
        </div>

        <div class="field">
            <label for="password">Password</label>
            <input class="input" id="password" name="password" type="password" required autocomplete="current-password">
        </div>

        <p class="login-sub" style="margin: -6px 0 14px; text-align: right;">
            <a href="{{ route('admin.password.request') }}">Forgot password?</a>
        </p>

        <label class="check">
            <input type="checkbox" name="remember" value="1" @checked(old('remember'))>
            Keep me signed in
        </label>

        <button class="btn btn-primary btn-block" type="submit">Sign in</button>
    </form>

    <p class="login-foot">Create an administrator with <code>php artisan admin:create email@example.com</code>.</p>
</main>
</body>
</html>
