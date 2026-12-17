<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Sign in · Atutu Business Suite</title>
    @php $suiteDoorTheme = config('atutu.theme', []); @endphp
    @if (! empty($suiteDoorTheme['favicon_url']))
        <link rel="icon" href="{{ $suiteDoorTheme['favicon_url'] }}">
    @endif
    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=inter:400,500,600,700|padauk:400,500,600,700" rel="stylesheet">
    <link rel="stylesheet" href="{{ asset('suite.css') }}?v={{ filemtime(public_path('suite.css')) }}">
</head>
<body class="suite-auth">
<main class="suite-auth-stage">
    <div class="suite-auth-card">
        <div class="suite-auth-body">
            <div class="suite-auth-intro">
                <div class="suite-auth-brand">
                    @if (! empty($suiteDoorTheme['logo_url']))
                        <img src="{{ $suiteDoorTheme['logo_url'] }}" alt="Atutu">
                    @else
                        <span class="suite-auth-brand-mark">A</span>
                    @endif
                </div>

                <div>
                    <h1 class="suite-auth-title">Sign in to Atutu Business Suite</h1>
                    <p class="suite-auth-sub">Enter your email and password to open your workspace.</p>
                </div>
            </div>

            @php $doorStrays = array_values(array_diff(array_keys($errors->getMessages()), ['email', 'password'])); @endphp
            @if ($doorStrays !== [])
                <div class="suite-auth-error">{{ $errors->first($doorStrays[0]) }}</div>
            @endif

            <form method="POST" action="{{ route('merchant.login.attempt') }}" class="suite-auth-form"
                  id="suite-auth-form">
                @csrf
                <div class="suite-auth-field">
                    <label for="email">Email</label>
                    <input id="email" name="email" type="email" value="{{ old('email') }}"
                           required autofocus autocomplete="username" placeholder="you@business.mm">
                    @error('email')
                        <p class="suite-auth-field-error">{{ $message }}</p>
                    @enderror
                </div>

                <div class="suite-auth-field">
                    <label for="password">Password</label>
                    <div class="suite-auth-pass">
                        <input id="password" name="password" type="password" required
                               autocomplete="current-password" placeholder="Enter password">
                        <button class="suite-auth-eye" type="button" data-reveal="password"
                                aria-label="Show password" aria-pressed="false" tabindex="-1">
                            @include('suite.partials.icon', ['name' => 'eye', 'class' => 'icon-on'])
                            @include('suite.partials.icon', ['name' => 'eye-off', 'class' => 'icon-off'])
                        </button>
                    </div>
                    @error('password')
                        <p class="suite-auth-field-error">{{ $message }}</p>
                    @enderror
                </div>

                <div class="suite-auth-row">
                    <label class="suite-auth-check">
                        <input type="checkbox" name="remember" value="1" @checked(old('remember'))>
                        Keep me signed in
                    </label>
                    <a class="suite-auth-link" href="{{ route('merchant.password.request') }}">Forgot password?</a>
                </div>

                <button class="suite-auth-submit" type="submit"><span>Sign in</span></button>
            </form>

            <p class="suite-auth-version">Atutu Business Suite</p>
        </div>
    </div>

    <p class="suite-auth-foot">
        @include('suite.partials.icon', ['name' => 'lock', 'size' => 16])
        <span>Merchant access is set up by the Atutu team. Contact support if your business is not linked yet.</span>
    </p>
</main>
<script>
    (function () {
        var form = document.getElementById('suite-auth-form');

        form.addEventListener('submit', function () {
            var submit = form.querySelector('.suite-auth-submit');

            // A slow POST with no answer looks like a dead door, so the button says
            // it is working and stops taking a second press.
            submit.disabled = true;
            submit.querySelector('span').textContent = 'Signing in\u2026';
        });

        form.querySelectorAll('[data-reveal]').forEach(function (button) {
            var field = document.getElementById(button.getAttribute('data-reveal'));

            button.addEventListener('click', function () {
                var shown = field.type === 'text';

                field.type = shown ? 'password' : 'text';
                button.classList.toggle('is-shown', ! shown);
                button.setAttribute('aria-pressed', shown ? 'false' : 'true');
                button.setAttribute('aria-label', shown ? 'Show password' : 'Hide password');
                field.focus();
            });
        });
    })();
</script>
</body>
</html>
