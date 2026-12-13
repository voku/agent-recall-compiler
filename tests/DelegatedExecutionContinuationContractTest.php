<?php

declare(strict_types=1);

namespace voku\AgentRecallCompiler\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentRecallCompiler\Rendering\OperatingPromptRenderer;

final class DelegatedExecutionContinuationContractTest extends TestCase
{
    public function testL1AndGeneratedL1ShareOneContinuationContract(): void
    {
        $markdown = (new OperatingPromptRenderer())->render([
            $this->fact('production-ready-handoff', 2, 'Create a production-ready handoff.'),
            $this->fact('continue-until-done', 1, 'Continue until observed done evidence exists.'),
        ]);

        self::assertSame(2, substr_count($markdown, 'When the authorized work contains multiple TODOs or milestones'));
        self::assertSame(2, substr_count($markdown, 'internal continuation check'));
        self::assertSame(2, substr_count($markdown, 'PRE_EXISTING'));
        self::assertSame(2, substr_count($markdown, 'NOT_READY_TO_DELEGATE'));
        self::assertSame(2, substr_count($markdown, 'executor completion prose as a claim'));
        self::assertSame(2, substr_count($markdown, 'final developer-facing report as a self-contained account'));
        self::assertSame(2, substr_count($markdown, 'Keep observed evidence, with its source reference, separate from unverified claims.'));
        self::assertSame(2, substr_count($markdown, 'Report a failing, skipped, or missing check as such; do not count it as passed'));
        self::assertSame(2, substr_count($markdown, 'do not supply a motivation or WHY that no evidence records'));
        self::assertStringContainsString('Keep every direct L1 contract below unchanged', $markdown);
    }

    public function testSharedContinuationKeepsLocalBlockersLocalButFinalSuccessStrict(): void
    {
        $markdown = (new OperatingPromptRenderer())->render([
            $this->fact('continue-until-done', 1, 'Execute bounded work.'),
        ]);

        $localBlocker = strpos($markdown, 'A discovered blocker stops only the affected slice');
        $finalEvidence = strpos($markdown, 'Before final success, reconcile it with available authoritative artifacts and evidence');

        self::assertIsInt($localBlocker);
        self::assertIsInt($finalEvidence);
        self::assertLessThan($finalEvidence, $localBlocker);
        self::assertStringContainsString('unless every remaining safe slice is transitively blocked', $markdown);
        self::assertStringContainsString('unresolved required gates still prevent final success', $markdown);
    }

    public function testSlicesGroupRelatedChangesAndThePlanIsCheckedBeforeTheFirstSlice(): void
    {
        $markdown = (new OperatingPromptRenderer())->render([
            $this->fact('production-ready-handoff', 2, 'Create a production-ready handoff.'),
            $this->fact('continue-until-done', 1, 'Continue until observed done evidence exists.'),
        ]);

        // L1 contracts and the L2 meta prompt carry the same slice wording.
        self::assertSame(2, substr_count($markdown, 'A slice groups related changes that are implemented and validated together; it is not a single edit'));
        self::assertSame(2, substr_count($markdown, 'work proceeds slice by slice, not edit by edit'));
        self::assertSame(2, substr_count($markdown, 'the changes it groups'));
        self::assertSame(2, substr_count($markdown, 'Before the first slice, check the slice plan internally'));
        self::assertSame(2, substr_count($markdown, 'every authorized item is assigned to exactly one slice, no slice reaches beyond the approved scope, the order respects dependencies, and each slice has an executable checkpoint'));
        self::assertSame(2, substr_count($markdown, 'Correct the slice plan instead of starting on a flawed one.'));
        // Correcting the plan never becomes a self-made scope or human decision.
        self::assertSame(2, substr_count($markdown, 'If a correct plan would require changing the approved Goal, acceptance criteria, scope, or non-goals, or a human, owner, reviewer, or accepted-risk decision, stop with `HUMAN_DECISION_REQUIRED` / `BLOCKED` and name the decision instead of amending the plan yourself.'));
        self::assertSame(2, substr_count($markdown, 'This check is not approval and must never substitute for a human, owner, reviewer, accepted-risk, scope, or policy decision.'));

        $l1Start = strpos($markdown, '## L1 Operating Contract');
        self::assertIsInt($l1Start);
        // Both the L2 meta prompt and the L1 contract define slices, then check the plan, then validate per slice.
        foreach ([substr($markdown, 0, $l1Start), substr($markdown, $l1Start)] as $section) {
            $define = strpos($section, 'define bounded executable slices before implementation');
            $planCheck = strpos($section, 'Before the first slice, check the slice plan internally');
            $perSlice = strpos($section, 'After each slice, run the relevant available validation');

            self::assertIsInt($define);
            self::assertIsInt($planCheck);
            self::assertIsInt($perSlice);
            self::assertLessThan($planCheck, $define);
            self::assertLessThan($perSlice, $planCheck);
        }
    }

    public function testProductionReadyHandoffCannotHideKnownExternalPrerequisiteFailure(): void
    {
        $markdown = (new OperatingPromptRenderer())->render([
            $this->fact('production-ready-handoff', 2, 'Create a handoff from current evidence.'),
        ]);

        self::assertStringContainsString('required hard prerequisite is missing', $markdown);
        self::assertStringContainsString('worker is not authorized to satisfy it', $markdown);
        self::assertStringContainsString('NOT_READY_TO_DELEGATE', $markdown);
        self::assertStringContainsString('verification probe', $markdown);
        self::assertStringContainsString('current evidence', $markdown);
    }

    /** @return array<string, mixed> */
    private function fact(string $id, int $level, string $content): array
    {
        return [
            'type' => 'operating_prompt',
            'source_ref' => 'operating-prompts.json#' . $id,
            'payload' => [
                'prompt_id' => $id,
                'level' => $level,
                'content' => $content,
            ],
        ];
    }
}
