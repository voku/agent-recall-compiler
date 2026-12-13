<?php

declare(strict_types=1);

namespace voku\AgentRecallCompiler\Output;

/**
 * A LearningNote that matched the task but was withheld from the rendered
 * briefing because its repository evidence no longer verifies.
 *
 * Suppression is correct fail-closed behavior, but silent: in real use one
 * relevant note was withheld from eight of nine matching tasks while nobody
 * was told. The session that just touched the drifted files is the best judge
 * of whether the lesson still holds, so hosts can surface this as Learning
 * maintenance. It carries no authority to republish or retire the note.
 *
 * noteScope is the scope the note declares and matchingNoteScope the declared
 * entries that selected it for this task, as on RenderedLearningPrecedent.
 */
final readonly class SuppressedLearningPrecedent
{
    /**
     * @param list<string> $matchingTaskFiles
     * @param list<string> $noteScope
     * @param list<string> $matchingNoteScope
     */
    public function __construct(
        public string $noteId,
        public ?string $patternKey,
        public ?string $title,
        public string $evidenceState,
        public array $matchingTaskFiles,
        public array $noteScope = [],
        public array $matchingNoteScope = [],
    ) {
    }
}
