<?php

declare(strict_types=1);

namespace voku\AgentRecallCompiler\Review;

final class CodeReviewPromptBuilder
{
    public function __construct(private readonly string $workspacePath) {}

    /** @param list<ReviewCoverageClaim> $coverageClaims */
    public function build(string $taskId, string $outputDir = '.agent-recall/current', ?ReviewPromptOptions $options = null, array $coverageClaims = []): string
    {
        $prompt = (new ReviewPromptBuilder($this->workspacePath))->buildCodeReviewPrompt($taskId, $outputDir, $coverageClaims);
        $parts = explode("\n", $prompt, 2);
        $heading = $parts[0];
        $body = $parts[1] ?? '';

        return $heading
            . "\n\n## Presentation\n\n"
            . ($options ?? new ReviewPromptOptions())->guidance()
            . "\n\n## First-draft falsification lens\n\n"
            . trim((new FirstDraftReviewPromptBuilder())->build())
            . "\n\n"
            . ltrim($body);
    }
}
