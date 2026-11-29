<?php

declare(strict_types=1);

namespace voku\AgentRecallCompiler\Rendering;

final readonly class ContextExplainRenderer
{
    /**
     * Exclusions that only say "this guidance does not concern the task". Every other
     * exclusion reason (stale, superseded, conflicting, rejected, invalid_schema, ...)
     * is evidence the agent may need and stays rendered per item.
     */
    private const array IRRELEVANT_GUIDANCE_REASONS = ['no_scope_overlap', 'no_subject_match'];

    /**
     * @param list<array{
     *     id: string,
     *     kind: string,
     *     what: string,
     *     why: string,
     *     how: string,
     *     authority: string,
     *     use: string,
     *     state: string,
     *     selected: bool,
     *     source_ref: string|null,
     *     evidence_ids: list<string>,
     *     why_not?: string
     * }> $items
     */
    public function render(array $items): string
    {
        if ($items === []) {
            return '';
        }

        $lines = [
            '## Context Explain Plan',
            '',
            'These explanations describe **context provenance**, not the implementing agent\'s rationale. Use them to understand why Recall exposed a source, how that relevance was derived, what authority it carries, and what the source may be used for.',
            'The **State** classifies the provenance claim shown here; `VERIFIED` does not mean every statement inside the referenced source is automatically correct.',
            '',
        ];

        /** @var array<string, int> $omittedProjectCapabilities */
        $omittedProjectCapabilities = [];
        /** @var array<string, int> $omittedLearningPrecedents */
        $omittedLearningPrecedents = [];
        /** @var array<string, int> $omittedIrrelevantGuidance */
        $omittedIrrelevantGuidance = [];
        /** @var array<string, int> $omittedMapCandidates */
        $omittedMapCandidates = [];
        foreach ($items as $item) {
            // Each omitted candidate is already listed with its reason under "Repository Edit Context";
            // repeating it here as a full provenance block grows the prompt with every candidate considered.
            if ($item['kind'] === 'map_omission' && !$item['selected']) {
                $reason = $this->omissionReason($item['why_not'] ?? null);
                $omittedMapCandidates[$reason] = ($omittedMapCandidates[$reason] ?? 0) + 1;

                continue;
            }

            if (!$item['selected'] && $this->isOmittableProjectCapability($item['kind'])) {
                $omittedProjectCapabilities[$item['kind']] = ($omittedProjectCapabilities[$item['kind']] ?? 0) + 1;

                continue;
            }

            if ($item['kind'] === 'guidance_decision' && !$item['selected'] && in_array($item['why_not'] ?? null, self::IRRELEVANT_GUIDANCE_REASONS, true)) {
                $reason = (string) $item['why_not'];
                $omittedIrrelevantGuidance[$reason] = ($omittedIrrelevantGuidance[$reason] ?? 0) + 1;

                continue;
            }

            if ($item['kind'] === 'learning_precedent' && !$item['selected']) {
                $reason = $this->omissionReason($item['why_not'] ?? null);
                $omittedLearningPrecedents[$reason] = ($omittedLearningPrecedents[$reason] ?? 0) + 1;

                continue;
            }

            $lines[] = '### ' . $item['what'];
            $lines[] = '- **State**: ' . strtoupper($item['state']);
            $lines[] = '- **Selected**: ' . ($item['selected'] ? 'yes' : 'no');
            $lines[] = '- **Why**: ' . $item['why'];
            $lines[] = '- **How**: ' . $item['how'];
            $lines[] = '- **Authority**: ' . $item['authority'];
            $lines[] = '- **Use**: ' . $item['use'];
            if (isset($item['why_not']) && $item['why_not'] !== '') {
                $lines[] = '- **Why not**: ' . $item['why_not'];
            }
            if ($item['source_ref'] !== null && $item['source_ref'] !== '') {
                $lines[] = '- **Source**: ' . $item['source_ref'];
            }
            if ($item['evidence_ids'] !== []) {
                $lines[] = '- **Evidence IDs**: ' . implode(', ', $item['evidence_ids']);
            }
            $lines[] = '';
        }

        if ($omittedProjectCapabilities !== []) {
            ksort($omittedProjectCapabilities, SORT_STRING);
            $lines[] = '### Omitted Project Capabilities';
            $lines[] = '- **Omitted from runtime context**: ' . array_sum($omittedProjectCapabilities);
            $lines[] = '- **Reason**: not referenced by the current task contract or validation.';
            $lines[] = '- **Durable detail**: complete per-capability provenance remains in `selection-report.json.context_explain`.';
            foreach ($omittedProjectCapabilities as $kind => $count) {
                $lines[] = '- **' . $kind . '**: ' . $count;
            }
            $lines[] = '';
        }

        if ($omittedIrrelevantGuidance !== []) {
            ksort($omittedIrrelevantGuidance, SORT_STRING);
            $lines[] = '### Omitted Guidance (not relevant to this task)';
            $lines[] = '- **Omitted from runtime context**: ' . array_sum($omittedIrrelevantGuidance);
            $lines[] = '- **Durable detail**: complete per-guidance provenance remains in `selection-report.json.context_explain`.';
            foreach ($omittedIrrelevantGuidance as $reason => $count) {
                $lines[] = '- **' . $reason . '**: ' . $count;
            }
            $lines[] = '';
        }

        if ($omittedMapCandidates !== []) {
            ksort($omittedMapCandidates, SORT_STRING);
            $lines[] = '### Omitted Edit-Context Candidates';
            $lines[] = '- **Omitted from runtime context**: ' . array_sum($omittedMapCandidates);
            $lines[] = '- **State**: UNKNOWN; considered by agent-map while bounding edit context, not inspected. Investigate a candidate before asserting it is unaffected.';
            $lines[] = '- **Listed**: each omitted symbol and its reason appears under "Repository Edit Context" > "Omitted Context".';
            $lines[] = '- **Durable detail**: complete per-candidate provenance remains in `selection-report.json.context_explain`.';
            foreach ($omittedMapCandidates as $reason => $count) {
                $lines[] = '- **' . $reason . '**: ' . $count;
            }
            $lines[] = '';
        }

        if ($omittedLearningPrecedents !== []) {
            ksort($omittedLearningPrecedents, SORT_STRING);
            $lines[] = '### Omitted Learning Precedents';
            $lines[] = '- **Omitted from runtime context**: ' . array_sum($omittedLearningPrecedents);
            $lines[] = '- **Durable detail**: complete per-precedent provenance remains in `selection-report.json.context_explain`.';
            foreach ($omittedLearningPrecedents as $reason => $count) {
                $lines[] = '- **' . $reason . '**: ' . $count;
            }
            $lines[] = '';
        }

        return rtrim(implode("\n", $lines));
    }

    private function isOmittableProjectCapability(string $kind): bool
    {
        return in_array($kind, [
            'repository_command',
            'tool_presence',
            'configuration_anchor',
            'ci_anchor',
        ], true);
    }

    private function omissionReason(?string $reason): string
    {
        if ($reason === null || trim($reason) === '') {
            return 'unspecified';
        }

        $reason = trim($reason);
        if (str_starts_with($reason, 'covered_by_active_guidance:')) {
            return 'covered_by_active_guidance';
        }

        return $reason;
    }
}
