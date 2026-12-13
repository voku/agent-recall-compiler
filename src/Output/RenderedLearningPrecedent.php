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
 *
 * The note scope is the whole scope the earlier case declared (files,
 * directories or globs), of which matchingTaskFiles are the current task's
 * matches. matchingNoteScope names the note-scope entries, as declared, that
 * selected the note for this task (by file or as a project-wide scope), so a
 * host can show the remaining entries as historical evidence of that case
 * without repeating Recall's path matching; they are not files the current
 * task must change.
 */
final readonly class RenderedLearningPrecedent
{
    /**
     * @param non-empty-string $noteId
     * @param list<string> $matchingTaskFiles
     * @param list<string> $noteScope
     * @param list<string> $matchingNoteScope
     */
    public function __construct(
        public string $noteId,
        public ?string $patternKey,
        public ?string $title,
        public ?string $guidance,
        public array $matchingTaskFiles,
        public ?string $rootCause = null,
        public array $noteScope = [],
        public array $matchingNoteScope = [],
    ) {
        if (trim($noteId) === '') {
            throw new InvalidArgumentException('RenderedLearningPrecedent noteId must be a non-empty string.');
        }
        self::assertStringList($matchingTaskFiles, 'matchingTaskFiles');
        self::assertStringList($noteScope, 'noteScope');
        self::assertStringList($matchingNoteScope, 'matchingNoteScope');
    }

    /**
     * Build from a `learning_precedent` fact payload; null unless Recall renders it.
     *
     * @param array<mixed> $payload
     * @param list<string> $noteScope the fact's scope, which is the note's declared scope
     */
    public static function fromFactPayload(array $payload, array $noteScope = []): ?self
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
        $matchingScope = is_array($payload['matching_note_scope'] ?? null) ? $payload['matching_note_scope'] : [];

        return new self(
            $noteId,
            self::nonEmpty($payload['pattern_key'] ?? null),
            self::nonEmpty($payload['title'] ?? null),
            self::nonEmpty($content['guidance'] ?? null),
            array_values(array_filter($files, 'is_string')),
            self::nonEmpty($content['root_cause'] ?? null),
            $noteScope,
            array_values(array_filter($matchingScope, 'is_string')),
        );
    }

    /** @param array<mixed> $values */
    private static function assertStringList(array $values, string $field): void
    {
        if (!array_is_list($values)) {
            throw new InvalidArgumentException('RenderedLearningPrecedent ' . $field . ' must be a list of strings.');
        }
        foreach ($values as $value) {
            if (!is_string($value)) {
                throw new InvalidArgumentException('RenderedLearningPrecedent ' . $field . ' must be a list of strings.');
            }
        }
    }

    private static function nonEmpty(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? $value : null;
    }
}
