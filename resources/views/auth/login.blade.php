<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>ai-team — sign in</title>
    <link rel="icon" type="image/png" href="{{ asset('images/coforge_logo.png') }}">
    <link rel="stylesheet" href="{{ asset('css/admin.css') }}">
</head>
<body class="login-wrap">
<div class="login-card">
    <div class="login-logo">
        <img src="{{ asset('images/coforge_logo.png') }}" alt="Coforge">
    </div>
    @if ($errors->any())
        <div class="flash error">{{ $errors->first() }}</div>
    @endif
    <form method="POST" action="{{ route('login') }}">
        @csrf
        <div class="field">
            <label>Email</label>
            <input type="email" name="email" value="{{ old('email') }}" required autofocus>
        </div>
        <div class="field" style="margin-top:12px;">
            <label>Password</label>
            <input type="password" name="password" required>
        </div>
        <div class="field" style="margin-top:12px;">
            <label style="font-weight:400;">
                <input type="checkbox" name="remember" value="1"> Remember me
            </label>
        </div>
        <div class="submit-row" style="margin-top:18px;">
            <button type="submit" class="btn primary" style="width:100%;">Sign in</button>
        </div>
    </form>
</div>
</body>
</html>
