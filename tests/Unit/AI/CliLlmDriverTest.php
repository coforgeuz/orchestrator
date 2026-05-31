<?php

declare(strict_types=1);

use App\AI\CliLlmDriver;

it('shells out to the configured binary and returns stdout', function (): void {
    // /bin/echo is a stable, ubiquitous binary that prints back its args. Using it
    // gives us a real subprocess test without needing to mock Symfony Process.
    $driver = new CliLlmDriver(
        driverName: 'echo-test',
        binary: '/bin/echo',
        args: [],
        timeout: 10,
    );

    $output = $driver->generate('SYS', 'USER');

    // /bin/echo prints "SYS\n\nUSER" then a trailing newline, which the driver trims.
    expect($output)->toBe("SYS\n\nUSER");
});

it('passes only the user prompt when system prompt is empty', function (): void {
    $driver = new CliLlmDriver(
        driverName: 'echo-test',
        binary: '/bin/echo',
        args: [],
        timeout: 10,
    );

    expect($driver->generate('', 'just user'))->toBe('just user');
});

it('throws when the binary exits with a non-zero status', function (): void {
    $driver = new CliLlmDriver(
        driverName: 'false-test',
        binary: '/usr/bin/false',
        args: [],
        timeout: 10,
    );

    $driver->generate('S', 'U');
})->throws(RuntimeException::class, "CLI driver 'false-test'");

it('exposes its driver name', function (): void {
    $driver = new CliLlmDriver(driverName: 'claude-cli', binary: '/bin/echo', args: [], timeout: 10);

    expect($driver->name())->toBe('claude-cli');
});

it("lets the target project's .env populate the child Laravel when running in its cwd", function (): void {
    // End-to-end simulation of the original bug: a child PHP process boots
    // inside a fake target project (its own .env on disk), uses the same
    // phpdotenv that Laravel uses, and we assert the values it ends up
    // with are the TARGET project's, not ai-team's. Without the strip
    // logic, phpdotenv's non-overwriting load() would keep the inherited
    // ai-team values and the test would see "ai-team-host" instead of
    // "target-project-db" — which is exactly the production bug where
    // `migrate:fresh --seed` wipes ai-team's database.
    $targetDir = sys_get_temp_dir().'/ai-team-cli-env-'.uniqid();
    mkdir($targetDir);
    file_put_contents($targetDir.'/.env', implode("\n", [
        'DB_HOST=target-project-db',
        'DB_DATABASE=target_project_database',
        'APP_KEY=base64:target-project-key',
    ]));
    $autoload = base_path('vendor/autoload.php');
    $probePath = $targetDir.'/probe.php';
    file_put_contents($probePath, <<<PHP
<?php
require '{$autoload}';
Dotenv\\Dotenv::createImmutable(__DIR__)->load();
echo 'DB_HOST='.(\$_ENV['DB_HOST'] ?? 'unset').PHP_EOL;
echo 'DB_DATABASE='.(\$_ENV['DB_DATABASE'] ?? 'unset').PHP_EOL;
echo 'APP_KEY='.(\$_ENV['APP_KEY'] ?? 'unset').PHP_EOL;
PHP);

    $sentinels = [
        'DB_HOST' => 'ai-team-host',
        'DB_DATABASE' => 'ai_team_database',
        'APP_KEY' => 'base64:ai-team-key',
    ];
    $previous = [];
    foreach ($sentinels as $key => $value) {
        $previous[$key] = [
            'env' => array_key_exists($key, $_ENV) ? $_ENV[$key] : null,
            'server' => array_key_exists($key, $_SERVER) ? $_SERVER[$key] : null,
            'existed_env' => array_key_exists($key, $_ENV),
            'existed_server' => array_key_exists($key, $_SERVER),
        ];
        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
    }

    try {
        $driver = new CliLlmDriver(
            driverName: 'dotenv-probe',
            binary: PHP_BINARY,
            args: [$probePath],
            timeout: 30,
        );

        $output = $driver->generate('', 'ignored-prompt');

        expect($output)
            ->toContain('DB_HOST=target-project-db')
            ->toContain('DB_DATABASE=target_project_database')
            ->toContain('APP_KEY=base64:target-project-key')
            ->not->toContain('DB_HOST=ai-team-host')
            ->not->toContain('APP_KEY=base64:ai-team-key');
    } finally {
        foreach ($previous as $key => $state) {
            if ($state['existed_env']) {
                $_ENV[$key] = $state['env'];
            } else {
                unset($_ENV[$key]);
            }
            if ($state['existed_server']) {
                $_SERVER[$key] = $state['server'];
            } else {
                unset($_SERVER[$key]);
            }
        }
        @unlink($probePath);
        @unlink($targetDir.'/.env');
        @rmdir($targetDir);
    }
});

it('intercepts an interactive AskUserQuestion and returns needs_clarification instead of hanging', function (): void {
    // Stub a claude binary that emits a stream-json AskUserQuestion event
    // (the model trying to prompt the human) and then blocks on `sleep` —
    // exactly the production hang. The driver must SIGTERM it and convert the
    // captured question into the needs_clarification contract, returning fast.
    $stub = sys_get_temp_dir().'/ai-team-claude-stub-'.uniqid().'.sh';
    $event = (string) json_encode([
        'type' => 'assistant',
        'message' => ['content' => [[
            'type' => 'tool_use',
            'name' => 'AskUserQuestion',
            'input' => ['questions' => [[
                'question' => 'Which database should I use?',
                'options' => [['label' => 'MySQL'], ['label' => 'Postgres']],
            ]]],
        ]]],
    ]);
    file_put_contents($stub, "#!/bin/sh\nprintf '%s\\n' '{$event}'\nexec sleep 30\n");
    chmod($stub, 0o755);

    try {
        $driver = new CliLlmDriver(
            driverName: 'claude-stub',
            binary: $stub,
            args: ['--output-format', 'stream-json'],
            timeout: 30,
        );

        $start = microtime(true);
        $output = $driver->generate('SYS', 'USER');
        $elapsed = microtime(true) - $start;

        // Returned well before the 30s sleep — no hang.
        expect($elapsed)->toBeLessThan(15.0);

        $decoded = json_decode($output, true);
        expect($decoded)
            ->toBeArray()
            ->and($decoded['action'] ?? null)->toBe('needs_clarification')
            ->and($decoded['question'] ?? '')->toContain('Which database should I use?')
            ->and($decoded['question'] ?? '')->toContain('options: MySQL, Postgres');
    } finally {
        @unlink($stub);
    }
});

it('strips ai-team framework env vars but keeps provider keys when spawning the agent', function (): void {
    // Simulate ai-team's worker process env: framework secrets that must NOT
    // leak into the child (or `migrate:fresh` runs against ai-team's DB),
    // alongside a provider key that must still flow through (or the agent
    // CLI cannot authenticate). Symfony Process reads $_ENV / $_SERVER as
    // the inheritance source.
    $sentinels = [
        'DB_HOST' => 'ai-team-secret-host',
        'DB_DATABASE' => 'ai_team_db_do_not_touch',
        'APP_KEY' => 'base64:ai-team-key-do-not-leak',
        'REDIS_HOST' => 'ai-team-redis',
        'MAIL_PASSWORD' => 'ai-team-smtp-pass',
        'ANTHROPIC_API_KEY' => 'test-anthropic-key-keep-me',
    ];
    $previous = [];
    foreach ($sentinels as $key => $value) {
        $previous[$key] = [
            'env' => array_key_exists($key, $_ENV) ? $_ENV[$key] : null,
            'server' => array_key_exists($key, $_SERVER) ? $_SERVER[$key] : null,
            'existed_env' => array_key_exists($key, $_ENV),
            'existed_server' => array_key_exists($key, $_SERVER),
        ];
        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
    }

    try {
        // `/bin/sh -c env` prints the child process's full environment to
        // stdout. The driver appends the prompt as a trailing arg, which
        // sh treats as $0 and ignores — so the output is just `env`'s dump.
        $driver = new CliLlmDriver(
            driverName: 'env-probe',
            binary: '/bin/sh',
            args: ['-c', 'env'],
            timeout: 10,
        );

        $output = $driver->generate('', 'ignored-prompt');

        expect($output)
            ->not->toContain('DB_HOST=ai-team-secret-host')
            ->not->toContain('DB_DATABASE=ai_team_db_do_not_touch')
            ->not->toContain('APP_KEY=base64:ai-team-key-do-not-leak')
            ->not->toContain('REDIS_HOST=ai-team-redis')
            ->not->toContain('MAIL_PASSWORD=ai-team-smtp-pass')
            ->toContain('ANTHROPIC_API_KEY=test-anthropic-key-keep-me');
    } finally {
        foreach ($previous as $key => $state) {
            if ($state['existed_env']) {
                $_ENV[$key] = $state['env'];
            } else {
                unset($_ENV[$key]);
            }
            if ($state['existed_server']) {
                $_SERVER[$key] = $state['server'];
            } else {
                unset($_SERVER[$key]);
            }
        }
    }
});
