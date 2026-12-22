<?php

declare(strict_types=1);

namespace voku\AgentRecallCompiler\Tests;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use voku\AgentRecallCompiler\Output\CompiledRecallOutputReader;

/** @internal */
final class CompiledRecallOutputReaderTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/recall-output-' . bin2hex(random_bytes(6));
        if (!mkdir($this->dir, 0o775, true) && !is_dir($this->dir)) {
            throw new RuntimeException('Unable to create fixture directory.');
        }
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            is_dir($file) ? $this->removeDirectory($file) : unlink($file);
        }
        rmdir($this->dir);
    }

    public function testAbsentOutputIsReportedAsAbsentRatherThanEmpty(): void
    {
        self::assertNull((new CompiledRecallOutputReader())->read($this->dir));
    }

    public function testCurrentOutputAnswersIdentityAndSelectionQuestions(): void
    {
        $this->writeMeta(['compilation_id' => 'c-1', 'bundle_sha256' => 'sha256:' . str_repeat('a', 64)]);
        $this->writeBundle('ABC-123', 2);
        file_put_contents($this->dir . '/recall-log.draft.json', '{}');

        $output = (new CompiledRecallOutputReader())->read($this->dir);

        self::assertNotNull($output);
        self::assertSame('c-1', $output->compilationId());
        self::assertTrue($output->describesTask('ABC-123'));
        self::assertTrue($output->bindsTo('ABC-123', 2));
        self::assertFalse($output->isBlocked());
        self::assertTrue($output->isComplete());
        self::assertSame(['src/Foo.php'], $output->taskFiles());
        self::assertTrue($output->hasOutcomeDraft());
        self::assertSame(['g-1'], $output->selectedGuidance());
        self::assertSame(['constraint-1'], $output->selectedConstraints());
        self::assertSame([], $output->integrityFailures());
    }

    public function testCompiledBriefingIsProjectedWithOwnerPathDigestAndContent(): void
    {
        $root = $this->dir . '/root';
        mkdir($root . '/ABC-123', 0o775, true);
        $content = "# Briefing\n\nUse owner facts.\n";
        file_put_contents($root . '/ABC-123/meta.json', json_encode([
            'schema_version' => '1.0',
            'task_id' => 'ABC-123',
            'compilation_id' => 'c-briefing',
            'output_hashes' => [],
        ], JSON_THROW_ON_ERROR));
        file_put_contents($root . '/ABC-123/system.md', $content);

        $briefing = (new CompiledRecallOutputReader())->briefingForTask($root, 'ABC-123');

        self::assertNotNull($briefing);
        self::assertSame($root . '/ABC-123/system.md', $briefing->path);
        self::assertSame('sha256:' . hash('sha256', $content), $briefing->sha256);
        self::assertSame($content, $briefing->content);
    }

    public function testBriefingBesideABlockedCompilationIsNotRead(): void
    {
        $root = $this->writeReviewerOutput("# Builder\n", "# Reviewer\n", advertise: true);
        file_put_contents($root . '/ABC-123/meta.json', json_encode([
            'schema_version' => '1.0',
            'task_id' => 'ABC-123',
            'compilation_id' => 'c-blocked',
            'blocked' => true,
            'block_reason' => 'conflict',
            'output_hashes' => [],
        ], JSON_THROW_ON_ERROR));

        $reader = new CompiledRecallOutputReader();

        self::assertNull($reader->briefingForTask($root, 'ABC-123'));
        self::assertNull($reader->reviewerBriefingForTask($root, 'ABC-123'));
        self::assertSame('conflict', $reader->readForTask($root, 'ABC-123')?->blockReason());
    }

    public function testReviewerBriefingIsReadWithVerifiedContentNextToTheBuilderBriefing(): void
    {
        $root = $this->writeReviewerOutput("# Builder\n", "# Reviewer\n", advertise: true);

        $reader = new CompiledRecallOutputReader();
        $reviewer = $reader->reviewerBriefingForTask($root, 'ABC-123');
        $builder = $reader->briefingForTask($root, 'ABC-123');

        self::assertNotNull($reviewer);
        self::assertSame($root . '/ABC-123/system.reviewer.md', $reviewer->path);
        self::assertSame('sha256:' . hash('sha256', "# Reviewer\n"), $reviewer->sha256);
        self::assertSame("# Reviewer\n", $reviewer->content);
        self::assertNotNull($builder);
        self::assertSame("# Builder\n", $builder->content);
        self::assertSame([], $reader->read($root . '/ABC-123')?->integrityFailures());
    }

    public function testOutputWrittenBeforeTheReviewerBriefingReportsItAbsentAndStillVerifies(): void
    {
        $root = $this->writeReviewerOutput("# Builder\n", null, advertise: false);

        $reader = new CompiledRecallOutputReader();

        self::assertNull($reader->reviewerBriefingForTask($root, 'ABC-123'));
        self::assertSame("# Builder\n", $reader->briefingForTask($root, 'ABC-123')?->content);
        self::assertSame([], $reader->read($root . '/ABC-123')?->integrityFailures());
    }

    public function testUnadvertisedReviewerFileFromAnotherCompilationIsNotRead(): void
    {
        $root = $this->writeReviewerOutput("# Builder\n", null, advertise: false);
        file_put_contents($root . '/ABC-123/system.reviewer.md', "# Stray reviewer\n");

        self::assertNull((new CompiledRecallOutputReader())->reviewerBriefingForTask($root, 'ABC-123'));
    }

    public function testTamperedReviewerBriefingIsInvalidNotLegacy(): void
    {
        $root = $this->writeReviewerOutput("# Builder\n", "# Reviewer\n", advertise: true);
        file_put_contents($root . '/ABC-123/system.reviewer.md', "# Reviewer, edited\n");

        $reader = new CompiledRecallOutputReader();
        self::assertSame(
            ['compiled Recall output file is stale: system.reviewer.md'],
            $reader->read($root . '/ABC-123')?->integrityFailures(),
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('reviewer briefing does not match its recorded hash');
        $reader->reviewerBriefingForTask($root, 'ABC-123');
    }

    public function testAdvertisedButMissingReviewerBriefingIsInvalidNotLegacy(): void
    {
        $root = $this->writeReviewerOutput("# Builder\n", "# Reviewer\n", advertise: true);
        unlink($root . '/ABC-123/system.reviewer.md');

        $reader = new CompiledRecallOutputReader();
        self::assertSame(
            ['compiled Recall output is missing recorded file: system.reviewer.md'],
            $reader->read($root . '/ABC-123')?->integrityFailures(),
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('advertised reviewer briefing is missing');
        $reader->reviewerBriefingForTask($root, 'ABC-123');
    }

    public function testCompiledBriefingUsesOwnerTaskResolutionWithoutFallingPastCanonicalOutput(): void
    {
        $root = $this->dir . '/root';
        mkdir($root . '/ABC-123', 0o775, true);
        mkdir($root . '/current', 0o775, true);
        foreach ([
            $root . '/ABC-123/meta.json' => 'canonical',
            $root . '/current/meta.json' => 'current',
        ] as $path => $compilationId) {
            file_put_contents($path, json_encode([
                'schema_version' => '1.0',
                'task_id' => 'ABC-123',
                'compilation_id' => $compilationId,
                'output_hashes' => [],
            ], JSON_THROW_ON_ERROR));
        }
        file_put_contents($root . '/current/system.md', 'legacy briefing');

        self::assertNull((new CompiledRecallOutputReader())->briefingForTask($root, 'ABC-123'));
    }

    public function testCompiledBriefingCanUseExplicitLegacyCurrentTaskProjection(): void
    {
        $root = $this->dir . '/root';
        mkdir($root . '/current', 0o775, true);
        file_put_contents($root . '/current/meta.json', json_encode([
            'schema_version' => '1.0',
            'task_id' => 'ABC-123',
            'compilation_id' => 'c-current',
            'output_hashes' => [],
        ], JSON_THROW_ON_ERROR));
        file_put_contents($root . '/current/system.md', 'legacy briefing');

        $briefing = (new CompiledRecallOutputReader())->briefingForTask($root, 'ABC-123');

        self::assertNotNull($briefing);
        self::assertSame('legacy briefing', $briefing->content);
        self::assertNull((new CompiledRecallOutputReader())->briefingForTask($root, 'OTHER-9'));
    }

    public function testMetadataNamingAnotherTaskIsDetectedSeparatelyFromBinding(): void
    {
        $this->writeMeta(['task_id' => 'OTHER-9']);
        $this->writeBundle('OTHER-9', 1);

        $output = (new CompiledRecallOutputReader())->read($this->dir);

        self::assertNotNull($output);
        self::assertFalse($output->describesTask('ABC-123'));
        self::assertTrue($output->describesTask('OTHER-9'));
    }

    public function testMetadataWithoutTaskIdentityMatchesNoTask(): void
    {
        file_put_contents($this->dir . '/meta.json', json_encode([
            'schema_version' => '1.0',
            'compilation_id' => 'c-1',
        ], JSON_THROW_ON_ERROR));

        $output = (new CompiledRecallOutputReader())->read($this->dir);

        self::assertNotNull($output);
        self::assertFalse($output->describesTask('ABC-123'));
        self::assertFalse($output->describesTask('OTHER-9'));
    }

    public function testReadForTaskOwnsLegacyCurrentFallback(): void
    {
        $root = $this->dir . '/root';
        mkdir($root . '/current', 0o775, true);
        file_put_contents($root . '/current/meta.json', json_encode([
            'schema_version' => '1.0',
            'task_id' => 'ABC-123',
            'compilation_id' => 'c-current',
            'output_hashes' => [],
        ], JSON_THROW_ON_ERROR));

        $reader = new CompiledRecallOutputReader();
        $output = $reader->readForTask($root, 'ABC-123');

        self::assertNotNull($output);
        self::assertSame('c-current', $output->compilationId());
        self::assertNull($reader->readForTask($root, 'OTHER-9'));
    }

    public function testCanonicalTaskOutputWinsOverLegacyCurrentProjection(): void
    {
        $root = $this->dir . '/root';
        mkdir($root . '/ABC-123', 0o775, true);
        mkdir($root . '/current', 0o775, true);
        foreach ([
            $root . '/ABC-123/meta.json' => 'canonical',
            $root . '/current/meta.json' => 'current',
        ] as $path => $compilationId) {
            file_put_contents($path, json_encode([
                'schema_version' => '1.0',
                'task_id' => 'ABC-123',
                'compilation_id' => $compilationId,
                'output_hashes' => [],
            ], JSON_THROW_ON_ERROR));
        }

        $output = (new CompiledRecallOutputReader())->readForTask($root, 'ABC-123');

        self::assertNotNull($output);
        self::assertSame('canonical', $output->compilationId());
    }

    public function testOutputCompiledForAnotherRevisionDoesNotBind(): void
    {
        $this->writeMeta();
        $this->writeBundle('ABC-123', 1);

        $output = (new CompiledRecallOutputReader())->read($this->dir);

        self::assertNotNull($output);
        self::assertTrue($output->bindsTo('ABC-123', 1));
        self::assertFalse($output->bindsTo('ABC-123', 2), 'A newer Contract revision must not accept older output.');
        self::assertFalse($output->bindsTo('OTHER-1', 1), 'Another task must not accept this output.');
    }

    public function testSnapshotWithoutBundleIsIncompleteNotMerelyUnbound(): void
    {
        $this->writeMeta(['snapshot_sha256' => 'sha256:' . str_repeat('b', 64)]);

        $output = (new CompiledRecallOutputReader())->read($this->dir);

        self::assertNotNull($output);
        self::assertFalse($output->isComplete());
        self::assertFalse($output->bindsTo('ABC-123', 1));
    }

    public function testBlockedCompilationReportsItsReason(): void
    {
        $this->writeMeta(['blocked' => true, 'block_reason' => 'no guidance available']);

        $output = (new CompiledRecallOutputReader())->read($this->dir);

        self::assertNotNull($output);
        self::assertTrue($output->isBlocked());
        self::assertSame('no guidance available', $output->blockReason());
    }

    public function testFactsPreserveTypedPayloadProvenanceAndScope(): void
    {
        $this->writeMeta();
        file_put_contents($this->dir . '/facts.json', json_encode([
            'schema_version' => '1.0',
            'bundle_sha256' => str_repeat('a', 64),
            'facts' => [
                [
                    'type' => 'kanban',
                    'source_ref' => 'todo/cards/ABC-123.md',
                    'scope' => ['src/Foo.php'],
                    'payload' => ['card' => ['title' => 'ABC-123']],
                ],
                ['payload' => ['no' => 'type']],
                ['type' => 'navigation', 'payload' => []],
            ],
        ], JSON_THROW_ON_ERROR));

        $output = (new CompiledRecallOutputReader())->read($this->dir);
        self::assertNotNull($output);
        self::assertTrue($output->hasFacts());
        self::assertTrue($output->areFactsReadable());
        $facts = $output->facts();

        self::assertCount(2, $facts);
        self::assertSame('kanban', $facts[0]->type);
        self::assertSame(['card' => ['title' => 'ABC-123']], $facts[0]->payload);
        self::assertSame('todo/cards/ABC-123.md', $facts[0]->sourceRef);
        self::assertSame(['src/Foo.php'], $facts[0]->scope);
        self::assertSame('navigation', $facts[1]->type);
    }

    public function testOnlyEvidenceSuppressedPrecedentsAreReportedAsMaintenance(): void
    {
        $this->writeMeta();
        $precedent = static fn (string $noteId, string $state, bool $render): array => [
            'type' => 'learning_precedent',
            'source_ref' => 'agent-learning:' . $noteId,
            'scope' => ['src/Roles.php', 'src/RoleSync.php'],
            'payload' => [
                'note_id' => $noteId,
                'pattern_key' => 'roles.desired_state',
                'title' => 'Store member-scoped rights as desired state',
                'evidence_state' => $state,
                'matching_task_files' => ['src/Roles.php'],
                'matching_note_scope' => ['src/Roles.php'],
                'content' => $render ? ['guidance' => 'Keep desired roles separate from applied roles.'] : [],
                'render' => $render,
            ],
        ];
        file_put_contents($this->dir . '/facts.json', json_encode([
            'schema_version' => '1.0',
            'bundle_sha256' => str_repeat('a', 64),
            'facts' => [
                $precedent('learning-note.2026-09-10.bbbbbb', 'review_needed', false),
                $precedent('learning-note.2026-09-10.cccccc', 'current', true),
                // Healthy but over the rendering budget: not a maintenance signal.
                $precedent('learning-note.2026-09-10.dddddd', 'current', false),
                $precedent('learning-note.2026-09-10.aaaaaa', 'no_hashable_repository_evidence', false),
            ],
        ], JSON_THROW_ON_ERROR));

        $output = (new CompiledRecallOutputReader())->read($this->dir);
        self::assertNotNull($output);
        $suppressed = $output->suppressedLearningPrecedents();

        self::assertSame(
            ['learning-note.2026-09-10.aaaaaa', 'learning-note.2026-09-10.bbbbbb'],
            array_map(static fn ($p) => $p->noteId, $suppressed),
        );
        self::assertSame('review_needed', $suppressed[1]->evidenceState);
        self::assertSame('roles.desired_state', $suppressed[1]->patternKey);
        self::assertSame(['src/Roles.php'], $suppressed[1]->matchingTaskFiles);
        self::assertSame(['src/Roles.php', 'src/RoleSync.php'], $suppressed[1]->noteScope);
        self::assertSame(['src/Roles.php'], $suppressed[1]->matchingNoteScope);

        $rendered = $output->renderedLearningPrecedents();
        self::assertSame(['learning-note.2026-09-10.cccccc'], array_map(static fn ($p) => $p->noteId, $rendered));
        self::assertSame('Store member-scoped rights as desired state', $rendered[0]->title);
        self::assertSame('Keep desired roles separate from applied roles.', $rendered[0]->guidance);
        self::assertSame(['src/Roles.php'], $rendered[0]->matchingTaskFiles);
        self::assertSame(['src/Roles.php', 'src/RoleSync.php'], $rendered[0]->noteScope);
        self::assertSame(['src/Roles.php'], $rendered[0]->matchingNoteScope);
    }

    public function testRenderedPrecedentsFollowBriefingRankAndTheSelectionReportsFinalDecision(): void
    {
        $bundle = str_repeat('b', 64);
        $this->writeMeta(['bundle_sha256' => $bundle]);
        $precedent = static fn (string $noteId, int $specificity, string $pattern): array => [
            'type' => 'learning_precedent',
            'source_ref' => 'agent-learning:' . $noteId,
            'payload' => [
                'note_id' => $noteId,
                'pattern_key' => $pattern,
                'title' => 'Title ' . $noteId,
                'evidence_state' => 'current',
                'matching_task_files' => ['src/Foo.php'],
                'scope_specificity' => $specificity,
                'content' => ['guidance' => 'Guidance ' . $noteId],
                'render' => true,
            ],
        ];
        // Persisted in id order; the briefing ranks the exact-file note (z) above the directory note (a).
        file_put_contents($this->dir . '/facts.json', json_encode([
            'schema_version' => '1.0',
            'bundle_sha256' => $bundle,
            'facts' => [
                $precedent('learning-note.a', 4, 'pattern.a'),
                $precedent('learning-note.covered', 20000, 'pattern.covered'),
                $precedent('learning-note.z', 10011, 'pattern.z'),
            ],
        ], JSON_THROW_ON_ERROR));

        $ids = static fn (array $precedents): array => array_map(static fn ($p) => $p->noteId, $precedents);
        $reader = new CompiledRecallOutputReader();

        // Without a selection report the provider's render flag decides, in rank order.
        $eligibilityOnly = $reader->read($this->dir);
        self::assertNotNull($eligibilityOnly);
        self::assertFalse($eligibilityOnly->hasFinalLearningPrecedentSelection());
        self::assertSame(
            ['learning-note.covered', 'learning-note.z', 'learning-note.a'],
            $ids($reader->read($this->dir)?->renderedLearningPrecedents() ?? []),
        );

        // The bound selection report records that active guidance covered one note.
        $explain = static fn (string $noteId, bool $selected): array => [
            'id' => 'learning-precedent:' . $noteId,
            'kind' => 'learning_precedent',
            'selected' => $selected,
            'subject_id' => $noteId,
        ];
        file_put_contents($this->dir . '/selection-report.json', json_encode([
            'schema_version' => '1.0',
            'bundle_sha256' => $bundle,
            'context_explain' => [
                $explain('learning-note.a', true),
                $explain('learning-note.covered', false),
                $explain('learning-note.z', true),
            ],
        ], JSON_THROW_ON_ERROR));
        self::assertSame(['learning-note.z', 'learning-note.a'], $ids($reader->read($this->dir)?->renderedLearningPrecedents() ?? []));
        $final = $reader->read($this->dir);
        self::assertNotNull($final);
        self::assertTrue($final->hasFinalLearningPrecedentSelection());

        // A report bound to another bundle is not trusted.
        file_put_contents($this->dir . '/selection-report.json', json_encode([
            'schema_version' => '1.0',
            'bundle_sha256' => str_repeat('c', 64),
            'context_explain' => [$explain('learning-note.z', true)],
        ], JSON_THROW_ON_ERROR));
        self::assertSame(
            ['learning-note.covered', 'learning-note.z', 'learning-note.a'],
            $ids($reader->read($this->dir)?->renderedLearningPrecedents() ?? []),
        );
    }

    public function testCorruptFactsAreReportedSeparatelyFromMissingFacts(): void
    {
        $this->writeMeta();
        file_put_contents($this->dir . '/facts.json', '{"facts":');

        $output = (new CompiledRecallOutputReader())->read($this->dir);

        self::assertNotNull($output);
        self::assertTrue($output->hasFacts());
        self::assertFalse($output->areFactsReadable());
        self::assertSame([], $output->facts());
    }

    public function testMissingFactsRemainAbsentAndReadable(): void
    {
        $this->writeMeta();

        $output = (new CompiledRecallOutputReader())->read($this->dir);

        self::assertNotNull($output);
        self::assertFalse($output->hasFacts());
        self::assertTrue($output->areFactsReadable());
        self::assertSame([], $output->facts());
        self::assertFalse($output->hasOutcomeDraft());
    }

    public function testCorruptBundleIsReportedRatherThanThrown(): void
    {
        $this->writeMeta();
        file_put_contents($this->dir . '/recall.bundle.json', '{"task":');

        $output = (new CompiledRecallOutputReader())->read($this->dir);

        self::assertNotNull($output, 'A corrupt bundle must stay recoverable, not fail the whole read.');
        self::assertTrue($output->hasBundle());
        self::assertFalse($output->isBundleReadable());
        self::assertFalse($output->bindsTo('ABC-123', 1));
    }

    public function testListShapedBundleIsReportedAsCorrupt(): void
    {
        $this->writeMeta();
        file_put_contents($this->dir . '/recall.bundle.json', '[]');

        $output = (new CompiledRecallOutputReader())->read($this->dir);

        self::assertNotNull($output);
        self::assertTrue($output->hasBundle());
        self::assertFalse($output->isBundleReadable());
    }

    public function testOutputIntegrityReportsMissingStaleAndUnsafeRecordedFiles(): void
    {
        file_put_contents($this->dir . '/current.md', 'current');
        file_put_contents($this->dir . '/stale.md', 'actual');
        $this->writeMeta([
            'output_hashes' => [
                'current.md' => hash('sha256', 'current'),
                'missing.md' => hash('sha256', 'missing'),
                'stale.md' => hash('sha256', 'expected'),
                '../outside.md' => hash('sha256', 'outside'),
            ],
        ]);

        $output = (new CompiledRecallOutputReader())->read($this->dir);

        self::assertNotNull($output);
        self::assertSame([
            'compiled Recall output is missing recorded file: missing.md',
            'compiled Recall output file is stale: stale.md',
            'compiled Recall output records an unsafe relative path: ../outside.md',
        ], $output->integrityFailures());
    }

    public function testMalformedOutputIntegrityManifestIsReportedByOwner(): void
    {
        $this->writeMeta(['output_hashes' => 'not-a-map']);

        $output = (new CompiledRecallOutputReader())->read($this->dir);

        self::assertNotNull($output);
        self::assertSame(['compiled Recall output integrity manifest is malformed'], $output->integrityFailures());
    }

    public function testUnreadableOutputFailsLoudlyInsteadOfLookingEmpty(): void
    {
        file_put_contents($this->dir . '/meta.json', '{"compilation_id":');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid Recall output JSON');

        (new CompiledRecallOutputReader())->read($this->dir);
    }

    public function testListShapedMetadataFailsLoudly(): void
    {
        file_put_contents($this->dir . '/meta.json', '[]');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('must decode to an object');

        (new CompiledRecallOutputReader())->read($this->dir);
    }

    /** @param array<string, mixed> $overrides */
    private function writeMeta(array $overrides = []): void
    {
        file_put_contents($this->dir . '/meta.json', json_encode($overrides + [
            'schema_version' => '1.0',
            'task_id' => 'ABC-123',
            'task_files' => ['src/Foo.php'],
            'compilation_id' => 'c-1',
            'selected_guidance' => ['g-1'],
            'selected_constraints' => [[
                'id' => 'constraint-1',
                'engine' => 'phpstan',
                'rule_identifier' => 'foo.rule',
                'source_proposal' => 'proposal-1',
                'selection_reason' => 'constraint_scope',
            ]],
            'output_hashes' => [],
        ], JSON_THROW_ON_ERROR));
    }

    private function writeReviewerOutput(string $builder, ?string $reviewer, bool $advertise): string
    {
        $root = $this->dir . '/root';
        mkdir($root . '/ABC-123', 0o775, true);
        $hashes = ['system.md' => hash('sha256', $builder)];
        file_put_contents($root . '/ABC-123/system.md', $builder);
        if ($reviewer !== null) {
            file_put_contents($root . '/ABC-123/system.reviewer.md', $reviewer);
            if ($advertise) {
                $hashes['system.reviewer.md'] = hash('sha256', $reviewer);
            }
        }
        file_put_contents($root . '/ABC-123/meta.json', json_encode([
            'schema_version' => '1.0',
            'task_id' => 'ABC-123',
            'compilation_id' => 'c-reviewer',
            'output_hashes' => $hashes,
        ], JSON_THROW_ON_ERROR));

        return $root;
    }

    private function writeBundle(string $taskId, int $revision): void
    {
        file_put_contents($this->dir . '/recall.bundle.json', json_encode([
            'task' => ['id' => $taskId, 'revision' => $revision],
        ], JSON_THROW_ON_ERROR));
    }

    private function removeDirectory(string $path): void
    {
        foreach (glob($path . '/*') ?: [] as $entry) {
            is_dir($entry) ? $this->removeDirectory($entry) : unlink($entry);
        }
        rmdir($path);
    }
}
