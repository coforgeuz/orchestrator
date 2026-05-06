<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AiSetting;
use App\Support\Settings;
use App\Support\SettingsCatalog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

final class SettingController extends Controller
{
    public function index(): View
    {
        $catalog = SettingsCatalog::all();
        $known   = array_column($catalog, 'key');

        $values = [];
        foreach ($catalog as $entry) {
            $values[$entry['key']] = $this->coerce(
                Settings::get($entry['key']),
                $entry['type'],
                $entry['default'],
            );
        }

        $extras = AiSetting::whereNotIn('key', $known)->orderBy('key')->get();

        return view('admin.settings.index', [
            'groups' => SettingsCatalog::grouped(),
            'values' => $values,
            'extras' => $extras,
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $rules = [];
        foreach (SettingsCatalog::all() as $entry) {
            $rules['settings.' . $entry['key']] = match ($entry['type']) {
                SettingsCatalog::TYPE_BOOL   => ['nullable'],
                SettingsCatalog::TYPE_INT    => ['nullable', 'integer', 'min:' . ($entry['min'] ?? 0)],
                SettingsCatalog::TYPE_STRING => ['nullable', 'string', 'max:255'],
            };
        }
        $request->validate($rules);

        $input = (array) $request->input('settings', []);
        foreach (SettingsCatalog::all() as $entry) {
            $key  = $entry['key'];
            $type = $entry['type'];
            $raw  = $input[$key] ?? null;

            $stored = match ($type) {
                SettingsCatalog::TYPE_BOOL   => $raw ? '1' : '0',
                SettingsCatalog::TYPE_INT    => (string) ($raw === null || $raw === '' ? $entry['default'] : (int) $raw),
                SettingsCatalog::TYPE_STRING => (string) ($raw ?? ''),
            };
            Settings::set($key, $stored);
        }

        return redirect()->route('admin.settings.index')->with('status', 'Settings saved.');
    }

    public function destroy(AiSetting $setting): RedirectResponse
    {
        $key = $setting->key;
        $setting->delete();
        Settings::flush();
        return redirect()->route('admin.settings.index')->with('status', "Setting '{$key}' deleted.");
    }

    private function coerce(mixed $stored, string $type, mixed $default): mixed
    {
        if ($stored === null) return $default;
        return match ($type) {
            SettingsCatalog::TYPE_BOOL   => filter_var($stored, FILTER_VALIDATE_BOOLEAN),
            SettingsCatalog::TYPE_INT    => is_numeric($stored) ? (int) $stored : (int) $default,
            SettingsCatalog::TYPE_STRING => (string) $stored,
            default                      => $stored,
        };
    }
}
