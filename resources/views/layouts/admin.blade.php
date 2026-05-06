<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title', 'ai-team admin')</title>
    <link rel="stylesheet" href="{{ asset('css/admin.css') }}">
</head>
<body>
<header class="topbar">
    <div class="brand">ai-team</div>
    <nav>
        @php $r = request()->route()?->getName() ?? ''; @endphp
        <a href="{{ route('admin.dashboard') }}" class="{{ $r === 'admin.dashboard' ? 'active' : '' }}">Dashboard</a>
        <a href="{{ route('admin.projects.index') }}" class="{{ str_starts_with($r, 'admin.projects') ? 'active' : '' }}">Projects</a>
        <a href="{{ route('admin.agents.index') }}" class="{{ str_starts_with($r, 'admin.agents') ? 'active' : '' }}">Agents</a>
        <a href="{{ route('admin.trackers.index') }}" class="{{ str_starts_with($r, 'admin.trackers') ? 'active' : '' }}">Trackers</a>
        <a href="{{ route('admin.drivers.index') }}" class="{{ str_starts_with($r, 'admin.drivers') ? 'active' : '' }}">AI Drivers</a>
        <a href="{{ route('admin.settings.index') }}" class="{{ str_starts_with($r, 'admin.settings') ? 'active' : '' }}">Settings</a>
    </nav>
    <div class="user">
        {{ auth()->user()?->email }}
        <form method="POST" action="{{ route('logout') }}">
            @csrf
            <button type="submit" class="linklike">Sign out</button>
        </form>
    </div>
</header>

<main class="container">
    @if (session('status'))
        <div class="flash success">{{ session('status') }}</div>
    @endif
    @if ($errors->any())
        <div class="flash error">
            <strong>Validation failed:</strong>
            <ul style="margin:6px 0 0 18px;">
                @foreach ($errors->all() as $err) <li>{{ $err }}</li> @endforeach
            </ul>
        </div>
    @endif

    @yield('content')
</main>
</body>
</html>
