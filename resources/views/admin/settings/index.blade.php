@extends('layouts.admin')
@section('title', 'Settings')

@section('content')
    <form method="POST" action="{{ route('admin.settings.update') }}">
        @csrf

        @foreach ($groups as $group => $entries)
            <div class="card">
                <div class="card-head">
                    <h2>{{ $group }}</h2>
                </div>
                <div class="settings-grid">
                    @foreach ($entries as $entry)
                        @php
                            $key   = $entry['key'];
                            $type  = $entry['type'];
                            $value = $values[$key];
                            $name  = "settings[{$key}]";
                            $id    = 'setting-' . $key;
                        @endphp

                        <div class="setting-row">
                            <div class="setting-meta">
                                <label for="{{ $id }}">{{ $entry['label'] }}</label>
                                <code>{{ $key }}</code>
                                <div class="help">{{ $entry['help'] }}</div>
                            </div>
                            <div class="setting-control">
                                @if ($type === 'bool')
                                    <label class="toggle">
                                        <input type="hidden" name="{{ $name }}" value="0">
                                        <input id="{{ $id }}" type="checkbox" name="{{ $name }}" value="1" @checked($value)>
                                        <span>{{ $value ? 'On' : 'Off' }}</span>
                                    </label>
                                @elseif ($type === 'int')
                                    <input id="{{ $id }}" type="number" name="{{ $name }}"
                                           value="{{ $value }}"
                                           min="{{ $entry['min'] ?? 0 }}"
                                           @if (isset($entry['max'])) max="{{ $entry['max'] }}" @endif>
                                @else
                                    <input id="{{ $id }}" type="text" name="{{ $name }}"
                                           value="{{ $value }}"
                                           placeholder="{{ $entry['default'] }}">
                                @endif
                                <div class="help muted">Default: <code>{{ is_bool($entry['default']) ? ($entry['default'] ? 'on' : 'off') : $entry['default'] }}</code></div>
                            </div>
                        </div>
                    @endforeach
                </div>
            </div>
        @endforeach

        <div class="submit-row">
            <button type="submit" class="btn primary">Save settings</button>
        </div>
    </form>

    @if ($extras->isNotEmpty())
        <div class="card">
            <div class="card-head">
                <h2>Other stored keys</h2>
                <span class="muted">Custom keys not exposed in the form. Edit by re-running <code>ai:bootstrap</code> or remove here.</span>
            </div>
            <table>
                <thead><tr><th>Key</th><th>Value</th><th></th></tr></thead>
                <tbody>
                    @foreach ($extras as $s)
                        <tr>
                            <td class="mono"><code>{{ $s->key }}</code></td>
                            <td class="mono">{{ $s->value }}</td>
                            <td class="actions">
                                <form method="POST" action="{{ route('admin.settings.destroy', $s) }}" style="display:inline;" onsubmit="return confirm('Delete {{ $s->key }}?');">
                                    @csrf @method('DELETE')
                                    <button class="btn sm danger" type="submit">Delete</button>
                                </form>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
@endsection
