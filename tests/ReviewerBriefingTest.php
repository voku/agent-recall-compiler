<?php

declare(strict_types=1);

namespace voku\AgentRecallCompiler\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentRecallCompiler\Context\ContextExplainProjector;
use voku\AgentRecallCompiler\Context\LearningPrecedentExplainProjector;
use voku\AgentRecallCompiler\Rendering\CompiledBriefingRenderer;
use voku\AgentRecallCompiler\Tests\Support\BriefingSizeFixture;

/**
 * Builder and reviewer briefings of one compile result (voku/agent-loop#1868).
 *
 * @internal
 */
final class ReviewerBriefingTest extends TestCase
{
    private const string EXPLAIN_HEADING = "\n\n## Context Explain Plan\n";

    public function testBuilderBriefingIsByteIdenticalToThePreviousRenderingApartFromCountedExplainEntries(): void
    {
        $before = (string) file_get_contents(__DIR__ . '/fixtures/briefing-size/system.before.md');
        $after = $this->builder();

        [$beforePrefix, $beforeExplain] = explode(self::EXPLAIN_HEADING, $before, 2);
        [$afterPrefix, $afterExplain] = explode(self::EXPLAIN_HEADING, $after, 2);
        self::assertSame($beforePrefix, $afterPrefix, 'everything before the Context Explain Plan, every Learning precedent in full included, is unchanged');

        $beforeBlocks = $this->blocks($beforeExplain, '### ');
        $afterBlocks = $this->blocks($afterExplain, '### ');
        self::assertSame(
            ['proposal.gateway.loaded', 'Bound retries with exponential backoff', 'docs', 'Omitted Guidance (not relevant to this task)'],
            array_keys(array_diff_key($beforeBlocks, $afterBlocks)),
            'only the canonical_home_loaded guidance, the selected precedent and the navigation status are no longer rendered per item',
        );
        self::assertSame(
            ['Omitted Guidance (not relevant to this task, or already loaded)', 'Provenance Stated Elsewhere in This Briefing'],
            array_keys(array_diff_key($afterBlocks, $beforeBlocks)),
        );
        foreach (array_intersect_key($beforeBlocks, $afterBlocks) as $heading => $block) {
            self::assertSame(rtrim($block), rtrim($afterBlocks[$heading]), $heading);
        }
    }

    public function testReviewerBriefingKeepsTheTaskAndEverythingBindingUnchanged(): void
    {
        $builder = $this->builder();
        $reviewer = $this->reviewer();

        self::assertSame(array_slice(explode("\n", $builder), 0, 2), array_slice(explode("\n", $reviewer), 0, 2), 'title and compilation identity');

        $builderSections = $this->blocks($this->withoutHeader($builder), '## ');
        $pointer = "> Navigation facts, repository edit context and search candidates are left out of this reviewer briefing; they are in the builder briefing `system.md` and in `facts.json`.\n\n";
        self::assertSame(1, substr_count($reviewer, $pointer));
        $reviewerSections = $this->blocks($this->withoutHeader(str_replace($pointer, '', $reviewer)), '## ');
        foreach ([
            'Task Description',
            'Declared Task Scope',
            'Acceptance Criteria',
            'Behavior Anchors',
            'Evidence Discipline',
            'Explicit Non-Goals',
            'Repository Global Memory (`MEMORY.md`)',
            'Gateway',
            'Indexed Navigation Availability',
            'Scoped Project Documents',
            'Selected Active Guidance',
            'Selected Hard Constraints',
            'Past Rejected Proposals (Warnings)',
            'Outcome-Driven Warnings',
        ] as $heading) {
            self::assertArrayHasKey($heading, $builderSections);
            self::assertArrayHasKey($heading, $reviewerSections);
            self::assertSame($builderSections[$heading], $reviewerSections[$heading], $heading);
        }

        $shortened = ['Navigation Facts', 'Repository Edit Context', 'Relevant Learning Precedents', 'Context Explain Plan'];
        foreach (array_diff_key($builderSections, array_flip($shortened)) as $heading => $section) {
            self::assertSame($section, $reviewerSections[$heading] ?? null, 'no other section is shortened: ' . $heading);
        }

        $builderExplain = $this->blocks(explode(self::EXPLAIN_HEADING, $builder, 2)[1], '### ');
        $reviewerExplain = $this->blocks(explode(self::EXPLAIN_HEADING, $reviewer, 2)[1], '### ');
        foreach (['proposal.gateway.stale', 'proposal.gateway.conflict', 'src/Gateway/Retry.php:42', 'docs/adr/0007-retries.md', 'Omitted Guidance (not relevant to this task, or already loaded)', 'Provenance Stated Elsewhere in This Briefing'] as $heading) {
            self::assertSame(rtrim($builderExplain[$heading]), rtrim($reviewerExplain[$heading]), $heading);
        }
    }

    public function testReviewerBriefingShortensOnlyMaterialThatServesBuilding(): void
    {
        $builder = $this->builder();
        $reviewer = $this->reviewer();

        $lines = explode("\n", $reviewer);
        self::assertStringStartsWith('> **Reviewer rendering** of the same compilation', $lines[2]);
        self::assertStringContainsString('navigation facts, repository edit context and search candidates', $lines[2]);
        self::assertStringContainsString('`system.md`', $lines[3]);
        self::assertStringContainsString('`selection-report.json`', $lines[3]);

        foreach (['## Navigation Facts', '## Repository Edit Context', '// retry loop', '- **Context**: A previous gateway', '- **Failed approach from prior case**'] as $builderOnly) {
            self::assertStringContainsString($builderOnly, $builder);
            self::assertStringNotContainsString($builderOnly, $reviewer);
        }
        self::assertSame(1, substr_count($reviewer, '> Navigation facts, repository edit context and search candidates are left out of this reviewer briefing'));

        self::assertStringContainsString(
            '- **Bound retries with exponential backoff** (`learning-note.gateway.backoff`); why relevant: `scope_match`; prior case guidance: Cap retries and back off exponentially.',
            $reviewer,
        );
        self::assertStringContainsString("### Omitted Learning Precedents\n- **Omitted from full precedent prose**: 1", $reviewer);

        self::assertStringContainsString('### proposal.gateway.retry', $builder);
        self::assertStringNotContainsString('### proposal.gateway.retry', $reviewer);
        self::assertStringContainsString("### Selected-Source Provenance (counted for review)\n- **Counted**: 2", $reviewer);
        self::assertStringContainsString('- **guidance_decision**: 1', $reviewer);
        self::assertStringContainsString('- **map_slice**: 1', $reviewer);

        self::assertLessThan(mb_strlen($builder), mb_strlen($reviewer));
    }

    public function testFixtureHoldsEveryItemTheReviewerBriefingMustKeepOrShorten(): void
    {
        $builder = $this->builder();

        foreach ([
            '## Selected Active Guidance', '### Constraint: constraint.gateway.retry-limit', '### Rejection: proposal.gateway.infinite',
            '⚠️ Guidance proposal.gateway.retry was ignored', '## Indexed Navigation Availability', '## Navigation Facts',
            '### Bound retries with exponential backoff', '- **Why not**: stale', '- **Why not**: conflicting', '**canonical_home_loaded**: 1',
            '**Indexed Navigation Availability**: 1 navigation status entry',
        ] as $expected) {
            self::assertStringContainsString($expected, $builder);
        }
    }

    private function builder(): string
    {
        return (new CompiledBriefingRenderer())->renderBuilder(
            BriefingSizeFixture::task(),
            BriefingSizeFixture::memory(),
            BriefingSizeFixture::result(),
            null,
            BriefingSizeFixture::facts(),
            BriefingSizeFixture::BUNDLE_DIGEST,
            $this->contextExplain(),
        );
    }

    private function reviewer(): string
    {
        return (new CompiledBriefingRenderer())->renderReviewer(
            BriefingSizeFixture::task(),
            BriefingSizeFixture::memory(),
            BriefingSizeFixture::result(),
            null,
            BriefingSizeFixture::facts(),
            BriefingSizeFixture::BUNDLE_DIGEST,
            $this->contextExplain(),
        );
    }

    /**
     * The same projection CompileCommand records in selection-report.json.
     *
     * @return list<array{id: string, kind: string, what: string, why: string, how: string, authority: string, use: string, state: string, selected: bool, source_ref: string|null, evidence_ids: list<string>, why_not?: string}>
     */
    private function contextExplain(): array
    {
        $facts = BriefingSizeFixture::facts();
        $result = BriefingSizeFixture::result();
        $items = (new ContextExplainProjector())->project(BriefingSizeFixture::task(), $facts, $result);
        array_push($items, ...(new LearningPrecedentExplainProjector())->project($facts, $result));
        usort($items, static fn (array $left, array $right): int => $left['id'] <=> $right['id']);

        return $items;
    }

    /** Drops the header block (title, identity and reviewer lines) so sections compare alone. */
    private function withoutHeader(string $markdown): string
    {
        return substr($markdown, (int) strpos($markdown, "\n## "));
    }

    /** @return array<string, string> heading => block text, for blocks that start with $marker at a line start */
    private function blocks(string $markdown, string $marker): array
    {
        $blocks = [];
        foreach (preg_split('/^(?=' . preg_quote($marker, '/') . ')/m', $markdown) ?: [] as $block) {
            if (!str_starts_with($block, $marker)) {
                continue;
            }
            $heading = substr(strtok($block, "\n") ?: '', strlen($marker));
            self::assertArrayNotHasKey($heading, $blocks, 'duplicate heading in fixture: ' . $heading);
            $blocks[$heading] = $block;
        }

        return $blocks;
    }
}
