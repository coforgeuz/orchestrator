<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Agent;
use App\Models\AiDriver;
use App\Models\AiSetting;
use App\Models\Project;
use App\Models\TrackerConfig;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('ai:list')]
#[Description('Show the ai-team configuration currently in the database.')]
final class AiListCommand extends Command
{
    public function handle(): int
    {
        $this->components->info('Settings');
        $this->table(
            ['key', 'value'],
            AiSetting::orderBy('key')->get()->map(fn ($s) => [$s->key, $s->value])->all(),
        );

        $this->components->info('AI drivers');
        $this->table(
            ['name', 'transport', 'provider/binary', 'model', 'default', 'enabled'],
            AiDriver::orderBy('id')->get()->map(fn ($d) => [
                $d->name, $d->transport, $d->provider ?? $d->binary,
                $d->model ?? '-', $d->is_default ? 'yes' : '', $d->enabled ? 'yes' : 'no',
            ])->all(),
        );

        $this->components->info('Tracker configs');
        $this->table(
            ['name', 'type', 'base_url', 'email', 'enabled'],
            TrackerConfig::orderBy('id')->get()->map(fn ($t) => [
                $t->name, $t->type, $t->base_url, $t->email, $t->enabled ? 'yes' : 'no',
            ])->all(),
        );

        $this->components->info('Projects');
        $this->table(
            ['name', 'tracker', 'jira_key', 'paths', 'agents', 'enabled'],
            Project::with('trackerConfig', 'paths', 'agents')->orderBy('id')->get()->map(fn ($p) => [
                $p->name,
                $p->trackerConfig?->name,
                $p->tracker_project_key,
                $p->paths->pluck('path')->implode(', '),
                $p->agents->pluck('name')->implode(', '),
                $p->enabled ? 'yes' : 'no',
            ])->all(),
        );

        $this->components->info('Agents');
        $this->table(
            ['name', 'role', 'driver', 'class_override', 'enabled'],
            Agent::with('driver')->orderBy('id')->get()->map(fn ($a) => [
                $a->name, $a->role, $a->driver?->name ?? '(default)',
                $a->class_override ?? '-',
                $a->enabled ? 'yes' : 'no',
            ])->all(),
        );

        return self::SUCCESS;
    }
}
