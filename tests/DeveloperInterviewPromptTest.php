<?php

declare(strict_types=1);

namespace voku\AgentRecallCompiler\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentRecallCompiler\OperatingPromptCatalog;
use voku\AgentRecallCompiler\OperatingPromptRecipe;
use voku\AgentRecallCompiler\OperatingPromptRequest;

/**
 * `developer-interview` is the business-rule interview before a human approves a task's scope: one batch of
 * evidence-grounded questions the developer answers, then the developer's turn to ask back. Unlike
 * `clarify-missing-inputs` it covers only business rules, asks in one recordable batch and always runs both ways.
 */
final class DeveloperInterviewPromptTest extends TestCase
{
    public function testRecipeAsksOneEvidenceGroundedBatchAboutUnstatedBusinessRules(): void
    {
        $prompt = $this->render(4);

        self::assertStringContainsString("the project's rule documents in recall context such as MEMORY.md, AGENTS.md, and ADRs", $prompt);
        self::assertStringContainsString('never infer a business rule from how the code happens to behave', $prompt);
        self::assertStringContainsString('never ask about technical details that evidence or a repository command can settle', $prompt);
        self::assertStringContainsString('Ask at most 4 questions in one batch about MISSING and CONTRADICTED rules', $prompt);
        self::assertStringContainsString('why the evidence leaves it open, and the evidence references it rests on', $prompt);
        self::assertStringContainsString('do not implement or approve anything', $prompt);
    }

    public function testRecipeKeepsMissingSkippedAndContradictedEvidenceApartFromHumanDecisions(): void
    {
        $prompt = $this->render(4);

        // All accepted evidence counts, recorded human answers included; a rule stated there is not open (CodeRabbit on #343).
        self::assertStringContainsString('any interview evidence supplied with the task including answers a named human already recorded', $prompt);
        self::assertStringContainsString('VERIFIED when the task, a rule document, or a recorded human answer states it', $prompt);
        self::assertStringContainsString('MISSING when no accepted source states it', $prompt);
        self::assertStringContainsString('SKIPPED when a source that might state it was named but not read, which is never evidence that the rule is absent', $prompt);
        self::assertStringContainsString('CONTRADICTED when accepted sources disagree with each other or with the goal', $prompt);
        self::assertStringContainsString('A recorded human answer is an authoritative decision for the rule it answers; never ask it again', $prompt);
        self::assertStringContainsString('code alone never makes a rule VERIFIED', $prompt);
        self::assertStringNotContainsString('neither the code nor those documents state', $prompt);
    }

    public function testSettledEvidenceLeadsToNoFillerQuestionsAndLeavesSkippingToTheDeveloper(): void
    {
        $prompt = $this->render(2);

        self::assertStringContainsString('If the evidence settles every rule the task depends on, ask no filler questions', $prompt);
        self::assertStringContainsString('leave the decision to skip the interview to the developer', $prompt);
    }

    public function testTheDeveloperAlwaysGetsATurnToAskBackAndKeepsTheDecisions(): void
    {
        $prompt = $this->render(3);

        self::assertStringContainsString('Then give the developer a turn to ask back', $prompt);
        self::assertStringContainsString('or say UNKNOWN when no evidence settles it', $prompt);
        self::assertStringContainsString('Their questions do not count against the question limit', $prompt);
        self::assertStringContainsString("The answers to your questions are the developer's decisions: never answer, waive, or approve on their behalf", $prompt);
        self::assertStringContainsString("neither side's questions or answers add scope", $prompt);
    }

    public function testCatalogDescribesTheRecipeAndRequiresAPositiveQuestionLimit(): void
    {
        $catalog = OperatingPromptCatalog::bundled();
        $recipe = $catalog->recipe('developer-interview');

        self::assertSame(2, $recipe->level);
        self::assertSame(OperatingPromptRecipe::PURPOSE_START, $recipe->purpose);
        self::assertContains('developer interview', $recipe->aliases);
        self::assertNotContains('developer interview', $catalog->recipe('clarify-missing-inputs')->aliases);
        self::assertSame(
            ['operating prompt developer-interview argument maximum_questions must be >= 1'],
            $catalog->validate(new OperatingPromptRequest('developer-interview', ['maximum_questions' => 0]))->errors,
        );
    }

    private function render(int $maximumQuestions): string
    {
        $preview = OperatingPromptCatalog::bundled()->preview(new OperatingPromptRequest('developer-interview', ['maximum_questions' => $maximumQuestions]));
        self::assertTrue($preview->validation->valid, implode('; ', $preview->validation->errors));
        self::assertIsString($preview->content);

        return $preview->content;
    }
}
