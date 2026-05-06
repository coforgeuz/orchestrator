@php
    /** @var string $service */
    /** @var bool $running */
@endphp
<div class="hstack" style="gap:6px;">
    @if (! $running)
        <form method="POST" action="{{ route('admin.processes.start', $service) }}" style="display:inline;">
            @csrf
            <button type="submit" class="btn primary sm"><i class="fa-solid fa-play"></i> Start</button>
        </form>
    @else
        <form method="POST" action="{{ route('admin.processes.restart', $service) }}" style="display:inline;"
              onsubmit="return confirm('Restart {{ $service }}?');">
            @csrf
            <button type="submit" class="btn sm"><i class="fa-solid fa-rotate"></i> Restart</button>
        </form>
        <form method="POST" action="{{ route('admin.processes.stop', $service) }}" style="display:inline;"
              onsubmit="return confirm('Stop {{ $service }}?');">
            @csrf
            <button type="submit" class="btn danger sm"><i class="fa-solid fa-stop"></i> Stop</button>
        </form>
    @endif
</div>
