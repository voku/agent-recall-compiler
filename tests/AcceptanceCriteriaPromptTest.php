<?php

declare(strict_types=1);

namespace voku\AgentRecallCompiler\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentRecallCompiler\OperatingPromptCatalog;
use voku\AgentRecallCompiler\OperatingPromptRecipe;
use voku\AgentRecallCompiler\OperatingPromptRequest;

final class AcceptanceCriteriaPromptTest extends TestCase
{
    public function testTheRecipeIsADirectPlanningInstructionAHostCanRenderWithoutATask(): void
    {
        $catalog = OperatingPromptCatalog::bundled();
        $recipe = $catalog->recipe('acceptance-criteria');

        self::assertSame(1, $recipe->level);
        self::assertSame(OperatingPromptRecipe::PURPOSE_PLAN, $recipe->purpose);
        self::assertSame([], $recipe->arguments);
        self::assertFalse($recipe->requiresTaskContext());

        $preview = $catalog->preview(new OperatingPromptRequest('acceptance-criteria'));

        self::assertTrue($preview->validation->valid);
        self::assertSame($recipe->templateSha256, $preview->templateSha256);
        self::assertIsString($preview->content);
    }

    public function testACriterionNamesWhatIsCheckedAgainstWhatAndStaysWithinTheChange(): void
    {
        $content = (string) OperatingPromptCatalog::bundled()->preview(new OperatingPromptRequest('acceptance-criteria'))->content;

        self::assertStringContainsString('name the observable (an output, a file, a command result or a recorded state) and what it is compared with', $content);
        self::assertStringContainsString('bound its reach to what this change touches', $content);
        self::assertStringContainsString('State a condition by its cases instead of an adjective', $content);
        self::assertStringContainsString('Claim only what the named evidence can show', $content);
    }

    public function testNarrowingChangesOneCriterionAndStaysTheApproversDecision(): void
    {
        $content = (string) OperatingPromptCatalog::bundled()->preview(new OperatingPromptRequest('acceptance-criteria'))->content;

        self::assertStringContainsString('change that criterion alone with the smallest wording that makes it decidable', $content);
        self::assertStringContainsString('keep the Goal, the scope and the other criteria unchanged', $content);
        self::assertStringContainsString('never a reinterpretation of the approved text', $content);
    }
}
