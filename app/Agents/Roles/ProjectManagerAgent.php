<?php

declare(strict_types=1);

namespace App\Agents\Roles;

use App\Agents\Agent;
use App\Agents\PlanItem;
use JsonException;
use RuntimeException;

/**
 * The PM is the only role with structured output. It receives the issue
 * (and any prior reviewer comments) and must emit a JSON plan. Parsing,
 * validation, and a JSON-fence tolerance live here so the orchestrator
 * stays naive.
 */
final class ProjectManagerAgent extends Agent
{
    /**
     * @return list<PlanItem>
     */
    public function plan(string $userPrompt, ?string $workingDirectory = null): array
    {
        $raw = $this->execute($userPrompt, $workingDirectory);

        $json = $this->extractJson($raw);

        try {
            $decoded = json_decode($json, associative: true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException(
                "PM agent did not return valid JSON. Output was:\n{$raw}",
                previous: $e,
            );
        }

        $items = data_get($decoded, 'plan');

        if (! is_array($items) || $items === []) {
            throw new RuntimeException(
                "PM agent returned an empty or malformed plan. Output was:\n{$raw}"
            );
        }

        return array_values(array_map(
            static fn (array $item): PlanItem => PlanItem::fromArray($item),
            $items,
        ));
    }

    /**
     * Strip ```json fences if the model added them. Tolerant of either
     * fenced or unfenced output.
     */
    private function extractJson(string $raw): string
    {
        $trimmed = trim($raw);

        if (preg_match('/^```(?:json)?\s*(.+?)\s*```$/s', $trimmed, $m) === 1) {
            return trim($m[1]);
        }

        $start = strpos($trimmed, '{');
        $end   = strrpos($trimmed, '}');

        if ($start !== false && $end !== false && $end > $start) {
            return substr($trimmed, $start, $end - $start + 1);
        }

        return $trimmed;
    }
}
