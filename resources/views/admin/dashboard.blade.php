@extends('layouts.admin')
@section('title', 'Dashboard')

@section('content')
    <div class="stats">
        <div class="stat">
            <div class="label">Projects</div>
            <div class="value">{{ $counts['projects'] }}</div>
        </div>
        <div class="stat">
            <div class="label">Agents</div>
            <div class="value">{{ $counts['agents'] }}</div>
        </div>
        <div class="stat">
            <div class="label">Trackers</div>
            <div class="value">{{ $counts['trackers'] }}</div>
        </div>
        <div class="stat">
            <div class="label">AI Drivers</div>
            <div class="value">{{ $counts['drivers'] }}</div>
        </div>
    </div>

    <div class="card">
        <div class="card-head">
            <h2>Recent runs</h2>
            <a class="btn sm ghost" href="{{ route('admin.runs.index') }}">View all</a>
        </div>

        @if ($runs->isEmpty())
            <div class="empty">No runs yet.</div>
        @else
            <table>
                <thead>
                    <tr>
                        <th>Issue</th>
                        <th>Project</th>
                        <th>Status</th>
                        <th>PR</th>
                        <th>Created</th>
                        <th class="actions"></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($runs as $run)
                        <tr>
                            <td class="mono">{{ $run->issue_key }}</td>
                            <td>{{ $run->project?->name ?? '—' }}</td>
                            <td><span class="tag tag-status {{ $run->status }}">{{ $run->status }}</span></td>
                            <td>
                                @if ($run->pr_url)
                                    <a href="{{ $run->pr_url }}" target="_blank">link</a>
                                @else — @endif
                            </td>
                            <td>{{ $run->created_at?->diffForHumans() }}</td>
                            <td class="actions">
                                <a class="btn sm" href="{{ route('admin.runs.show', $run) }}">Open</a>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            {{ $runs->links() }}
        @endif
    </div>
@endsection
