<?php

declare(strict_types=1);

namespace voku\AgentRecallCompiler\Output;

use InvalidArgumentException;

/**
 * A LearningNote that Recall selected and renders into the task briefing.
 *
 * Hosts surface this so the agent and the approving human actually see the
 * precedent: in a controlled experiment a scope-matched note was compiled into
 * every governed run's briefing, and no agent opened it, because nothing the
 * host returned named it. The guidance is historical precedent, not an
 * instruction, and carries no authority over the task.
 *
 * The root cause travels with the guidance because guidance alone was not
 * enough: given only a note's title and guidance, agents left the wrong design
 * but did not reach the right one, while the same note with its root cause led
 * two of three to it (voku/agent-loop dogfood E5c/E5d, 2026-12-03).
 */
final readonly class RenderedLearningPrecedent
{
    /**
     * @param non-empty-string $noteId
     * @param list<string> $matchingTaskFiles
     */
    public function __construct(
        public string $noteId,
        public ?string $patternKey,
        public ?string $title,
        public ?string $guidance,
        public array $matchingTaskFiles,
        public ?string $rootCause = null,
    ) {
        if (trim($noteId) === '') {
            throw new InvalidArgumentException('RenderedLearningPrecedent noteId must be a non-empty string.');
        }
        self::assertStringList($matchingTaskFiles);
    }

    /**
     * Build from a `learning_precedent` fact payload; null unless Recall renders it.
     *
     * @param array<mixed> $payload
     */
    public static function fromFactPayload(array $payload): ?self
    {
        if (($payload['render'] ?? null) !== true) {
            return null;
        }
        $noteId = $payload['note_id'] ?? null;
        if (!is_string($noteId) || trim($noteId) === '') {
            return null;
        }
        $content = is_array($payload['content'] ?? null) ? $payload['content'] : [];
        $files = is_array($payload['matching_task_files'] ?? null) ? $payload['matching_task_files'] : [];

        return new self(
            $noteId,
            self::nonEmpty($payload['pattern_key'] ?? null),
            self::nonEmpty($payload['title'] ?? null),
            self::nonEmpty($content['guidance'] ?? null),
            array_values(array_filter($files, 'is_string')),
            self::nonEmpty($content['root_cause'] ?? null),
        );
    }

    /** @param array<mixed> $values */
    private static function assertStringList(array $values): void
    {
        if (!array_is_list($values)) {
            throw new InvalidArgumentException('RenderedLearningPrecedent matchingTaskFiles must be a list of strings.');
        }
        foreach ($values as $value) {
            if (!is_string($value)) {
                throw new InvalidArgumentException('RenderedLearningPrecedent matchingTaskFiles must be a list of strings.');
            }
        }
    }

    private static function nonEmpty(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? $value : null;
    }
}
