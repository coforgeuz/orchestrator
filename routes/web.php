<?php

declare(strict_types=1);

use App\Http\Controllers\Admin\AiDriverController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\FilesystemController;
use App\Http\Controllers\Admin\IntegrationController;
use App\Http\Controllers\Admin\LogController;
use App\Http\Controllers\Admin\NotificationController;
use App\Http\Controllers\Admin\ProcessController;
use App\Http\Controllers\Admin\ProjectController;
use App\Http\Controllers\Admin\RunController;
use App\Http\Controllers\Admin\SettingController;
use App\Http\Controllers\Admin\SystemLogController;
use App\Http\Controllers\Admin\TrackerConfigController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\TelegramWebhookController;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/admin');

Route::get('/login', [LoginController::class, 'show'])->name('login');
Route::post('/login', [LoginController::class, 'store']);
Route::post('/logout', [LoginController::class, 'destroy'])->name('logout');

// Public Telegram Bot API webhook. Auth is by the {secret} path segment AND
// the X-Telegram-Bot-Api-Secret-Token header — both compared against the
// telegram_webhook_secret setting. CSRF is exempted in bootstrap/app.php.
Route::post('telegram/webhook/{secret}', TelegramWebhookController::class)
    ->name('telegram.webhook');

Route::middleware('auth')->prefix('admin')->name('admin.')->group(function (): void {
    Route::get('/', [DashboardController::class, 'index'])->name('dashboard');
    Route::get('health.json', [DashboardController::class, 'health'])->name('health.json');

    Route::get('runs', [RunController::class, 'index'])->name('runs.index');
    Route::get('runs/{run}', [RunController::class, 'show'])->name('runs.show');
    Route::get('runs/{run}/logs.json', [RunController::class, 'logsStream'])->name('runs.logs.json');
    Route::get('runs/{run}/tasks/{taskRun}/live-output.json', [RunController::class, 'liveOutput'])->name('runs.tasks.live-output');
    Route::post('runs/{run}/stop', [RunController::class, 'stop'])->name('runs.stop');
    Route::post('runs/{run}/restart', [RunController::class, 'restart'])->name('runs.restart');

    Route::get('logs', [LogController::class, 'index'])->name('logs.index');
    Route::get('logs.json', [LogController::class, 'stream'])->name('logs.json');
    Route::post('logs/clear', [LogController::class, 'clear'])->name('logs.clear');

    Route::get('system-logs', [SystemLogController::class, 'index'])->name('system-logs.index');
    Route::get('system-logs.json', [SystemLogController::class, 'stream'])->name('system-logs.json');
    Route::post('system-logs/clear', [SystemLogController::class, 'clear'])->name('system-logs.clear');

    Route::post('processes/restart-all', [ProcessController::class, 'restartAll'])->name('processes.restart-all');
    Route::post('processes/{service}/start', [ProcessController::class, 'start'])->name('processes.start');
    Route::post('processes/{service}/stop', [ProcessController::class, 'stop'])->name('processes.stop');
    Route::post('processes/{service}/restart', [ProcessController::class, 'restart'])->name('processes.restart');

    Route::prefix('notifications/telegram')->name('notifications.telegram.')->group(function (): void {
        Route::get('/', [NotificationController::class, 'index'])->name('index');
        Route::put('/', [NotificationController::class, 'update'])->name('update');
    });

    Route::get('settings', [SettingController::class, 'index'])->name('settings.index');
    Route::post('settings', [SettingController::class, 'update'])->name('settings.update');
    Route::delete('settings/{setting}', [SettingController::class, 'destroy'])->name('settings.destroy');
    Route::resource('drivers', AiDriverController::class)->except(['show']);

    Route::get('integrations', [IntegrationController::class, 'index'])->name('integrations.index');
    Route::get('integrations/create', [IntegrationController::class, 'create'])->name('integrations.create');
    Route::post('integrations', [IntegrationController::class, 'store'])->name('integrations.store');
    Route::get('integrations/{integration}', [IntegrationController::class, 'show'])->name('integrations.show');
    Route::delete('integrations/{integration}', [IntegrationController::class, 'destroy'])->name('integrations.destroy');

    Route::prefix('integrations/claude/oauth')->name('integrations.claude.oauth.')->group(function (): void {
        Route::post('start', [IntegrationController::class, 'oauthStart'])->name('start');
        Route::get('{session}/status', [IntegrationController::class, 'oauthStatus'])->name('status');
        Route::post('{session}/code', [IntegrationController::class, 'oauthCode'])->name('code');
        Route::post('{session}/cancel', [IntegrationController::class, 'oauthCancel'])->name('cancel');
    });
    Route::resource('trackers', TrackerConfigController::class)->except(['show']);
    Route::get('trackers/{tracker}/projects', [TrackerConfigController::class, 'projects'])->name('trackers.projects');

    Route::get('filesystem/browse', [FilesystemController::class, 'browse'])->name('filesystem.browse');

    Route::resource('projects', ProjectController::class);
    Route::post('projects/{project}/paths', [ProjectController::class, 'addPath'])->name('projects.paths.store');
    Route::put('projects/{project}/paths/bulk', [ProjectController::class, 'bulkUpdatePaths'])->name('projects.paths.bulk-update');
    Route::put('projects/{project}/paths/{path}', [ProjectController::class, 'updatePath'])->name('projects.paths.update');
    Route::delete('projects/{project}/paths/{path}', [ProjectController::class, 'removePath'])->name('projects.paths.destroy');

    // Project-scoped agent management (path-level attachment).
    Route::post('projects/{project}/agents/attach', [ProjectController::class, 'attachAgent'])->name('projects.agents.attach');
    Route::delete('projects/{project}/agents/{agent}', [ProjectController::class, 'detachAgent'])->name('projects.agents.detach');
    Route::post('projects/{project}/agents', [ProjectController::class, 'storeAgent'])->name('projects.agents.store');
    Route::put('projects/{project}/agents/bulk', [ProjectController::class, 'bulkUpdateAgents'])->name('projects.agents.bulk-update');
    Route::put('projects/{project}/agents/{agent}', [ProjectController::class, 'updateAgent'])->name('projects.agents.update');
    Route::delete('projects/{project}/agents/{agent}/delete', [ProjectController::class, 'destroyAgent'])->name('projects.agents.destroy');
    Route::post('projects/{project}/agents/seed-defaults', [ProjectController::class, 'seedDefaultAgents'])->name('projects.agents.seed-defaults');

    // Identities, nested under project agents.
    Route::post('projects/{project}/agents/{agent}/identities', [ProjectController::class, 'storeAgentIdentity'])->name('projects.agents.identities.store');
    Route::put('projects/{project}/agents/{agent}/identities/{identity}', [ProjectController::class, 'updateAgentIdentity'])->name('projects.agents.identities.update');
    Route::delete('projects/{project}/agents/{agent}/identities/{identity}', [ProjectController::class, 'destroyAgentIdentity'])->name('projects.agents.identities.destroy');
});
