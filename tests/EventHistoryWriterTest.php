<?php

declare(strict_types=1);

namespace voku\AgentRecallCompiler\Tests;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use voku\AgentLearning\RecallCompilationRecord;
use voku\AgentLearning\RecallSelectionEventRepository;
use voku\AgentRecallCompiler\EventHistoryWriter;
use voku\AgentRecallCompiler\ExclusionReason;
use voku\AgentRecallCompiler\GuidanceOutcomeEvent;
use voku\AgentRecallCompiler\GuidanceType;
use voku\AgentRecallCompiler\OutcomeValue;
use voku\AgentRecallCompiler\RecallSelectionEvent;
use voku\AgentRecallCompiler\SelectionReason;

final class EventHistoryWriterTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-recall-event-history-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/history', 0777, true);
    }

    protected function tearDown(): void
    {
        $history = $this->root . '/history';
        foreach (glob($history . '/{,.}*', GLOB_BRACE) ?: [] as $path) {
            if (basename($path) === '.' || basename($path) === '..') {
                continue;
            }
            is_dir($path) ? rmdir($path) : unlink($path);
        }
        rmdir($history);
        rmdir($this->root);
    }

    public function testNextEventIdContinuesTodaysHighestSuffixOnly(): void
    {
        $today = (new DateTimeImmutable('now'))->format('Y-m-d');
        $this->writeSelections([
            $this->selection('recall-selection.2020-01-01.900', 'compilation.old', 'g-1'),
            $this->selection('recall-selection.' . $today . '.004', 'compilation.a', 'g-1'),
            $this->selection('recall-selection.' . $today . '.011', 'compilation.a', 'g-2'),
        ]);

        self::assertSame(
            'recall-selection.' . $today . '.012',
            (new EventHistoryWriter())->nextEventId($this->root, 'recall-selections.jsonl', 'recall-selection'),
        );
    }

    public function testAppendWritesOneRecordPerCompilationThatGivesBackEveryEvent(): void
    {
        $selected = new RecallSelectionEvent(
            'recall-selection.2026-06-18.001', 'compilation.a', 'TASK-1', 'g-1', GuidanceType::SKILL, true, true,
            SelectionReason::SCOPE_OVERLAP, null, ['src/A.php'], '2026-06-18T10:00:00+00:00', 'not judged in this task',
        );
        $batch = [
            $selected,
            $this->selection('recall-selection.2026-06-18.002', 'compilation.a', 'g-2'),
            $this->selection('recall-selection.2026-06-18.003', 'compilation.a', 'g-3'),
            $this->selection('recall-selection.2026-06-18.004', 'compilation.b', 'g-2'),
        ];

        (new EventHistoryWriter())->append($this->root, $batch, []);

        $lines = file($this->selectionPath(), FILE_IGNORE_NEW_LINES) ?: [];
        self::assertCount(2, $lines, 'One line per compilation.');
        $record = json_decode($lines[0], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('2.0', $record['schema_version']);
        self::assertSame(
            ['no_scope_overlap' => ['memory' => ['g-2' => 'recall-selection.2026-06-18.002', 'g-3' => 'recall-selection.2026-06-18.003']]],
            $record['excluded'],
        );
        self::assertSame(['recall-selection.2026-06-18.001'], array_column($record['selections'], 'id'));

        $written = [...$this->eventsOn($lines[0]), ...$this->eventsOn($lines[1])];
        self::assertEqualsCanonicalizing(array_map(static fn (RecallSelectionEvent $event): array => $event->toArray(), $batch), $written);
        $loaded = (new RecallSelectionEventRepository())->load($this->root);
        self::assertSame(array_map(static fn (RecallSelectionEvent $event): string => $event->id, $batch), array_map(static fn ($event): string => $event->id, $loaded), 'agent-learning reads the same events.');
    }

    public function testNextEventIdSeesTodaysIdsInsideACompilationRecord(): void
    {
        $today = (new DateTimeImmutable('now'))->format('Y-m-d');
        $this->writeSelections([$this->selection('recall-selection.' . $today . '.002', 'compilation.old', 'g-1')]);
        (new EventHistoryWriter())->append($this->root, [
            $this->selection('recall-selection.' . $today . '.007', 'compilation.a', 'g-1'),
            $this->selection('recall-selection.' . $today . '.009', 'compilation.a', 'g-2'),
        ], []);

        self::assertSame(
            'recall-selection.' . $today . '.010',
            (new EventHistoryWriter())->nextEventId($this->root, 'recall-selections.jsonl', 'recall-selection'),
        );
    }

    public function testAppendRejectsAnEventAlreadyInsideACompilationRecord(): void
    {
        (new EventHistoryWriter())->append($this->root, [
            $this->selection('recall-selection.2026-06-18.001', 'compilation.a', 'g-1'),
            $this->selection('recall-selection.2026-06-18.002', 'compilation.a', 'g-2'),
        ], []);

        try {
            (new EventHistoryWriter())->append($this->root, [$this->selection('recall-selection.2026-06-18.002', 'compilation.b', 'g-1')], []);
            self::fail('An id inside a compilation record is taken.');
        } catch (RuntimeException $exception) {
            self::assertSame('duplicate selection event id: recall-selection.2026-06-18.002', $exception->getMessage());
        }

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('duplicate selection event for compilation compilation.a and subject g-2');

        (new EventHistoryWriter())->append($this->root, [$this->selection('recall-selection.2026-06-18.003', 'compilation.a', 'g-2')], []);
    }

    public function testAppendRejectsAnInvalidCompilationRecordItHasToCheck(): void
    {
        file_put_contents($this->selectionPath(), json_encode(['schema_version' => '2.0', 'record_type' => 'recall-compilation', 'compilation_id' => 'compilation.a'], JSON_THROW_ON_ERROR) . "\n");

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('recall compilation requires string field: task_id');

        (new EventHistoryWriter())->append($this->root, [$this->selection('recall-selection.2026-06-18.001', 'compilation.a', 'g-1')], []);
    }

    public function testAppendRejectsAnIdAlreadyInTheHistory(): void
    {
        $this->writeSelections([$this->selection('recall-selection.2026-06-18.001', 'compilation.a', 'g-1')]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('duplicate selection event id: recall-selection.2026-06-18.001');

        (new EventHistoryWriter())->append($this->root, [$this->selection('recall-selection.2026-06-18.001', 'compilation.b', 'g-1')], []);
    }

    public function testAppendRejectsACompilationSubjectWrittenWithEscapedSlashes(): void
    {
        // Another writer may have escaped the slashes; the line must still be found.
        $line = json_encode($this->selection('recall-selection.2026-06-18.001', 'compilation.feature/x', 'g-1')->toArray(), JSON_THROW_ON_ERROR);
        self::assertStringContainsString('feature\/x', $line);
        file_put_contents($this->selectionPath(), $line . "\n");

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('duplicate selection event for compilation compilation.feature/x and subject g-1');

        (new EventHistoryWriter())->append($this->root, [$this->selection('recall-selection.2026-06-18.002', 'compilation.feature/x', 'g-1')], []);
    }

    public function testAppendIgnoresUnrelatedMalformedLinesButNotRelatedOnes(): void
    {
        file_put_contents($this->selectionPath(), "{not json from another compilation\n");

        (new EventHistoryWriter())->append($this->root, [$this->selection('recall-selection.2026-06-18.001', 'compilation.a', 'g-1')], []);
        self::assertCount(2, file($this->selectionPath(), FILE_IGNORE_NEW_LINES) ?: []);

        file_put_contents($this->selectionPath(), "{broken compilation.b\n", FILE_APPEND);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('malformed JSONL in ' . $this->selectionPath() . ':3');

        (new EventHistoryWriter())->append($this->root, [$this->selection('recall-selection.2026-06-18.002', 'compilation.b', 'g-1')], []);
    }

    public function testAppendRejectsADuplicateWithANumericCompilationId(): void
    {
        $this->writeSelections([$this->selection('recall-selection.2026-06-18.001', '42', 'g-1')]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('duplicate selection event for compilation 42 and subject g-1');

        (new EventHistoryWriter())->append($this->root, [$this->selection('recall-selection.2026-06-18.002', '42', 'g-1')], []);
    }

    public function testAppendFindsADuplicateBeyondOnePatternsWorthOfNeedles(): void
    {
        // Thousands of needles do not fit one regular expression; the scan must still see the conflict.
        $this->writeSelections([$this->selection('recall-selection.2026-06-17.001', 'compilation.c2999', 'g-1')]);
        $batch = [];
        for ($i = 0; $i < 3000; ++$i) {
            $batch[] = $this->selection(sprintf('recall-selection.2026-06-18.%04d', $i), 'compilation.c' . $i, 'g-1');
        }

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('duplicate selection event for compilation compilation.c2999 and subject g-1');

        (new EventHistoryWriter())->append($this->root, $batch, []);
    }

    public function testAppendStartsANewLineAfterAMalformedTailWithoutNewline(): void
    {
        file_put_contents($this->selectionPath(), '{not json from another compilation');

        (new EventHistoryWriter())->append($this->root, [$this->selection('recall-selection.2026-06-18.001', 'compilation.a', 'g-1')], []);
        (new EventHistoryWriter())->append($this->root, [$this->selection('recall-selection.2026-06-18.002', 'compilation.a', 'g-2')], []);

        $lines = file($this->selectionPath(), FILE_IGNORE_NEW_LINES) ?: [];
        self::assertCount(3, $lines);
        self::assertSame('{not json from another compilation', $lines[0]);
        self::assertSame(['recall-selection.2026-06-18.001'], array_column($this->eventsOn($lines[1]), 'id'));
        self::assertSame(['recall-selection.2026-06-18.002'], array_column($this->eventsOn($lines[2]), 'id'));
    }

    public function testFailedAppendAfterAMalformedTailRemovesTheAddedNewline(): void
    {
        file_put_contents($this->selectionPath(), '{not json from another compilation');

        $this->appendWithUnwritableOutcomes();

        self::assertSame('{not json from another compilation', file_get_contents($this->selectionPath()));
    }

    public function testFailedAppendCutsAnExistingFileBackToItsPreviousBytes(): void
    {
        $this->writeSelections([$this->selection('recall-selection.2026-06-18.001', 'compilation.a', 'g-1')]);
        $before = file_get_contents($this->selectionPath());

        $this->appendWithUnwritableOutcomes();

        self::assertSame($before, file_get_contents($this->selectionPath()));
    }

    public function testFailedAppendRemovesASelectionFileItCreated(): void
    {
        $this->appendWithUnwritableOutcomes();

        self::assertFileDoesNotExist($this->selectionPath());
    }

    private function appendWithUnwritableOutcomes(): void
    {
        // A directory where the outcome file belongs makes the second append fail after the first succeeded.
        mkdir($this->root . '/history/outcomes.jsonl');
        set_error_handler(static fn (): bool => true);
        try {
            (new EventHistoryWriter())->append(
                $this->root,
                [$this->selection('recall-selection.2026-06-18.002', 'compilation.b', 'g-1')],
                [new GuidanceOutcomeEvent('guidance-outcome.2026-06-18.001', 'compilation.b', 'TASK-1', 'g-1', OutcomeValue::cases()[0], true, null, 'abc123', 'tester', '2026-06-18T10:00:00+00:00')],
            );
            self::fail('the append must fail');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('failed to append event history', $exception->getMessage());
        } finally {
            restore_error_handler();
        }
    }

    /** @param list<RecallSelectionEvent> $events */
    private function writeSelections(array $events): void
    {
        $lines = array_map(
            static fn (RecallSelectionEvent $event): string => json_encode($event->toArray(), JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            $events,
        );
        file_put_contents($this->selectionPath(), implode("\n", $lines) . "\n");
    }

    private function selection(string $id, string $compilationId, string $guidanceId): RecallSelectionEvent
    {
        return new RecallSelectionEvent(
            $id,
            $compilationId,
            'TASK-1',
            $guidanceId,
            GuidanceType::MEMORY,
            false,
            false,
            null,
            ExclusionReason::NO_SCOPE_OVERLAP,
            ['src/A.php'],
            '2026-06-18T10:00:00+00:00',
        );
    }

    /** @return list<array<string, mixed>> */
    private function eventsOn(string $line): array
    {
        $record = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($record);
        self::assertTrue(RecallCompilationRecord::isCompilation($record));

        /** @var array<string, mixed> $record */
        return RecallCompilationRecord::expand($record, $this->selectionPath(), null);
    }

    private function selectionPath(): string
    {
        return $this->root . '/history/recall-selections.jsonl';
    }
}
