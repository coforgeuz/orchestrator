<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Agents\Role;
use App\Models\Agent;
use App\Models\AiDriver;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('ai:agent:add
    {name : Unique agent name.}
    {--role= : Role (pm|backend|frontend|qa|security).}
    {--skill= : Skill prompt body (or use --skill-file).}
    {--skill-file= : Path to a file whose contents become the skill prompt.}
    {--driver= : AI driver name (defaults to ai_drivers.is_default).}
    {--class= : Optional class_override (FQCN extending App\Agents\Agent).}
    {--disabled}')]
#[Description('Create an agent with role + skill prompt.')]
final class AiAgentAddCommand extends Command
{
    public function handle(): int
    {
        $role = Role::tryFrom((string) $this->option('role'));
        if ($role === null) {
            $this->components->error('Invalid --role. Allowed: pm, backend, frontend, qa, security.');
            return self::FAILURE;
        }

        $skill = (string) $this->option('skill');
        $skillFile = (string) $this->option('skill-file');
        if ($skill === '' && $skillFile !== '' && is_file($skillFile)) {
            $skill = (string) file_get_contents($skillFile);
        }
        if ($skill === '') {
            $this->components->error('Provide --skill or --skill-file.');
            return self::FAILURE;
        }

        $driverName = (string) $this->option('driver');
        $driver = $driverName !== '' ? AiDriver::where('name', $driverName)->first() : null;

        $agent = Agent::updateOrCreate(['name' => (string) $this->argument('name')], [
            'role' => $role->value,
            'skill' => $skill,
            'class_override' => $this->option('class') ?: null,
            'driver_id' => $driver?->id,
            'enabled' => ! $this->option('disabled'),
        ]);

        $this->components->info("Saved agent '{$agent->name}' (role={$agent->role}).");
        return self::SUCCESS;
    }
}
