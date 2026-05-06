<?php

declare(strict_types=1);

namespace App\Support\ProcessControl;

use App\Support\Settings;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Production runner: shells out to `supervisorctl` against the
 * operator-configured supervisor config + program names. Reads
 * `supervisor_bin`, `supervisor_config_path`, and `supervisor_program_*`
 * from ai_settings so deploys can move the config without touching code.
 */
final class SupervisorProcessControl implements ProcessControl
{
    public function mode(): string
    {
        return 'prod';
    }

    public function source(): string
    {
        $cfg = Settings::string('supervisor_config_path', '');
        return $cfg !== '' ? "supervisorctl -c {$cfg}" : 'supervisorctl (default config)';
    }

    public function start(string $service): array
    {
        return $this->run('start', $this->program($service));
    }

    public function stop(string $service): array
    {
        return $this->run('stop', $this->program($service));
    }

    public function restart(string $service): array
    {
        return $this->run('restart', $this->program($service));
    }

    public function status(string $service): array
    {
        $program = $this->program($service);
        $result  = $this->run('status', $program);
        $running = str_contains($result['message'], 'RUNNING');
        return ['running' => $running, 'detail' => trim($result['message']) ?: 'no output'];
    }

    private function program(string $service): string
    {
        return Settings::string("supervisor_program_{$service}", "ai-team-{$service}");
    }

    /**
     * @return array{ok: bool, message: string}
     */
    private function run(string $action, string $program): array
    {
        $bin = Settings::string('supervisor_bin', 'supervisorctl');

        $args = [$bin];
        $cfg = Settings::string('supervisor_config_path', '');
        if ($cfg !== '') {
            $args[] = '-c';
            $args[] = $cfg;
        }
        $args[] = $action;
        $args[] = $program;

        try {
            $proc = new Process($args);
            $proc->setTimeout(15);
            $proc->run();
            $out = trim($proc->getOutput() . "\n" . $proc->getErrorOutput());
            return ['ok' => $proc->isSuccessful(), 'message' => $out ?: 'no output'];
        } catch (Throwable $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        }
    }
}
