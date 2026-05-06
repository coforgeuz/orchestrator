@extends('layouts.admin')
@section('title', 'Dashboard')
@section('content')
    <h1>Dashboard</h1>

    <div class="card">
        <div style="display:flex; gap:24px; flex-wrap:wrap;">
            <div><strong>{{ $counts['projects'] }}</strong> projects</div>
            <div><strong>{{ $counts['agents'] }}</strong> agents</div>
            <div><strong>{{ $counts['trackers'] }}</strong> tracker configs</div>
            <div><strong>{{ $counts['drivers'] }}</strong> AI drivers</div>
        </div>
    </div>

    <div class="card">
        <h2 style="margin-top:0;">Recent runs</h2>
        @if ($recentRuns->isEmpty())
            <p style="color:#6b7280;">No runs yet.</p>
        @else
            <table>
                <thead><tr>
                    <th>Issue</th><th>Project</th><th>Status</th><th>PR</th><th>Created</th>
                </tr></thead>
                <tbody>
                @foreach ($recentRuns as $run)
                    <tr>
                        <td>{{ $run->issue_key }}</td>
                        <td>{{ $run->project?->name ?? '—' }}</td>
                        <td><span class="tag">{{ $run->status }}</span></td>
                        <td>@if ($run->pr_url) <a href="{{ $run->pr_url }}" target="_blank">link</a> @else — @endif</td>
                        <td>{{ $run->created_at?->diffForHumans() }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        @endif
    </div>
@endsection
