@extends('layouts.admin')
@section('title', 'Runs')

@section('content')
    <div class="card">
        <form method="GET" class="filter-bar" action="{{ route('admin.runs.index') }}">
            <div class="field wide">
                <label for="q">Search issue key</label>
                <input id="q" name="q" type="search" value="{{ $filters['q'] }}" placeholder="e.g. PROJ-123">
            </div>
            <div class="field">
                <label for="status">Status</label>
                <select id="status" name="status">
                    <option value="">All</option>
                    @foreach ($statuses as $s)
                        <option value="{{ $s }}" @selected($filters['status'] === $s)>{{ $s }}</option>
                    @endforeach
                </select>
            </div>
            <div class="field">
                <label for="project_id">Project</label>
                <select id="project_id" name="project_id">
                    <option value="">All</option>
                    @foreach ($projects as $p)
                        <option value="{{ $p->id }}" @selected((string) $filters['project_id'] === (string) $p->id)>{{ $p->name }}</option>
                    @endforeach
                </select>
            </div>
            <div class="actions">
                <button class="btn primary sm" type="submit">Filter</button>
                <a class="btn ghost sm" href="{{ route('admin.runs.index') }}">Reset</a>
            </div>
        </form>

        @if ($runs->isEmpty())
            <div class="empty">No runs match these filters.</div>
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
                                @if (in_array($run->status, [\App\Models\Run::STATUS_PENDING, \App\Models\Run::STATUS_RUNNING, \App\Models\Run::STATUS_PAUSED], true))
                                    <form method="POST" action="{{ route('admin.runs.stop', $run) }}"
                                          onsubmit="return confirm('Stop run {{ $run->issue_key }}?');"
                                          style="display:inline;">
                                        @csrf
                                        <button type="submit" class="btn sm danger">Stop</button>
                                    </form>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            {{ $runs->links() }}
        @endif
    </div>
@endsection
