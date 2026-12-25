<?php

declare(strict_types=1);

namespace voku\AgentRecallCompiler;

final class RecallDecisionEngine
{
    /**
     * Conflicts and unresolved-state issues are raised as
     * {@see RecallCompilationBlockedException} so the CLI can fail closed with a
     * clear BLOCKED surface instead of emitting a degraded briefing.
     *
     * @param list<RecallGuidance> $activeGuidance
     * @param list<RecallRejection> $rejectedGuidance
     * @param list<array<string, mixed>> $outcomes
     * @param list<ConstraintManifest> $constraints
     * @param list<RecallRetirement> $retiredProposals Proposals retired (voku/agent-learning
     *        ProposalStatus::RETIRED) after their durable change was fully captured in its target.
     *        Never selectable as guidance, but historical outcome events still legitimately
     *        reference their IDs, so they must stay "known" or every later compile would BLOCK.
     *        Their target + reason are also checked against newly selected guidance, the same
     *        way a rejected proposal is, so a rule that was retired for cause doesn't silently
     *        get re-promoted under a fresh ID.
     * @param null|\Closure(string): ?string $readTaskFile Returns the text a task path holds, or null when it
     *        cannot be established (a file the task has not created yet, a path outside the project, a very large
     *        directory). Only constraints that declare `subjectPatterns` use it. Without a reader, or when a path is
     *        unreadable, such a constraint stays selected exactly as a constraint without patterns would.
     * @return RecallResult
     */
    public function decide(
        TaskBrief $task,
        array $activeGuidance,
        array $rejectedGuidance,
        array $outcomes,
        array $constraints = [],
        array $retiredProposals = [],
        ?\Closure $readTaskFile = null,
    ): RecallResult {
        $selectedGuidance = [];
        $selectedRejections = [];
        $selectedConstraints = [];
        $warnings = [];
        $evaluatedGuidance = [];

        // 1. Select active guidance matching task files or declared relevance tags. Tags let a
        // fact (e.g. an LDAP learning) be selected for a task whose files live under an
        // unrelated-looking directory, without the compiler guessing at path semantics.
        foreach ($activeGuidance as $g) {
            // An applied DELETE has removed its target and carries no guidance text, so there is
            // nothing left to deliver. It stays evaluated (inactive) to keep the exclusion
            // explainable and its id known to outcome history. An approved, not yet applied
            // DELETE is still selected: it tells the task to perform the removal.
            if ($g->status === 'applied' && strtoupper(trim($g->action)) === 'DELETE') {
                $evaluatedGuidance[] = new EvaluatedGuidance(
                    $g->id,
                    $this->guidanceType($g->targetType, $g->id),
                    false,
                    false,
                    null,
                    ExclusionReason::INACTIVE,
                    [],
                );
                continue;
            }
            $matchingFiles = $this->matchingTaskFiles($g->scope, $task->files);
            // A global rule applies to a task without files too; it has no matching files to name then.
            $scopeMatched = $matchingFiles !== [] || $this->isGlobalScope($g->scope);
            $tagMatched = $this->hasTagOverlap($g->tags, $task->tags);
            $matches = $scopeMatched || $tagMatched;
            $evaluatedGuidance[] = new EvaluatedGuidance(
                $g->id,
                $this->guidanceType($g->targetType, $g->id),
                $matches,
                $matches,
                $matches ? $this->selectionReason($g->scope, $scopeMatched) : null,
                $matches ? null : ExclusionReason::NO_SCOPE_OVERLAP,
                $matchingFiles,
            );
            if ($matches) {
                $selectedGuidance[] = $g;
            }
        }

        // 2. Select matching rejections to warn about past mistakes
        foreach ($rejectedGuidance as $rg) {
            if ($this->matchesAnyScope($rg->scope, $task->files) || $this->hasTagOverlap($rg->tags, $task->tags)) {
                $selectedRejections[] = $rg;
            }
        }

        // 2a. Select matching retirements, so a rule retired for cause can still be checked
        // against newly selected guidance in the same task scope.
        $selectedRetirements = [];
        foreach ($retiredProposals as $retirement) {
            if ($this->matchesAnyScope($retirement->scope, $task->files) || $this->hasTagOverlap($retirement->tags, $task->tags)) {
                $selectedRetirements[] = $retirement;
            }
        }

        // 2b. Select constraints by scope or relevance tag, not semantic similarity.
        foreach ($constraints as $constraint) {
            $matchingFiles = $this->matchingTaskFiles($constraint->scope, $task->files);
            $constraintTagMatched = $this->hasTagOverlap($constraint->tags, $task->tags);
            if ($matchingFiles === [] && !$this->isGlobalScope($constraint->scope) && !$constraintTagMatched) {
                $evaluatedGuidance[] = new EvaluatedGuidance(
                    $constraint->id,
                    GuidanceType::CONSTRAINT,
                    false,
                    false,
                    null,
                    ExclusionReason::NO_SCOPE_OVERLAP,
                    [],
                    $constraint->sourceProposal,
                );
                continue;
            }
            if ($constraint->status === 'superseded') {
                throw new RecallCompilationBlockedException(sprintf("Compilation blocked: selected constraint '%s' is superseded.", $constraint->id));
            }
            if ($constraint->status !== 'active') {
                $evaluatedGuidance[] = new EvaluatedGuidance(
                    $constraint->id,
                    GuidanceType::CONSTRAINT,
                    false,
                    false,
                    null,
                    ExclusionReason::INACTIVE,
                    $matchingFiles,
                    $constraint->sourceProposal,
                );
                continue;
            }
            $selectionReason = SelectionReason::CONSTRAINT_SCOPE;
            if ($constraint->subjectPatterns !== []) {
                $subject = $this->matchSubject(
                    $constraint->subjectPatterns,
                    $task,
                    $matchingFiles !== [] ? $matchingFiles : $task->files,
                    $readTaskFile,
                );
                if ($subject['outcome'] === 'none') {
                    $evaluatedGuidance[] = new EvaluatedGuidance(
                        $constraint->id,
                        GuidanceType::CONSTRAINT,
                        false,
                        false,
                        null,
                        ExclusionReason::NO_SUBJECT_MATCH,
                        $matchingFiles,
                        $constraint->sourceProposal,
                    );
                    continue;
                }
                if ($subject['outcome'] === 'match') {
                    $selectionReason = SelectionReason::SUBJECT_MATCH;
                    $matchingFiles = $subject['files'] !== [] ? $subject['files'] : $matchingFiles;
                }
            }
            if ($constraint->validationCommands === []) {
                throw new RecallCompilationBlockedException(sprintf("Compilation blocked: selected active constraint '%s' has no required validation command.", $constraint->id));
            }
            if ($constraint->ruleIdentifier === '') {
                throw new RecallCompilationBlockedException(sprintf("Compilation blocked: selected active constraint '%s' has no rule identifier.", $constraint->id));
            }
            $evaluatedGuidance[] = new EvaluatedGuidance(
                $constraint->id,
                GuidanceType::CONSTRAINT,
                true,
                true,
                $selectionReason,
                null,
                $matchingFiles,
                $constraint->sourceProposal,
            );
            $selectedConstraints[] = $constraint;
        }

        // 3. Process harmful outcomes for selected guidance. Other outcome
        //    values remain task-local usage signals and are projected below,
        //    but must not be presented as current-task warnings.
        $selectedGuidanceIds = array_map(static fn(RecallGuidance $g) => $g->id, $selectedGuidance);
        $selectedConstraintIds = array_map(static fn(ConstraintManifest $constraint) => $constraint->id, $selectedConstraints);
        $selectedConstraintSourceProposals = array_map(static fn(ConstraintManifest $constraint) => $constraint->sourceProposal, $selectedConstraints);
        $selectedOutcomeIds = array_values(array_unique([...$selectedGuidanceIds, ...$selectedConstraintIds, ...$selectedConstraintSourceProposals]));
        $outcomeStats = $this->buildOutcomeStats($selectedOutcomeIds, $outcomes);
        foreach ($outcomes as $outcome) {
            if (isset($outcome['guidance_id'], $outcome['outcome']) && is_string($outcome['guidance_id']) && is_string($outcome['outcome'])) {
                if (in_array($outcome['guidance_id'], $selectedOutcomeIds, true)) {
                    if ($outcome['outcome'] === OutcomeValue::HARMFUL->value) {
                        $warnings[] = sprintf(
                            "Guidance '%s' was previously marked as HARMFUL in task '%s'. Reason: %s",
                            $outcome['guidance_id'],
                            $outcome['task_id'] ?? 'unknown',
                            $outcome['comment'] ?? 'None provided',
                        );
                    }
                }
                continue;
            }

            $guidanceUsed = $outcome['guidance_used'] ?? [];
            $appliedProposals = $outcome['applied_proposals'] ?? [];
            
            $intersect = array_intersect($selectedGuidanceIds, array_merge($guidanceUsed, $appliedProposals));
            if ($intersect !== []) {
                $harmful = $outcome['harmful'] ?? [];
                foreach ($intersect as $gid) {
                    if (in_array($gid, $harmful, true)) {
                        $warnings[] = sprintf(
                            "Guidance '%s' was previously marked as HARMFUL in task '%s'. Reason: %s",
                            $gid,
                            $outcome['task_id'] ?? 'unknown',
                            $outcome['comment'] ?? 'None provided'
                        );
                    }
                }
            }
        }

        // Check for unknown rule IDs referenced in outcomes
        $allKnownIds = [];
        foreach ($activeGuidance as $g) {
            $allKnownIds[] = $g->id;
        }
        foreach ($constraints as $constraint) {
            $allKnownIds[] = $constraint->id;
            $allKnownIds[] = $constraint->sourceProposal;
        }
        foreach ($rejectedGuidance as $rg) {
            $allKnownIds[] = $rg->id;
        }
        foreach ($retiredProposals as $retirement) {
            $allKnownIds[] = $retirement->id;
        }
        // Outcome history is append-only, so a reference to guidance that no longer exists (for
        // example a constraint manifest removed by its owner) cannot be repaired. Such an ID can
        // never be selected, so it does not affect this compilation: report it once as a warning
        // instead of blocking every later compile of the repository.
        $unknownOutcomeIds = [];
        foreach ($outcomes as $outcome) {
            $referencedIds = [];
            if (isset($outcome['guidance_id']) && is_string($outcome['guidance_id'])) {
                $referencedIds[] = $outcome['guidance_id'];
            }
            $guidanceUsed = $outcome['guidance_used'] ?? [];
            $appliedProposals = $outcome['applied_proposals'] ?? [];
            foreach (array_merge($referencedIds, $guidanceUsed, $appliedProposals) as $refId) {
                if (is_string($refId) && !in_array($refId, $allKnownIds, true)) {
                    $unknownOutcomeIds[$refId] = ($unknownOutcomeIds[$refId] ?? 0) + 1;
                }
            }
        }
        foreach ($unknownOutcomeIds as $unknownId => $count) {
            $warnings[] = sprintf(
                "Outcome history references unknown rule ID '%s' (%d record(s)); it is no longer active, removed or retired guidance and is ignored.",
                $unknownId,
                $count,
            );
        }

        // 4. Stale or unapproved check
        foreach ($selectedGuidance as $g) {
            if ($g->status !== 'approved' && $g->status !== 'applied') {
                throw new RecallCompilationBlockedException(sprintf("Conflict: guidance '%s' is not approved or applied (status: %s)", $g->id, $g->status));
            }
        }

        // 5. Constraint validation plan check
        foreach ($selectedGuidance as $g) {
            if ($g->targetType === 'constraint' && $g->validation === []) {
                throw new RecallCompilationBlockedException(sprintf("Conflict: constraint '%s' exists but validation plan omits it.", $g->id));
            }
        }

        // 6. Conflict detection: multiple active guidance with identical targets or duplicate directives
        $guidanceByTarget = [];
        $guidanceByDirective = [];
        foreach ($selectedGuidance as $g) {
            if ($g->target !== null && trim($g->target) !== '') {
                $guidanceByTarget[$g->target][] = $g;
            }
            if ($g->new !== null) {
                $trimmedNew = trim($g->new);
                if ($trimmedNew !== '') {
                    $guidanceByDirective[$trimmedNew][] = $g->id;
                }
            }
        }
        foreach ($guidanceByTarget as $target => $items) {
            if (count($items) < 2) {
                continue;
            }
            $ids = array_map(static fn (RecallGuidance $item): string => $item->id, $items);
            $first = $items[0];
            // The applied proof names the file the guidance was written into. For a file target that is the target
            // itself; for a named target (e.g. a skill) it is the file behind the name. Either way every item must
            // point at the same proven file snapshot, and that snapshot must be the current file content.
            $sourceRef = $first->appliedTargetSourceRef;
            $sameAppliedSnapshot = $first->status === 'applied'
                && $sourceRef !== null
                && trim($sourceRef) !== ''
                && $first->appliedTargetContentHash !== null
                && preg_match('/^[a-f0-9]{64}$/', $first->appliedTargetContentHash) === 1;
            $targetContent = $readTaskFile === null || $sourceRef === null ? null : $readTaskFile($sourceRef);
            $sameAppliedSnapshot = $sameAppliedSnapshot && $targetContent !== null
                && hash('sha256', $targetContent) === $first->appliedTargetContentHash;
            foreach ($items as $item) {
                $sameAppliedSnapshot = $sameAppliedSnapshot
                    && $item->status === 'applied'
                    && ($item->targetType !== 'file' || $sourceRef === $target)
                    && $item->appliedTargetSourceRef === $sourceRef
                    && $item->appliedTargetContentHash === $first->appliedTargetContentHash
                    && $item->new !== null && $item->new !== ''
                    && str_contains($targetContent, $item->new);
            }
            if (!$sameAppliedSnapshot) {
                throw new RecallCompilationBlockedException(sprintf(
                    "Conflict: Multiple active guidance items target '%s' (%s).",
                    $target,
                    implode(', ', $ids)
                ));
            }
        }
        foreach ($guidanceByDirective as $directive => $ids) {
            if (count($ids) > 1) {
                throw new RecallCompilationBlockedException(sprintf(
                    "Conflict: Duplicate directive text detected in multiple guidance items (%s).",
                    implode(', ', $ids)
                ));
            }
        }

        // 7. Contradiction warning: selected guidance targets a relevant rejected proposal target.
        // Rejections outside the task scope are historical data only; sharing a
        // broad target such as MEMORY.md does not make them contradictory. A rejected
        // duplicate of the selected pattern is evidence that the duplicate was declined,
        // not a contradiction of the applied guidance that it duplicates. A DELETE asserts
        // no guidance text; it removes the target, so it cannot contradict a rejection.
        foreach ($selectedGuidance as $g) {
            if (strtoupper(trim($g->action)) === 'DELETE') {
                continue;
            }
            if ($g->target !== null && trim($g->target) !== '') {
                foreach ($selectedRejections as $rj) {
                    if ($this->isSelectedOnlyForLackOfFiles($g, $rj->scope, $rj->tags, $task)) {
                        continue;
                    }
                    if ($this->isDocumentTarget($g) && !$this->hasTagOverlap($g->tags, $task->tags) && !$this->hasTagOverlap($rj->tags, $task->tags) && $this->matchDifferentTaskFiles($g->scope, $rj->scope, $task->files)) {
                        continue;
                    }
                    if (
                        $g->patternKey !== null
                        && $rj->patternKey !== null
                        && $g->patternKey === $rj->patternKey
                    ) {
                        continue;
                    }
                    if ($rj->target !== null && trim($rj->target) !== '' && $g->target === $rj->target) {
                        throw new RecallCompilationBlockedException(sprintf(
                            "Conflict: Selected guidance '%s' targets '%s', which contradicts rejected proposal '%s' (Rejection reason: %s).",
                            $g->id,
                            $g->target,
                            $rj->id,
                            $rj->reason
                        ));
                    }
                }
            }
        }

        // 8. Contradiction warning: selected guidance targets a rule that was retired for cause.
        // Same reasoning as rejected proposals: an unrelated broad target like MEMORY.md must not
        // trip this, so only in-scope retirements ($selectedRetirements) are checked. A retirement
        // that names the selected guidance as its successor is the replacement itself, not a
        // contradiction of it. A DELETE asserts no guidance text, so it cannot contradict a
        // retirement either.
        foreach ($selectedGuidance as $g) {
            if (strtoupper(trim($g->action)) === 'DELETE') {
                continue;
            }
            if ($g->target !== null && trim($g->target) !== '') {
                foreach ($selectedRetirements as $ret) {
                    if ($this->isSelectedOnlyForLackOfFiles($g, $ret->scope, $ret->tags, $task)) {
                        continue;
                    }
                    if (
                        $this->isDocumentTarget($g)
                        && $g->patternKey !== null
                        && $ret->patternKey !== null
                        && $g->patternKey !== $ret->patternKey
                    ) {
                        continue;
                    }
                    if ($this->isDocumentTarget($g) && !$this->hasTagOverlap($g->tags, $task->tags) && !$this->hasTagOverlap($ret->tags, $task->tags) && $this->matchDifferentTaskFiles($g->scope, $ret->scope, $task->files)) {
                        continue;
                    }
                    if ($ret->supersededBy === $g->id) {
                        continue;
                    }
                    if ($ret->target !== null && trim($ret->target) !== '' && $g->target === $ret->target) {
                        throw new RecallCompilationBlockedException(sprintf(
                            "Conflict: Selected guidance '%s' targets '%s', which contradicts retired proposal '%s' (Retirement reason: %s).",
                            $g->id,
                            $g->target,
                            $ret->id,
                            $ret->reason
                        ));
                    }
                }
            }
        }

        // Sort selected items deterministically
        usort($selectedGuidance, static fn(RecallGuidance $a, RecallGuidance $b) => strcmp($a->id, $b->id));
        usort($selectedRejections, static fn(RecallRejection $a, RecallRejection $b) => strcmp($a->id, $b->id));
        usort($selectedConstraints, static fn(ConstraintManifest $a, ConstraintManifest $b) => strcmp($a->id, $b->id));
        usort($evaluatedGuidance, static fn(EvaluatedGuidance $a, EvaluatedGuidance $b) => strcmp($a->guidanceId, $b->guidanceId));

        return new RecallResult($selectedGuidance, $selectedRejections, $warnings, $selectedConstraints, $outcomeStats, $evaluatedGuidance);
    }

    /**
     * @param list<string> $selectedIds
     * @param list<array<string, mixed>> $outcomes
     * @return array<string, array{selected_count: int, helpful_count: int, irrelevant_count: int, harmful_count: int, violation_detected_count: int}>
     */
    private function buildOutcomeStats(array $selectedIds, array $outcomes): array
    {
        $stats = [];
        foreach ($selectedIds as $id) {
            $stats[$id] = [
                'selected_count' => 0,
                'helpful_count' => 0,
                'irrelevant_count' => 0,
                'harmful_count' => 0,
                'violation_detected_count' => 0,
            ];
        }

        foreach ($outcomes as $outcome) {
            if (isset($outcome['guidance_id'], $outcome['outcome']) && is_string($outcome['guidance_id']) && is_string($outcome['outcome'])) {
                $id = $outcome['guidance_id'];
                if (!isset($stats[$id])) {
                    continue;
                }
                $stats[$id]['selected_count']++;
                if ($outcome['outcome'] === OutcomeValue::HELPFUL->value) {
                    $stats[$id]['helpful_count']++;
                }
                if ($outcome['outcome'] === OutcomeValue::IRRELEVANT->value) {
                    $stats[$id]['irrelevant_count']++;
                }
                if ($outcome['outcome'] === OutcomeValue::HARMFUL->value) {
                    $stats[$id]['harmful_count']++;
                }
                continue;
            }

            $selected = $this->stringList($outcome['selected'] ?? array_merge(
                $this->stringList($outcome['guidance_used'] ?? []),
                $this->stringList($outcome['constraints_used'] ?? []),
            ));
            $helpful = $this->stringList($outcome['helpful'] ?? []);
            $irrelevant = $this->stringList($outcome['irrelevant'] ?? []);
            $harmful = $this->stringList($outcome['harmful'] ?? []);
            $referenced = array_values(array_unique([...$selected, ...$helpful, ...$irrelevant, ...$harmful]));

            foreach ($selected as $id) {
                if (isset($stats[$id])) {
                    $stats[$id]['selected_count']++;
                }
            }
            foreach ($helpful as $id) {
                if (isset($stats[$id])) {
                    $stats[$id]['helpful_count']++;
                }
            }
            foreach ($irrelevant as $id) {
                if (isset($stats[$id])) {
                    $stats[$id]['irrelevant_count']++;
                }
            }
            foreach ($harmful as $id) {
                if (isset($stats[$id])) {
                    $stats[$id]['harmful_count']++;
                }
            }
            if (($outcome['result'] ?? null) === 'violation_detected') {
                foreach ($referenced as $id) {
                    if (isset($stats[$id])) {
                        $stats[$id]['violation_detected_count']++;
                    }
                }
            }
        }

        return $stats;
    }

    /**
     * @param mixed $value
     * @return list<string>
     */
    private function stringList(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        return array_values(array_filter($value, 'is_string'));
    }

    /**
     * Decides whether the task is about a constraint's subject.
     *
     * "match": the task text or a read file contains a pattern (`files` lists the files that did).
     * "none": every candidate file was read and none contains a pattern, so the task is not about the subject.
     * "unknown": the content could not be established for at least one candidate, or there is nothing to read.
     * The caller keeps the constraint selected for "unknown", so missing information never hides a rule.
     *
     * @param list<string>                    $patterns
     * @param list<string>                    $candidateFiles
     * @param null|\Closure(string): ?string $readTaskFile
     *
     * @return array{outcome: 'match'|'none'|'unknown', files: list<string>}
     */
    private function matchSubject(array $patterns, TaskBrief $task, array $candidateFiles, ?\Closure $readTaskFile): array
    {
        $taskText = $task->description . "\n" . implode("\n", $task->acceptanceCriteria);
        if ($this->containsAnyPattern($taskText, $patterns)) {
            return ['outcome' => 'match', 'files' => []];
        }
        if ($readTaskFile === null || $candidateFiles === []) {
            return ['outcome' => 'unknown', 'files' => []];
        }

        $matched = [];
        $undecidable = false;
        foreach ($candidateFiles as $file) {
            $content = $readTaskFile($file);
            if ($content === null) {
                $undecidable = true;

                continue;
            }
            if ($this->containsAnyPattern($content, $patterns)) {
                $matched[] = $file;
            }
        }

        if ($matched !== []) {
            return ['outcome' => 'match', 'files' => $matched];
        }

        return ['outcome' => $undecidable ? 'unknown' : 'none', 'files' => []];
    }

    /**
     * @param list<string> $patterns
     */
    private function containsAnyPattern(string $text, array $patterns): bool
    {
        foreach ($patterns as $pattern) {
            if ($pattern !== '' && str_contains($text, $pattern)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A Markdown file or a named skill (one SKILL.md) is a shared document: it can hold unrelated guidance for
     * different task files, so a rejection or retirement on the same target is not by itself a contradiction.
     */
    private function isDocumentTarget(RecallGuidance $guidance): bool
    {
        return $guidance->target !== null
            && (str_ends_with($guidance->target, '.md') || $guidance->targetType === 'skill');
    }

    /**
     * Without task files every rejection and retirement counts as a match, so that none is missed. That does not show
     * that one of another path is about this task, so it does not contradict a rule that only its global scope
     * selected. A tag that the task shares with either of the two does show it, and then the conflict stays.
     *
     * @param list<string> $historyScope
     * @param list<string> $historyTags
     */
    private function isSelectedOnlyForLackOfFiles(RecallGuidance $guidance, array $historyScope, array $historyTags, TaskBrief $task): bool
    {
        return $task->files === []
            && !$this->isGlobalScope($historyScope)
            && !$this->hasTagOverlap($historyTags, $task->tags)
            && !$this->hasTagOverlap($guidance->tags, $task->tags);
    }

    /**
     * @param list<string> $firstScopes
     * @param list<string> $secondScopes
     * @param list<string> $taskFiles
     */
    private function matchDifferentTaskFiles(array $firstScopes, array $secondScopes, array $taskFiles): bool
    {
        $first = $this->matchingTaskFiles($firstScopes, $taskFiles);
        $second = $this->matchingTaskFiles($secondScopes, $taskFiles);

        return $first !== [] && $second !== [] && array_intersect($first, $second) === [];
    }

    /**
     * @param list<string> $guidanceScopes
     * @param list<string> $taskFiles
     * @return list<string>
     */
    private function matchingTaskFiles(array $guidanceScopes, array $taskFiles): array
    {
        if (!$this->matchesAnyScope($guidanceScopes, $taskFiles)) {
            return [];
        }
        if ($this->isGlobalScope($guidanceScopes) || $taskFiles === []) {
            return $taskFiles;
        }

        $matched = [];
        foreach ($guidanceScopes as $scope) {
            $scope = trim($scope);
            if ($scope === '') {
                continue;
            }
            $scopeNormalized = rtrim(str_replace('\\', '/', $scope), '/');
            foreach ($taskFiles as $taskFile) {
                $taskFileNormalized = rtrim(str_replace('\\', '/', trim($taskFile)), '/');
                if ($this->isPatternScope($scopeNormalized)) {
                    if ($this->patternMatchesFile($scopeNormalized, $taskFileNormalized)) {
                        $matched[] = $taskFile;
                    }

                    continue;
                }
                if (
                    $taskFileNormalized === $scopeNormalized
                    ||
                    str_starts_with($taskFileNormalized, $scopeNormalized . '/')
                    ||
                    str_starts_with($scopeNormalized, $taskFileNormalized . '/')
                ) {
                    $matched[] = $taskFile;
                }
            }
        }

        return array_values(array_unique($matched));
    }

    /**
     * @param list<string> $scope
     */
    private function selectionReason(array $scope, bool $pathMatched): SelectionReason
    {
        if ($this->isGlobalScope($scope)) {
            return SelectionReason::GLOBAL;
        }

        return $pathMatched ? SelectionReason::SCOPE_OVERLAP : SelectionReason::TAG_OVERLAP;
    }

    /**
     * @param list<string> $itemTags
     * @param list<string> $taskTags
     */
    private function hasTagOverlap(array $itemTags, array $taskTags): bool
    {
        return $itemTags !== [] && $taskTags !== [] && array_intersect($itemTags, $taskTags) !== [];
    }

    /**
     * No scope at all is global too.
     *
     * @param list<string> $scope
     */
    private function isGlobalScope(array $scope): bool
    {
        if ($scope === []) {
            return true;
        }

        foreach ($scope as $scopePrefix) {
            $normalized = trim($scopePrefix);
            if ($normalized === '/' || $normalized === '*' || $normalized === '') {
                return true;
            }
        }

        return false;
    }

    private function guidanceType(?string $targetType, string $id): GuidanceType
    {
        return GuidanceType::fromTargetType($targetType, $id);
    }

    /**
     * A scope entry with * or ? is a file pattern, not a directory prefix. Before patterns were supported such
     * an entry was compared as a literal path and never matched, so a pattern scope only ever excluded guidance.
     */
    private function isPatternScope(string $scope): bool
    {
        return str_contains($scope, '*') || str_contains($scope, '?');
    }

    /**
     * A pattern without a slash (for example *_UnitCest.php) matches the file name anywhere in the tree; a pattern
     * with a slash matches the whole path, and also everything below a matching directory. * crosses directories.
     */
    private function patternMatchesFile(string $pattern, string $file): bool
    {
        if (!str_contains($pattern, '/')) {
            return fnmatch($pattern, basename($file));
        }

        return fnmatch($pattern, $file) || fnmatch($pattern . '/*', $file);
    }

    /**
     * @param list<string> $guidanceScopes
     * @param list<string> $taskFiles
     */
    private function matchesAnyScope(array $guidanceScopes, array $taskFiles): bool
    {
        // If guidance has no scope, treat as global
        if ($guidanceScopes === []) {
            return true;
        }

        foreach ($guidanceScopes as $gs) {
            $gs = trim($gs);
            if ($gs === '/' || $gs === '*' || $gs === '') {
                return true;
            }

            // Without task files every rejection and retirement counts as a match, so that none is missed. Guidance and
            // constraints need more than that: a global scope or a tag, see decide().
            if ($taskFiles === []) {
                return true;
            }

            foreach ($taskFiles as $tf) {
                $tf = trim($tf);
                if ($tf === '/' || $tf === '*' || $tf === '') {
                    return true;
                }

                if ($tf === $gs) {
                    return true;
                }

                // Check directory prefix matches
                $gsNormalized = rtrim(str_replace('\\', '/', $gs), '/');
                $tfNormalized = rtrim(str_replace('\\', '/', $tf), '/');

                if ($this->isPatternScope($gsNormalized)) {
                    if ($this->patternMatchesFile($gsNormalized, $tfNormalized)) {
                        return true;
                    }

                    continue;
                }
                if (str_starts_with($tfNormalized, $gsNormalized . '/')) {
                    return true;
                }
                if (str_starts_with($gsNormalized, $tfNormalized . '/')) {
                    return true;
                }
            }
        }

        return false;
    }
}
