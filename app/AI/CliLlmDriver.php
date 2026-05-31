<?php

declare(strict_types=1);

namespace App\AI;

use App\AI\Contracts\LlmDriver;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Generic shell-out driver used for any agentic CLI (claude, gemini, the
 * Cursor `agent` binary, etc.). Behaviour is parameterised — binary, args,
 * and timeout all come from config/ai.php — so adding a new CLI = adding
 * a config entry, not a new class.
 *
 * The full prompt (system + user) is concatenated and passed as the last
 * argument, matching the Python poller's invocation shape. The CLI is
 * launched with the agent's working directory as cwd so it can read and
 * write files in the right repo.
 *
 * When the configured args opt into claude's `--output-format stream-json
 * --verbose` mode, output is parsed via ClaudeStreamJsonParser so the
 * realtime panel sees clean human-readable text and the orchestrator
 * receives the canonical assistant response (the `result.result` field).
 */
final class CliLlmDriver implements LlmDriver
{
    /**
     * Laravel-conventional framework env keys that ai-team's worker has
     * loaded into its own process env via Dotenv. They MUST be stripped
     * before spawning an agent CLI that operates on another project,
     * otherwise phpdotenv's non-overwriting load() in the child will
     * keep these inherited values and the target project's .env is
     * silently ignored — making `php artisan migrate:fresh --seed`
     * destroy ai-team's database with the target project's seeders.
     *
     * Provider/API keys (ANTHROPIC_API_KEY, GEMINI_API_KEY, …) and
     * generic shell vars (PATH, HOME, …) are intentionally NOT listed
     * so the agent CLI can still authenticate and execute.
     */
    private const FRAMEWORK_ENV_KEYS = [
        'APP_KEY', 'APP_ENV', 'APP_DEBUG', 'APP_URL', 'APP_NAME', 'APP_LOCALE', 'APP_FALLBACK_LOCALE', 'APP_TIMEZONE',
        'DB_CONNECTION', 'DB_HOST', 'DB_PORT', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD', 'DB_SOCKET', 'DB_URL',
        'REDIS_CLIENT', 'REDIS_HOST', 'REDIS_PASSWORD', 'REDIS_PORT', 'REDIS_DB', 'REDIS_CACHE_DB', 'REDIS_URL',
        'CACHE_DRIVER', 'CACHE_STORE', 'CACHE_PREFIX', 'CACHE_CONNECTION',
        'SESSION_DRIVER', 'SESSION_LIFETIME', 'SESSION_CONNECTION', 'SESSION_DOMAIN', 'SESSION_SECURE_COOKIE', 'SESSION_ENCRYPT',
        'QUEUE_CONNECTION', 'QUEUE_FAILED_DRIVER',
        'BROADCAST_DRIVER', 'BROADCAST_CONNECTION',
        'MAIL_MAILER', 'MAIL_HOST', 'MAIL_PORT', 'MAIL_USERNAME', 'MAIL_PASSWORD', 'MAIL_ENCRYPTION', 'MAIL_FROM_ADDRESS', 'MAIL_FROM_NAME',
        'AWS_ACCESS_KEY_ID', 'AWS_SECRET_ACCESS_KEY', 'AWS_DEFAULT_REGION', 'AWS_BUCKET', 'AWS_URL', 'AWS_ENDPOINT', 'AWS_USE_PATH_STYLE_ENDPOINT',
        'PUSHER_APP_ID', 'PUSHER_APP_KEY', 'PUSHER_APP_SECRET', 'PUSHER_APP_CLUSTER', 'PUSHER_HOST', 'PUSHER_PORT', 'PUSHER_SCHEME',
        'LOG_CHANNEL', 'LOG_STACK', 'LOG_LEVEL', 'LOG_DEPRECATIONS_CHANNEL', 'LOG_DAILY_DAYS',
        'FILESYSTEM_DISK', 'FILESYSTEM_DRIVER', 'FILESYSTEM_CLOUD',
        'MEMCACHED_HOST', 'MEMCACHED_PORT', 'MEMCACHED_USERNAME', 'MEMCACHED_PASSWORD',
        'VITE_APP_NAME', 'VITE_APP_URL',
    ];

    /**
     * @param  list<string>  $args
     */
    public function __construct(
        private readonly string $driverName,
        private readonly string $binary,
        private readonly array $args,
        private readonly int $timeout,
    ) {}

    public function generate(
        string $systemPrompt,
        string $userPrompt,
        ?string $workingDirectory = null,
        ?\Closure $onProcessStarted = null,
        ?\Closure $onChunk = null,
    ): string {
        $prompt = $systemPrompt === ''
            ? $userPrompt
            : $systemPrompt."\n\n".$userPrompt;

        $streamJson = $this->isClaudeStreamJsonMode();

        // TERM is only relevant when we're using PTY to coax line-buffered
        // output out of a TUI-rendering CLI. In stream-json mode claude
        // emits structured events to stdout itself (already line-flushed
        // and TTY-agnostic), so the only base var we set is the PTY hint.
        $env = $streamJson ? [] : ['TERM' => 'xterm-256color'];

        // Symfony Process always merges $env with the parent process env.
        // Pass false for each Laravel framework key so the inherited value
        // from ai-team's worker is dropped — the target project's .env
        // (loaded by the child Laravel via phpdotenv) then wins.
        foreach (self::FRAMEWORK_ENV_KEYS as $key) {
            $env[$key] = false;
        }

        $process = new Process(
            command: array_merge([$this->binary], $this->args, [$prompt]),
            cwd: $workingDirectory,
            env: $env,
            timeout: $this->timeout,
        );

        $parser = $streamJson ? new ClaudeStreamJsonParser : null;
        $clarificationSignalled = false;

        if ($onChunk !== null) {
            // Surface the actual command at the top of the live panel so
            // misconfigured args (or a claude binary that doesn't support
            // stream-json) are obvious instead of looking like a hang.
            $cmdPreview = $this->binary.' '.implode(' ', array_map(
                static fn (string $a): string => str_contains($a, ' ') ? '"'.$a.'"' : $a,
                $this->args,
            ));
            $modeLabel = $streamJson ? 'stream-json' : 'plain';
            $onChunk(sprintf(
                "[ai-team] %s started (%s mode)\n  %s\n",
                $this->driverName,
                $modeLabel,
                $cmdPreview,
            ), 'out');
        }

        if ($parser !== null) {
            // stream-json: parse stdout (claude's NDJSON event stream).
            // stderr is human-readable diagnostic text — pass it through
            // verbatim with a prefix so it doesn't poison the parser
            // (which would treat each non-JSON stderr line as a passthrough,
            // dirtying the rendered panel) and so genuine claude errors
            // ("unknown option --output-format") become visible.
            $streamer = static function (string $type, string $data) use ($parser, $onChunk, $process, &$clarificationSignalled): void {
                if ($type === Process::ERR) {
                    if ($onChunk !== null && $data !== '') {
                        $lines = preg_split("/\r?\n/", rtrim($data, "\n")) ?: [];
                        foreach ($lines as $ln) {
                            if ($ln === '') {
                                continue;
                            }
                            $onChunk("[stderr] {$ln}\n", 'err');
                        }
                    }

                    return;
                }
                $rendered = $parser->feed($data);
                if ($onChunk !== null && $rendered !== '') {
                    $onChunk($rendered, 'out');
                }

                // Interactive prompt interception: the model invoked a Claude
                // Code tool that blocks on a terminal selection (AskUserQuestion,
                // ExitPlanMode). Headless, no human can answer, so the run would
                // hang until the driver timeout. SIGTERM the process now; the
                // captured question is returned as a needs_clarification result
                // after wait() so the orchestrator routes it to the tracker.
                if (! $clarificationSignalled && $parser->clarificationRequested() !== null) {
                    $clarificationSignalled = true;
                    if ($onChunk !== null) {
                        $onChunk("[ai-team] interactive prompt detected — stopping agent and routing the question to the tracker.\n", 'out');
                    }
                    try {
                        $process->signal(defined('SIGTERM') ? SIGTERM : 15);
                    } catch (\Throwable) {
                        // Process may have already exited; the post-wait branch
                        // still converts the captured question.
                    }
                }
            };
        } elseif ($onChunk !== null) {
            // Plain CLI under PTY: stream raw chunks; consumer strips
            // TUI noise downstream (LiveAgentOutput::stripTerminalNoise).
            $streamer = static function (string $type, string $data) use ($onChunk): void {
                $onChunk($data, $type === Process::ERR ? 'err' : 'out');
            };

            if (Process::isPtySupported()) {
                $process->setPty(true);
            }
        } else {
            $streamer = null;
        }

        $process->start($streamer);

        if ($onProcessStarted !== null) {
            $pid = $process->getPid();
            if ($pid !== null) {
                $onProcessStarted($pid);
            }
        }

        $process->wait();

        // If we SIGTERM'd the process because it tried to ask the human a
        // question through an interactive tool, surface that as the framework's
        // needs_clarification contract rather than treating the stopped process
        // as a failure. The orchestrator posts it to the tracker, and the run
        // resumes once a human replies there.
        if ($parser !== null) {
            $clarification = $parser->clarificationRequested();
            if ($clarification !== null && $clarification !== '') {
                if ($onChunk !== null) {
                    $onChunk("[done] routed to clarification\n", 'out');
                }

                return self::needsClarificationJson($clarification);
            }
        }

        if (! $process->isSuccessful()) {
            throw new RuntimeException(sprintf(
                "CLI driver '%s' (%s) failed: exit=%d stderr=%s",
                $this->driverName,
                $this->binary,
                $process->getExitCode() ?? -1,
                trim($process->getErrorOutput()),
            ));
        }

        if ($parser !== null) {
            // Drain any trailing chunk that was sitting in Symfony's
            // buffer when the process exited (the streamer only fires
            // during wait()).
            $tail = $process->getIncrementalOutput();
            if ($tail !== '') {
                $rendered = $parser->feed($tail);
                if ($onChunk !== null && $rendered !== '') {
                    $onChunk($rendered, 'out');
                }
            }

            $result = $parser->finalResult();
            if ($result === null || $result === '') {
                // No `result` event and no assistant text. Most likely the
                // claude binary doesn't recognise `--output-format
                // stream-json` (older version, different flag name) and
                // exited without streaming anything useful. Surface raw
                // stdout + stderr so the user can diagnose immediately
                // instead of seeing a generic "no output" failure.
                $rawStdout = trim($process->getOutput());
                $rawStderr = trim($process->getErrorOutput());
                $detail = '';
                if ($rawStderr !== '') {
                    $detail .= "\nstderr: ".self::clip($rawStderr, 800);
                }
                if ($rawStdout !== '') {
                    $detail .= "\nstdout: ".self::clip($rawStdout, 800);
                }
                throw new RuntimeException(sprintf(
                    "CLI driver '%s' (%s) returned no assistant text in stream-json output. "
                    .'Check that this claude version supports `--output-format stream-json --verbose`.%s',
                    $this->driverName,
                    $this->binary,
                    $detail,
                ));
            }

            return trim($result);
        }

        return trim($process->getOutput());
    }

    /**
     * Wrap an intercepted interactive question in the orchestrator's
     * `needs_clarification` JSON contract so OutputParser routes it to the
     * tracker exactly as if the agent had emitted it deliberately.
     */
    private static function needsClarificationJson(string $question): string
    {
        return (string) json_encode(
            ['action' => 'needs_clarification', 'question' => $question],
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );
    }

    private static function clip(string $s, int $max): string
    {
        if (strlen($s) <= $max) {
            return $s;
        }

        return substr($s, 0, $max).'…[truncated '.(strlen($s) - $max).' bytes]';
    }

    public function name(): string
    {
        return $this->driverName;
    }

    /**
     * True when configured args opt into claude's structured streaming
     * output. Detect both forms: `--output-format=stream-json` and
     * `--output-format stream-json` (separated args).
     */
    private function isClaudeStreamJsonMode(): bool
    {
        $count = count($this->args);
        for ($i = 0; $i < $count; $i++) {
            $a = (string) $this->args[$i];
            if ($a === '--output-format=stream-json') {
                return true;
            }
            if ($a === '--output-format' && $i + 1 < $count && (string) $this->args[$i + 1] === 'stream-json') {
                return true;
            }
        }

        return false;
    }
}
