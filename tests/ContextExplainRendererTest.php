<?php

declare(strict_types=1);

namespace voku\AgentRecallCompiler\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentRecallCompiler\Rendering\ContextExplainRenderer;

final class ContextExplainRendererTest extends TestCase
{
    public function testOmittedLearningTailDoesNotScaleWithCandidatesConsidered(): void
    {
        $renderer = new ContextExplainRenderer();

        $smallItems = [$this->item('learning-note.rendered', true)];
        $largeItems = $smallItems;
        for ($index = 0; $index < 100; ++$index) {
            $item = $this->item(
                sprintf('learning-note.omitted.%03d', $index),
                false,
                'context_budget',
            );
            if ($index < 5) {
                $smallItems[] = $item;
            }
            $largeItems[] = $item;
        }

        $small = $renderer->render($smallItems);
        $large = $renderer->render($largeItems);

        self::assertStringNotContainsString('### learning-note.rendered', $large, 'a selected precedent is stated under "Relevant Learning Precedents"');
        self::assertStringContainsString('**Relevant Learning Precedents**: 1 selected Learning precedent entry', $large);
        self::assertStringContainsString('**context_budget**: 5', $small);
        self::assertStringContainsString('**context_budget**: 100', $large);
        self::assertStringContainsString('selection-report.json.context_explain', $large);
        self::assertStringNotContainsString('learning-note.omitted.099', $large);
        self::assertLessThan(32, strlen($large) - strlen($small));
    }

    public function testDynamicActiveGuidanceIdsCollapseIntoOneBoundedReason(): void
    {
        $markdown = (new ContextExplainRenderer())->render([
            $this->item('learning-note.first', false, 'covered_by_active_guidance:proposal.active.001'),
            $this->item('learning-note.second', false, 'covered_by_active_guidance:proposal.active.002'),
        ]);

        self::assertStringContainsString('**covered_by_active_guidance**: 2', $markdown);
        self::assertStringNotContainsString('proposal.active.001', $markdown);
        self::assertStringNotContainsString('proposal.active.002', $markdown);
    }

    public function testGuidanceExcludedAsIrrelevantCollapsesButOtherExclusionsStayVisible(): void
    {
        $items = [];
        for ($index = 0; $index < 12; ++$index) {
            $items[] = $this->guidanceItem(sprintf('proposal.irrelevant.%02d', $index), 'no_scope_overlap');
        }
        $items[] = $this->guidanceItem('proposal.other.subject', 'no_subject_match');
        $items[] = $this->guidanceItem('proposal.stale.001', 'stale');
        $items[] = $this->guidanceItem('proposal.conflict.001', 'conflicting');

        $markdown = (new ContextExplainRenderer())->render($items);

        self::assertStringContainsString('**no_scope_overlap**: 12', $markdown);
        self::assertStringContainsString('**no_subject_match**: 1', $markdown);
        self::assertStringNotContainsString('proposal.irrelevant.11', $markdown);
        self::assertStringContainsString('### proposal.stale.001', $markdown);
        self::assertStringContainsString('- **Why not**: stale', $markdown);
        self::assertStringContainsString('### proposal.conflict.001', $markdown);
    }

    public function testGuidanceAlreadyLoadedThroughItsCanonicalHomeIsCountedByReason(): void
    {
        $markdown = (new ContextExplainRenderer())->render([
            $this->guidanceItem('proposal.loaded.001', 'canonical_home_loaded'),
            $this->guidanceItem('proposal.loaded.002', 'canonical_home_loaded'),
            $this->guidanceItem('proposal.irrelevant.001', 'no_scope_overlap'),
        ]);

        self::assertStringContainsString('### Omitted Guidance (not relevant to this task, or already loaded)', $markdown);
        self::assertStringContainsString('- **Omitted from runtime context**: 3', $markdown);
        self::assertStringContainsString('**canonical_home_loaded**: 2', $markdown);
        self::assertStringContainsString('**no_scope_overlap**: 1', $markdown);
        self::assertStringNotContainsString('### proposal.loaded.001', $markdown);
        self::assertSame(1, substr_count($markdown, '### Omitted Guidance'));
    }

    public function testOnlyIrrelevantGuidanceKeepsTheExistingOmittedGuidanceHeading(): void
    {
        $markdown = (new ContextExplainRenderer())->render([$this->guidanceItem('proposal.irrelevant.001', 'no_scope_overlap')]);

        self::assertStringContainsString('### Omitted Guidance (not relevant to this task)' . "\n", $markdown);
        self::assertStringNotContainsString('canonical_home_loaded', $markdown);
    }

    public function testEveryExclusionForCauseStaysRenderedPerItem(): void
    {
        $reasons = ['inactive', 'stale', 'superseded', 'conflicting', 'rejected', 'invalid_schema'];
        $items = array_map(fn (string $reason): array => $this->guidanceItem('proposal.' . $reason, $reason), $reasons);

        foreach ([(new ContextExplainRenderer())->render($items), (new ContextExplainRenderer())->renderForReviewer($items)] as $markdown) {
            foreach ($reasons as $reason) {
                self::assertStringContainsString('### proposal.' . $reason . "\n", $markdown);
                self::assertStringContainsString('- **Why not**: ' . $reason, $markdown);
            }
            self::assertStringNotContainsString('### Omitted Guidance', $markdown);
        }
    }

    public function testSelectedPrecedentAndNavigationStatusAreCountedOnceWithTheirSectionAndAuthority(): void
    {
        $markdown = (new ContextExplainRenderer())->render([
            $this->item('learning-note.one', true),
            $this->item('learning-note.two', true),
            $this->navigationStatusItem('docs'),
            $this->navigationStatusItem('src/Output'),
        ]);

        self::assertStringNotContainsString('### learning-note.one', $markdown);
        self::assertStringNotContainsString('### docs', $markdown);
        self::assertStringContainsString(
            '- **Relevant Learning Precedents**: 2 selected Learning precedent entries stated in that section (authority `learning_precedent`; use `historical_precedent_not_instruction`); per-entry provenance remains in `selection-report.json.context_explain`.',
            $markdown,
        );
        self::assertStringContainsString(
            '- **Indexed Navigation Availability**: 2 navigation status entries stated in that section (authority `derived_navigation`; use `inspect_source_before_asserting_symbol_facts`); per-entry provenance remains in `selection-report.json.context_explain`.',
            $markdown,
        );
    }

    public function testBuilderKeepsSelectedSourceProvenancePerItemWhileReviewerCountsIt(): void
    {
        $items = [
            $this->selectedItem('guidance:proposal.active', 'guidance_decision', 'proposal.active', 'verified'),
            $this->selectedItem('command:composer-ci', 'repository_command', 'composer ci', 'verified'),
            $this->selectedItem('map-blind-spot:1', 'map_blind_spot', 'src/Foo.php:42', 'unknown'),
            $this->selectedItem('runtime:php', 'runtime_constraint', 'PHP runtime constraint ^8.3', 'verified'),
            $this->selectedItem('project-document:adr-7', 'project_document', 'docs/adr/0007.md', 'verified'),
            $this->guidanceItem('proposal.stale', 'stale'),
        ];

        $builder = (new ContextExplainRenderer())->render($items);
        $reviewer = (new ContextExplainRenderer())->renderForReviewer($items);

        self::assertStringContainsString('### proposal.active', $builder);
        self::assertStringContainsString('### composer ci', $builder);
        self::assertStringNotContainsString('counted for review', $builder);

        self::assertStringNotContainsString('### proposal.active', $reviewer);
        self::assertStringNotContainsString('### composer ci', $reviewer);
        self::assertStringContainsString('### Selected-Source Provenance (counted for review)', $reviewer);
        self::assertStringContainsString('- **Counted**: 2', $reviewer);
        self::assertStringContainsString('- **guidance_decision**: 1', $reviewer);
        self::assertStringContainsString('- **repository_command**: 1', $reviewer);
        self::assertStringContainsString('selection-report.json.context_explain', $reviewer);
        self::assertStringContainsString('### src/Foo.php:42' . "\n" . '- **State**: UNKNOWN', $reviewer);
        self::assertStringContainsString('### proposal.stale', $reviewer);
        self::assertStringContainsString('### PHP runtime constraint ^8.3', $reviewer);
        self::assertStringContainsString('### docs/adr/0007.md', $reviewer);
    }

    /**
     * @return array{
     *     id: string, kind: string, what: string, why: string, how: string, authority: string,
     *     use: string, state: string, selected: bool, source_ref: string|null, evidence_ids: list<string>
     * }
     */
    private function navigationStatusItem(string $path): array
    {
        return [
            'id' => 'navigation-status:' . $path,
            'kind' => 'navigation_status',
            'what' => $path,
            'why' => 'Map navigation status: missing',
            'how' => 'Agent-map reported a status for this declared path.',
            'authority' => 'derived_navigation',
            'use' => 'inspect_source_before_asserting_symbol_facts',
            'state' => 'unknown',
            'selected' => true,
            'source_ref' => '/repo/.agent-loop/map/php-symbols.json',
            'evidence_ids' => [],
        ];
    }

    /**
     * @return array{
     *     id: string, kind: string, what: string, why: string, how: string, authority: string,
     *     use: string, state: string, selected: bool, source_ref: string|null, evidence_ids: list<string>
     * }
     */
    private function selectedItem(string $id, string $kind, string $what, string $state): array
    {
        return [
            'id' => $id,
            'kind' => $kind,
            'what' => $what,
            'why' => 'Selected for the current task.',
            'how' => 'Deterministic selection.',
            'authority' => 'project_metadata',
            'use' => 'verification_candidate',
            'state' => $state,
            'selected' => true,
            'source_ref' => null,
            'evidence_ids' => [],
        ];
    }

    /**
     * @return array{
     *     id: string, kind: string, what: string, why: string, how: string, authority: string,
     *     use: string, state: string, selected: bool, source_ref: string|null,
     *     evidence_ids: list<string>, why_not: string
     * }
     */
    private function guidanceItem(string $id, string $whyNot): array
    {
        return [
            'id' => 'guidance:' . $id,
            'kind' => 'guidance_decision',
            'what' => $id,
            'why' => 'RecallDecisionEngine evaluated this guidance for the current task.',
            'how' => 'Deterministic guidance eligibility and task-scope selection.',
            'authority' => 'guidance_selection',
            'use' => 'excluded_guidance_do_not_apply',
            'state' => 'verified',
            'selected' => false,
            'source_ref' => null,
            'evidence_ids' => [],
            'why_not' => $whyNot,
        ];
    }

    /**
     * @return array{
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
     * }
     */
    private function item(string $id, bool $selected, ?string $whyNot = null): array
    {
        return [
            'id' => 'learning-precedent:' . $id,
            'kind' => 'learning_precedent',
            'what' => $id,
            'why' => 'Deterministic LearningNote relevance: tag_match.',
            'how' => 'LearningNoteRecallProvider exact path-scope/tag selection over the Learning-owned read projection.',
            'authority' => 'learning_precedent',
            'use' => $selected ? 'historical_precedent_not_instruction' : 'machine_fact_only',
            'state' => 'verified',
            'selected' => $selected,
            'source_ref' => 'agent-learning:' . $id,
            'evidence_ids' => ['finding.real.001'],
            ...($whyNot === null ? [] : ['why_not' => $whyNot]),
        ];
    }
}
