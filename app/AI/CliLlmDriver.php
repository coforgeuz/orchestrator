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
        // and TTY-agnostic), so we leave the env alone.
        $env = $streamJson ? null : ['TERM' => 'xterm-256color'];

        $process = new Process(
            command: array_merge([$this->binary], $this->args, [$prompt]),
            cwd: $workingDirectory,
            env: $env,
            timeout: $this->timeout,
        );

        $parser = $streamJson ? new ClaudeStreamJsonParser : null;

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
            $streamer = static function (string $type, string $data) use ($parser, $onChunk): void {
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
