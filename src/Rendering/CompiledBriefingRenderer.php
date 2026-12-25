<?php

declare(strict_types=1);

namespace voku\AgentRecallCompiler\Rendering;

use voku\AgentRecallCompiler\FeedbackAssessment;
use voku\AgentRecallCompiler\RecallPromptBuilder;
use voku\AgentRecallCompiler\RecallResult;
use voku\AgentRecallCompiler\TaskBrief;

/**
 * Renders the two briefings of one compilation from the same compile result.
 *
 * The builder briefing (`system.md`) is complete. The reviewer briefing is a second
 * rendering of the same inputs for a reader that judges a finished change against the
 * Contract: it runs no selection of its own and shortens only material that serves
 * building. Which reader receives which briefing is the embedding host's decision.
 */
final readonly class CompiledBriefingRenderer
{
    public function __construct(
        private RecallPromptBuilder $promptBuilder = new RecallPromptBuilder(),
        private LearningPrecedentRenderer $precedentRenderer = new LearningPrecedentRenderer(),
        private ContextExplainRenderer $contextExplainRenderer = new ContextExplainRenderer(),
        private OperatingPromptRenderer $operatingPromptRenderer = new OperatingPromptRenderer(),
        private LearningFindingRenderer $findingRenderer = new LearningFindingRenderer(),
    ) {
    }

    /**
     * @param list<array<string, mixed>> $facts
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
     * }> $contextExplain
     */
    public function renderBuilder(
        TaskBrief $task,
        string $memory,
        RecallResult $result,
        ?FeedbackAssessment $feedback,
        array $facts,
        ?string $bundleDigest,
        array $contextExplain,
    ): string {
        return $this->append(
            $this->promptBuilder->buildSystemMd($task, $memory, $result, $feedback, $facts, $bundleDigest),
            $this->precedentRenderer->render($facts, $result),
            $this->findingRenderer->render($facts),
            $this->contextExplainRenderer->render($contextExplain),
            $this->operatingPromptRenderer->render($facts),
        );
    }

    /**
     * @param list<array<string, mixed>> $facts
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
     * }> $contextExplain
     */
    public function renderReviewer(
        TaskBrief $task,
        string $memory,
        RecallResult $result,
        ?FeedbackAssessment $feedback,
        array $facts,
        ?string $bundleDigest,
        array $contextExplain,
    ): string {
        return $this->append(
            $this->promptBuilder->buildReviewerSystemMd($task, $memory, $result, $feedback, $facts, $bundleDigest),
            $this->precedentRenderer->renderCompact($facts, $result),
            $this->findingRenderer->renderForReviewer($facts),
            $this->contextExplainRenderer->renderForReviewer($contextExplain),
            $this->operatingPromptRenderer->renderForReviewer($facts),
        );
    }

    private function append(string $markdown, string ...$sections): string
    {
        foreach ($sections as $section) {
            if ($section !== '') {
                $markdown = rtrim($markdown) . "\n\n" . $section;
            }
        }

        return $markdown;
    }
}
