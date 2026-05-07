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
            : $systemPrompt . "\n\n" . $userPrompt;

        $process = new Process(
            command: array_merge([$this->binary], $this->args, [$prompt]),
            cwd: $workingDirectory,
            timeout: $this->timeout,
        );

        // Stream chunks to the UI's live-output buffer as the CLI emits
        // them. The full output is still captured by Symfony's Process
        // and returned via getOutput() at the end.
        $streamer = $onChunk !== null
            ? static function (string $type, string $data) use ($onChunk): void {
                $onChunk($data, $type === Process::ERR ? 'err' : 'out');
            }
            : null;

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

        return trim($process->getOutput());
    }

    public function name(): string
    {
        return $this->driverName;
    }
}
