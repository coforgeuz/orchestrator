<?php

declare(strict_types=1);

namespace App\Console\Commands\Integrations;

use App\Jobs\RunClaudeOauthLoginJob;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('integrations:claude-oauth {session}')]
#[Description('Runs the Claude OAuth subprocess for the given session id. Invoked in background by the integrations controller; not meant to be run interactively.')]
final class ClaudeOauthRunCommand extends Command
{
    public function handle(): int
    {
        $session = (string) $this->argument('session');
        (new RunClaudeOauthLoginJob($session))->handle();

        return self::SUCCESS;
    }
}
