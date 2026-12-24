<?php

declare(strict_types=1);

namespace voku\AgentRecallCompiler\Output;

use voku\AgentRecallCompiler\Rendering\LearningPrecedentRanking;

/**
 * Answers lifecycle-host questions about one compiled Recall output directory.
 *
 * This deliberately exposes semantic questions rather than the documents behind
 * them. A host that has to read Recall JSON keys or know artifact filenames has
 * taken on Recall's serialization as a private dependency.
 */
final readonly class CompiledRecallOutput
{
    /**
     * @param list<string> $taskFiles
     * @param list<string> $selectedGuidance
     * @param list<string> $selectedConstraints
     * @param list<RecallFact> $facts
     * @param list<string> $integrityFailures
     * @param list<string>|null $finalLearningPrecedentIds note ids the briefing rendered, from the
     *        bundle-bound selection report; null when that report is unavailable
     */
    public function __construct(
        private string $identityPath,
        private ?string $compilationId,
        private ?string $bundleSha256,
        private ?string $snapshotSha256,
        private bool $blocked,
        private ?string $blockReason,
        private ?string $describedTaskId,
        private ?string $boundTaskId,
        private ?int $boundContractRevision,
        private bool $bundlePresent,
        private bool $bundleReadable,
        private bool $factsPresent,
        private bool $factsReadable,
        private bool $outcomeDraftPresent,
        private array $taskFiles,
        private array $selectedGuidance,
        private array $selectedConstraints,
        private array $facts,
        private array $integrityFailures,
        private ?array $finalLearningPrecedentIds = null,
    ) {
    }

    /** Path of the document identifying this compiled output. */
    public function identityPath(): string
    {
        return $this->identityPath;
    }

    /**
     * Whether the compilation metadata explicitly claims this task.
     *
     * This is weaker than bindsTo(): metadata can name the right task while the
     * compiled bundle is bound to an older Contract revision.
     */
    public function describesTask(string $taskId): bool
    {
        return $this->describedTaskId === $taskId;
    }

    /** The task that the compilation metadata claims, or null when it names none. */
    public function describedTaskId(): ?string
    {
        return $this->describedTaskId;
    }

    public function compilationId(): ?string
    {
        return $this->compilationId;
    }

    public function bundleSha256(): ?string
    {
        return $this->bundleSha256;
    }

    public function snapshotSha256(): ?string
    {
        return $this->snapshotSha256;
    }

    public function isBlocked(): bool
    {
        return $this->blocked;
    }

    public function blockReason(): ?string
    {
        return $this->blockReason;
    }

    /** Whether this output was compiled for exactly this task and Contract revision. */
    public function bindsTo(string $taskId, int $contractRevision): bool
    {
        return $this->boundTaskId === $taskId && $this->boundContractRevision === $contractRevision;
    }

    /** Whether the compiled bundle has been written at all. */
    public function hasBundle(): bool
    {
        return $this->bundlePresent;
    }

    /** Whether an existing bundle could be parsed; false means corrupt, not absent. */
    public function isBundleReadable(): bool
    {
        return $this->bundleReadable;
    }

    /** Whether the optional compiled facts document exists. */
    public function hasFacts(): bool
    {
        return $this->factsPresent;
    }

    /** Whether an existing facts document could be parsed; false means corrupt. */
    public function areFactsReadable(): bool
    {
        return $this->factsReadable;
    }

    /** Whether the compiler produced an outcome draft for this compilation. */
    public function hasOutcomeDraft(): bool
    {
        return $this->outcomeDraftPresent;
    }

    /** @return list<string> */
    public function taskFiles(): array
    {
        return $this->taskFiles;
    }

    /**
     * Whether the compilation finished writing the artifacts it promised.
     *
     * A compilation that recorded an implementation snapshot but left no bundle
     * behind is incomplete, not merely unbound.
     */
    public function isComplete(): bool
    {
        return $this->snapshotSha256 === null || $this->bundlePresent;
    }

    /** @return list<string> */
    public function selectedGuidance(): array
    {
        return $this->selectedGuidance;
    }

    /** @return list<string> */
    public function selectedConstraints(): array
    {
        return $this->selectedConstraints;
    }

    /** @return list<RecallFact> */
    public function facts(): array
    {
        return $this->facts;
    }

    /**
     * Whether renderedLearningPrecedents() reflects the compilation's final,
     * bundle-bound selection rather than render eligibility only.
     */
    public function hasFinalLearningPrecedentSelection(): bool
    {
        return $this->finalLearningPrecedentIds !== null;
    }

    /**
     * LearningNotes rendered into this task's briefing, in the briefing's rank order.
     *
     * The final decision comes from the compilation's own selection report,
     * which also drops a note whose pattern selected active guidance already
     * covers. Without that report the provider's render flag is the fallback,
     * which can include a note the briefing omitted: check
     * hasFinalLearningPrecedentSelection() before presenting the list as exact.
     *
     * @return list<RenderedLearningPrecedent>
     */
    public function renderedLearningPrecedents(): array
    {
        $facts = [];
        foreach ($this->facts as $fact) {
            if ($fact->type !== 'learning_precedent' || ($fact->payload['render'] ?? null) !== true) {
                continue;
            }
            $noteId = $fact->payload['note_id'] ?? null;
            if ($this->finalLearningPrecedentIds !== null && !in_array($noteId, $this->finalLearningPrecedentIds, true)) {
                continue;
            }
            $facts[] = $fact;
        }
        usort($facts, static fn (RecallFact $left, RecallFact $right): int => LearningPrecedentRanking::compare($left->payload, $right->payload));

        $rendered = [];
        foreach ($facts as $fact) {
            $precedent = RenderedLearningPrecedent::fromFactPayload($fact->payload, $fact->scope);
            if ($precedent !== null) {
                $rendered[] = $precedent;
            }
        }

        return $rendered;
    }

    /**
     * Relevant LearningNotes withheld because their repository evidence needs
     * review. Budget omissions of current notes are not included: those notes
     * are healthy, only lower ranked.
     *
     * @return list<SuppressedLearningPrecedent>
     */
    public function suppressedLearningPrecedents(): array
    {
        $suppressed = [];
        foreach ($this->facts as $fact) {
            if ($fact->type !== 'learning_precedent' || ($fact->payload['render'] ?? null) !== false) {
                continue;
            }
            $state = $fact->payload['evidence_state'] ?? null;
            $noteId = $fact->payload['note_id'] ?? null;
            if (!is_string($noteId) || $noteId === '' || !in_array($state, ['review_needed', 'no_hashable_repository_evidence'], true)) {
                continue;
            }
            $files = $fact->payload['matching_task_files'] ?? [];
            $patternKey = $fact->payload['pattern_key'] ?? null;
            $title = $fact->payload['title'] ?? null;
            $matchingScope = $fact->payload['matching_note_scope'] ?? [];
            $suppressed[] = new SuppressedLearningPrecedent(
                $noteId,
                is_string($patternKey) ? $patternKey : null,
                is_string($title) ? $title : null,
                $state,
                is_array($files) ? array_values(array_filter($files, 'is_string')) : [],
                $fact->scope,
                is_array($matchingScope) ? array_values(array_filter($matchingScope, 'is_string')) : [],
            );
        }
        usort($suppressed, static fn (SuppressedLearningPrecedent $a, SuppressedLearningPrecedent $b): int => $a->noteId <=> $b->noteId);

        return $suppressed;
    }

    /**
     * Output files whose current bytes no longer satisfy Recall's own recorded
     * compilation integrity contract.
     *
     * @return list<string>
     */
    public function integrityFailures(): array
    {
        return $this->integrityFailures;
    }
}
