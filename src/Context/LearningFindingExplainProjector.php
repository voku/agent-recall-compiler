<?php

declare(strict_types=1);

namespace voku\AgentRecallCompiler\Context;

/**
 * Explains every `learning_finding` fact: which path offered it and why it was or was not rendered.
 *
 * `verified` is the provenance claim: the owner has this open Finding, and its scope matches the task. Whether its
 * conclusion still holds is not part of the claim; the briefing section says that nobody checked it again.
 *
 * @phpstan-import-type LearningExplainItem from LearningPrecedentExplainProjector
 */
final readonly class LearningFindingExplainProjector
{
    /**
     * @param list<array<string, mixed>> $facts
     * @return list<LearningExplainItem>
     */
    public function project(array $facts): array
    {
        $items = [];
        foreach ($facts as $fact) {
            $payload = is_array($fact['payload'] ?? null) ? $fact['payload'] : [];
            if (($fact['type'] ?? null) === 'learning_finding_status') {
                $items[] = [
                    'id' => 'learning-finding:unavailable',
                    'kind' => 'learning_finding_status',
                    'what' => 'Validated Findings',
                    'why' => 'The task names paths, so open Findings could have been offered.',
                    'how' => 'LearningFindingRecallProvider read of LearningCatalog::openValidatedFindings() failed.',
                    'authority' => 'learning_finding',
                    'use' => 'machine_fact_only',
                    'state' => 'unknown',
                    'selected' => false,
                    'source_ref' => 'agent-learning:findings',
                    'evidence_ids' => [],
                    'why_not' => is_string($payload['reason'] ?? null) ? $payload['reason'] : 'unavailable',
                ];
            }
            if (($fact['type'] ?? null) !== 'learning_finding') {
                continue;
            }
            $findingId = is_string($payload['finding_id'] ?? null) ? $payload['finding_id'] : 'unknown';
            $render = ($payload['render'] ?? null) === true;
            $whyNot = $payload['omission_reason'] ?? null;

            $items[] = [
                'id' => 'learning-finding:' . $findingId,
                'kind' => 'learning_finding',
                'what' => $findingId,
                'why' => 'Scope match on ' . $this->list($payload['matching_finding_scope'] ?? null)
                    . '; rank ' . (is_int($payload['rank'] ?? null) ? $payload['rank'] : 0)
                    . ' by words shared with the task: ' . $this->list($payload['shared_words'] ?? null) . '.',
                'how' => 'LearningFindingRecallProvider path-scope selection over LearningCatalog::openValidatedFindings(); shared words only order the matches.',
                'authority' => 'learning_finding',
                'use' => $render ? 'historical_observation_not_instruction' : 'machine_fact_only',
                'state' => 'verified',
                'selected' => $render,
                'source_ref' => is_string($fact['source_ref'] ?? null) ? $fact['source_ref'] : null,
                'evidence_ids' => [$findingId],
                'subject_id' => $findingId,
                ...(is_string($whyNot) ? ['why_not' => $whyNot] : []),
            ];
        }
        usort($items, static fn (array $left, array $right): int => $left['id'] <=> $right['id']);

        return $items;
    }

    private function list(mixed $value): string
    {
        $entries = is_array($value) ? array_values(array_filter($value, 'is_string')) : [];

        return $entries === [] ? 'none' : implode(', ', $entries);
    }
}
