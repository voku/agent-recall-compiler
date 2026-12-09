<?php

declare(strict_types=1);

namespace voku\AgentRecallCompiler\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentRecallCompiler\BundledOperatingPromptManifest;
use voku\AgentRecallCompiler\OperatingPromptCatalog;
use voku\AgentRecallCompiler\OperatingPromptRequest;

final class ClarifyMissingInputsPromptTest extends TestCase
{
    public function testRecipeTurnsGapsIntoBoundedQuestionsWithoutInventingEvidenceOrAuthority(): void
    {
        $manifest = json_decode(
            (string) file_get_contents(BundledOperatingPromptManifest::consumer()),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        self::assertIsArray($manifest['prompts'] ?? null);
        $prompt = null;
        foreach ($manifest['prompts'] as $candidate) {
            if (is_array($candidate) && ($candidate['id'] ?? null) === 'clarify-missing-inputs') {
                $prompt = $candidate;
                break;
            }
        }

        self::assertIsArray($prompt);
        self::assertSame(2, $prompt['level']);
        $template = $prompt['template'];
        self::assertIsString($template);
        self::assertStringContainsString('Ask at most {{maximum_questions}} questions', $template);
        self::assertStringContainsString('before the next authorized engineering step', $template);
        self::assertStringContainsString('ask only the highest-priority unanswered question', $template);
        self::assertStringContainsString('Never turn optional edge cases or speculative enhancements into new requirements', $template);
        self::assertStringNotContainsString('before any planning or implementation', $template);
        self::assertStringContainsString('MISSING, UNKNOWN, CONTRADICTED, or HUMAN_DECISION_REQUIRED', $template);
        self::assertStringContainsString('the exact information or command output needed', $template);
        self::assertStringContainsString('Prefer resolving a gap from available evidence over asking', $template);
        self::assertStringContainsString('Never invent commands, files, paths, scope, architecture, or authority', $template);
        self::assertStringContainsString('never answer a human or owner decision on their behalf', $template);
        self::assertStringContainsString('do not implement or approve anything', $template);
    }

    public function testRecipeSearchesRuleDocumentsAndGivesTheHumanATurnToAskBack(): void
    {
        $preview = OperatingPromptCatalog::bundled()->preview(new OperatingPromptRequest('clarify-missing-inputs', ['maximum_questions' => 4]));
        $prompt = $preview->content;

        self::assertIsString($prompt);
        self::assertStringContainsString('Ask at most 4 questions', $prompt);
        // Business rules often live only in project documents or in people's heads, not in the code.
        self::assertStringContainsString("Judge business rules against all accepted evidence: the task, the project's rule documents in recall context, such as MEMORY.md, AGENTS.md and ADRs", $prompt);
        // A rule stated only in supplied interview evidence is settled, not a gap (CodeRabbit on #343).
        self::assertStringContainsString('any interview evidence supplied with the task, including answers a named human already recorded', $prompt);
        self::assertStringContainsString('a recorded human answer settles the rule it answers', $prompt);
        self::assertStringContainsString('code alone never makes a rule VERIFIED', $prompt);
        self::assertStringContainsString('that no accepted source states is a HUMAN_DECISION_REQUIRED gap, never something to infer from the code', $prompt);
        self::assertStringContainsString('is UNKNOWN, never evidence that the rule is absent', $prompt);
        self::assertStringContainsString('sources that disagree are CONTRADICTED', $prompt);
        self::assertStringNotContainsString('neither the code nor those documents state', $prompt);
        // When a human takes part, both sides may ask: the human's questions are answered from evidence and decide nothing.
        self::assertStringContainsString('When a human takes part, the clarification runs both ways', $prompt);
        self::assertStringContainsString('or say UNKNOWN when no evidence settles it', $prompt);
        self::assertStringContainsString('Their questions do not count against the question limit', $prompt);
        self::assertStringContainsString('neither their questions nor your answers decide anything or add scope', $prompt);
    }

    public function testCatalogRequiresAPositiveQuestionLimit(): void
    {
        $catalog = OperatingPromptCatalog::bundled();

        self::assertTrue($catalog->validate(new OperatingPromptRequest('clarify-missing-inputs', ['maximum_questions' => 3]))->valid);
        self::assertSame(
            ['operating prompt clarify-missing-inputs is missing argument: maximum_questions'],
            $catalog->validate(new OperatingPromptRequest('clarify-missing-inputs', []))->errors,
        );
        self::assertSame(
            ['operating prompt clarify-missing-inputs argument maximum_questions must be >= 1'],
            $catalog->validate(new OperatingPromptRequest('clarify-missing-inputs', ['maximum_questions' => 0]))->errors,
        );
    }
}
