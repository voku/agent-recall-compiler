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
     * Guidance whose applied text the briefing already loads through its canonical home
     * (repository memory or a scoped project document) is counted, not repeated.
     */
    private const string CANONICAL_HOME_LOADED = 'canonical_home_loaded';

    /**
     * Selected kinds that carry a binding source (an ADR or project instruction, a runtime
     * constraint); the reviewer rendering keeps them per item even when VERIFIED.
     */
    private const array BINDING_KINDS = ['project_document', 'runtime_constraint'];

    /**
     * Selected entries whose fact a briefing section already states, keyed by kind:
     * the section that states it and what one entry is called there.
     */
    private const array STATED_ELSEWHERE = [
        'learning_finding' => ['Validated Findings on These Paths', 'offered Finding'],
        'learning_precedent' => ['Relevant Learning Precedents', 'selected Learning precedent'],
        'navigation_status' => ['Indexed Navigation Availability', 'navigation status'],
    ];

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
        return $this->renderItems($items, false);
    }

    /**
     * The reviewer rendering of the same entries. It also counts entries that are plain
     * provenance of a selected source (selected and VERIFIED, not a binding project document
     * or runtime constraint); every entry that reports an exclusion for cause or an unknown,
     * inferred or blocked state stays rendered per item.
     *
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
    public function renderForReviewer(array $items): string
    {
        return $this->renderItems($items, true);
    }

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
    private function renderItems(array $items, bool $countSelectedProvenance): string
    {
        // Their own section already says how many Findings the budget left out, or why there are none.
        $items = array_values(array_filter(
            $items,
            static fn (array $item): bool => $item['selected'] || !in_array($item['kind'], ['learning_finding', 'learning_finding_status'], true),
        ));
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
        /** @var array<string, array{count: int, authority: array<string, true>, use: array<string, true>}> $statedElsewhere */
        $statedElsewhere = [];
        /** @var array<string, int> $countedSelectedProvenance */
        $countedSelectedProvenance = [];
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

            if ($item['selected'] && isset(self::STATED_ELSEWHERE[$item['kind']])) {
                $kind = $item['kind'];
                $statedElsewhere[$kind] ??= ['count' => 0, 'authority' => [], 'use' => []];
                ++$statedElsewhere[$kind]['count'];
                $statedElsewhere[$kind]['authority'][$item['authority']] = true;
                $statedElsewhere[$kind]['use'][$item['use']] = true;

                continue;
            }

            if ($countSelectedProvenance && $item['selected'] && $item['state'] === 'verified' && !in_array($item['kind'], self::BINDING_KINDS, true)) {
                $countedSelectedProvenance[$item['kind']] = ($countedSelectedProvenance[$item['kind']] ?? 0) + 1;

                continue;
            }

            if ($item['kind'] === 'guidance_decision' && !$item['selected'] && in_array($item['why_not'] ?? null, [...self::IRRELEVANT_GUIDANCE_REASONS, self::CANONICAL_HOME_LOADED], true)) {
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
            $canonicalHomeLoaded = isset($omittedIrrelevantGuidance[self::CANONICAL_HOME_LOADED]);
            $lines[] = $canonicalHomeLoaded && count($omittedIrrelevantGuidance) > 1
                ? '### Omitted Guidance (not relevant to this task, or already loaded)'
                : ($canonicalHomeLoaded ? '### Omitted Guidance (already loaded)' : '### Omitted Guidance (not relevant to this task)');
            $lines[] = '- **Omitted from runtime context**: ' . array_sum($omittedIrrelevantGuidance);
            if ($canonicalHomeLoaded) {
                $lines[] = '- **Already loaded**: `' . self::CANONICAL_HOME_LOADED . '` guidance was applied to a canonical home (repository memory or a project document) whose exact content this briefing already loads.';
            }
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

        if ($statedElsewhere !== []) {
            ksort($statedElsewhere, SORT_STRING);
            $lines[] = '### Provenance Stated Elsewhere in This Briefing';
            foreach ($statedElsewhere as $kind => $stated) {
                [$section, $entry] = self::STATED_ELSEWHERE[$kind];
                $lines[] = sprintf(
                    '- **%s**: %d %s entr%s stated in that section (authority %s; use %s); per-entry provenance remains in `selection-report.json.context_explain`.',
                    $section,
                    $stated['count'],
                    $entry,
                    $stated['count'] === 1 ? 'y' : 'ies',
                    $this->codeList($stated['authority']),
                    $this->codeList($stated['use']),
                );
            }
            $lines[] = '';
        }

        if ($countedSelectedProvenance !== []) {
            ksort($countedSelectedProvenance, SORT_STRING);
            $lines[] = '### Selected-Source Provenance (counted for review)';
            $lines[] = '- **Counted**: ' . array_sum($countedSelectedProvenance);
            $lines[] = '- **Reason**: plain provenance of sources this compilation selected (selected, state VERIFIED); project documents, runtime constraints and entries that report a conflict, an exclusion for cause or an unknown, inferred or blocked state stay rendered per entry above.';
            $lines[] = '- **Durable detail**: the builder briefing `system.md` renders each entry; complete per-entry provenance remains in `selection-report.json.context_explain`.';
            foreach ($countedSelectedProvenance as $kind => $count) {
                $lines[] = '- **' . $kind . '**: ' . $count;
            }
            $lines[] = '';
        }

        return rtrim(implode("\n", $lines));
    }

    /** @param array<string, true> $values */
    private function codeList(array $values): string
    {
        $names = array_keys($values);
        sort($names, SORT_STRING);

        return implode(', ', array_map(static fn (string $value): string => '`' . $value . '`', $names));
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
