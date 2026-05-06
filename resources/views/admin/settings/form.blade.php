@extends('layouts.admin')
@section('title', $setting->exists ? 'Edit setting' : 'New setting')
@section('content')
    <div class="card">
        <h1>{{ $setting->exists ? 'Edit' : 'New' }} setting</h1>
        <form method="POST" action="{{ $setting->exists ? route('admin.settings.update', $setting) : route('admin.settings.store') }}">
            @csrf
            @if ($setting->exists) @method('PUT') @endif

            <div class="row">
                <div class="field">
                    <label>Key</label>
                    @if ($setting->exists)
                        <input type="text" value="{{ $setting->key }}" disabled>
                    @else
                        <input type="text" name="key" value="{{ old('key') }}" required>
                        <div class="help">e.g. <code>logging_enabled</code>, <code>job_timeout</code>, <code>status_review</code>.</div>
                    @endif
                </div>
                <div class="field full">
                    <label>Value</label>
                    <textarea name="value" rows="3">{{ old('value', $setting->value) }}</textarea>
                </div>
            </div>

            <div class="submit-row">
                <button type="submit" class="btn primary">Save</button>
                <a href="{{ route('admin.settings.index') }}" class="btn">Cancel</a>
            </div>
        </form>
    </div>
@endsection
