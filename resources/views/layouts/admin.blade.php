<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'ai-team admin')</title>
    <link rel="icon" type="image/png" href="{{ asset('images/coforge_logo.png') }}">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" referrerpolicy="no-referrer">
    <link rel="stylesheet" href="{{ asset('css/admin.css') }}">
    <script src="{{ asset('js/admin-live.js') }}" defer></script>
</head>
<body>
<div class="app-shell">
    <aside class="sidebar">
        <div class="sidebar-brand">
            <img class="brand-logo" src="{{ asset('images/coforge_logo_text.png') }}" alt="Coforge">
        </div>

        @php $r = request()->route()?->getName() ?? ''; @endphp
        <nav class="sidebar-nav">
            <div class="nav-section">Overview</div>
            <a href="{{ route('admin.dashboard') }}" class="{{ $r === 'admin.dashboard' ? 'active' : '' }}">
                <i class="nav-icon fa-solid fa-gauge-high"></i> Dashboard
            </a>
            <a href="{{ route('admin.runs.index') }}" class="{{ str_starts_with($r, 'admin.runs') ? 'active' : '' }}">
                <i class="nav-icon fa-solid fa-play"></i> Runs
            </a>
            <a href="{{ route('admin.logs.index') }}" class="{{ str_starts_with($r, 'admin.logs') ? 'active' : '' }}">
                <i class="nav-icon fa-solid fa-list-ul"></i> Logs
            </a>
            <a href="{{ route('admin.system-logs.index') }}" class="{{ str_starts_with($r, 'admin.system-logs') ? 'active' : '' }}">
                <i class="nav-icon fa-solid fa-server"></i> System logs
            </a>

            <div class="nav-section">Configuration</div>
            <a href="{{ route('admin.projects.index') }}" class="{{ str_starts_with($r, 'admin.projects') ? 'active' : '' }}">
                <i class="nav-icon fa-solid fa-folder-tree"></i> Projects
            </a>
            <a href="{{ route('admin.trackers.index') }}" class="{{ str_starts_with($r, 'admin.trackers') ? 'active' : '' }}">
                <i class="nav-icon fa-solid fa-bug"></i> Trackers
            </a>
            <a href="{{ route('admin.drivers.index') }}" class="{{ str_starts_with($r, 'admin.drivers') ? 'active' : '' }}">
                <i class="nav-icon fa-solid fa-microchip"></i> AI Drivers
            </a>
            <a href="{{ route('admin.integrations.index') }}" class="{{ str_starts_with($r, 'admin.integrations') ? 'active' : '' }}">
                <i class="nav-icon fa-solid fa-plug"></i> Integrations
            </a>
            <a href="{{ route('admin.notifications.telegram.index') }}" class="{{ str_starts_with($r, 'admin.notifications') ? 'active' : '' }}">
                <i class="nav-icon fa-solid fa-bell"></i> Notifications
            </a>
            <a href="{{ route('admin.settings.index') }}" class="{{ str_starts_with($r, 'admin.settings') ? 'active' : '' }}">
                <i class="nav-icon fa-solid fa-gear"></i> Settings
            </a>
        </nav>

        <div class="sidebar-footer">
            <div class="user-line" title="{{ auth()->user()?->email }}">{{ auth()->user()?->email }}</div>
            <form method="POST" action="{{ route('logout') }}">
                @csrf
                <button type="submit" class="btn sm signout">Sign out</button>
            </form>
        </div>
    </aside>

    <main class="content">
        <header class="content-head">
            <h1 class="page-title">@yield('title', 'Dashboard')</h1>
            <div class="content-actions">@yield('actions')</div>
        </header>

        <div class="content-body">
            @if (session('status'))
                <div class="flash success">{{ session('status') }}</div>
            @endif
            @if (session('error'))
                <div class="flash error">{{ session('error') }}</div>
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
        </div>
    </main>
</div>
</body>
</html>
