<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AiSetting;
use App\Support\Settings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

final class SettingController extends Controller
{
    public function index(): View
    {
        return view('admin.settings.index', [
            'settings' => AiSetting::orderBy('key')->get(),
        ]);
    }

    public function create(): View
    {
        return view('admin.settings.form', ['setting' => new AiSetting()]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'key'   => ['required', 'string', 'max:255', 'unique:ai_settings,key'],
            'value' => ['nullable', 'string'],
        ]);
        Settings::set($data['key'], (string) ($data['value'] ?? ''));
        return redirect()->route('admin.settings.index')->with('status', "Setting '{$data['key']}' saved.");
    }

    public function edit(AiSetting $setting): View
    {
        return view('admin.settings.form', ['setting' => $setting]);
    }

    public function update(Request $request, AiSetting $setting): RedirectResponse
    {
        $data = $request->validate([
            'value' => ['nullable', 'string'],
        ]);
        Settings::set($setting->key, (string) ($data['value'] ?? ''));
        return redirect()->route('admin.settings.index')->with('status', "Setting '{$setting->key}' updated.");
    }

    public function destroy(AiSetting $setting): RedirectResponse
    {
        $key = $setting->key;
        $setting->delete();
        Settings::flush();
        return redirect()->route('admin.settings.index')->with('status', "Setting '{$key}' deleted.");
    }
}
