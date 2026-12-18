<?php

declare(strict_types=1);

namespace voku\AgentRecallCompiler;

use DateTimeImmutable;
use DateTimeInterface;
use JsonException;
use RuntimeException;

final class EventHistoryWriter
{
    public function __construct(
        private readonly RedactionGuard $redactionGuard = new RedactionGuard(),
    ) {
    }

    /**
     * @param list<RecallSelectionEvent> $selectionEvents
     * @param list<GuidanceOutcomeEvent> $outcomeEvents
     * @param list<OperatingPromptOutcomeEvent> $operatingPromptOutcomeEvents
     */
    public function append(string $root, array $selectionEvents, array $outcomeEvents, array $operatingPromptOutcomeEvents = []): void
    {
        $historyDir = $root . '/history';
        if (!is_dir($historyDir) && !mkdir($historyDir, 0777, true) && !is_dir($historyDir)) {
            throw new RuntimeException('cannot create history directory: ' . $historyDir);
        }

        $selectionPath = $historyDir . '/recall-selections.jsonl';
        $outcomePath = $historyDir . '/outcomes.jsonl';
        $operatingPromptOutcomePath = $historyDir . '/operating-prompt-outcomes.jsonl';
        $lockPath = $historyDir . '/.event-history.lock';

        $lock = fopen($lockPath, 'c');
        if ($lock === false) {
            throw new RuntimeException('cannot open event history lock: ' . $lockPath);
        }

        try {
            if (!flock($lock, LOCK_EX)) {
                throw new RuntimeException('cannot lock event history: ' . $lockPath);
            }

            $this->assertAppendIsUnique($selectionPath, $selectionEvents, 'selection');
            $this->assertAppendIsUnique($outcomePath, $outcomeEvents, 'outcome');
            $this->assertAppendIsUnique($operatingPromptOutcomePath, $operatingPromptOutcomeEvents, 'operating prompt outcome');
            $this->appendRollbackSafe(
                $selectionPath,
                $this->encodeLines($selectionEvents, $selectionPath),
                $outcomePath,
                $this->encodeLines($outcomeEvents, $outcomePath),
                $operatingPromptOutcomePath,
                $this->encodeLines($operatingPromptOutcomeEvents, $operatingPromptOutcomePath),
            );
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function nextEventId(string $root, string $fileName, string $prefix): string
    {
        $path = $root . '/history/' . $fileName;
        $datePrefix = $prefix . '.' . (new DateTimeImmutable('now'))->format('Y-m-d') . '.';
        $max = 0;
        foreach ($this->records($path, [$datePrefix]) as $record) {
            $id = $record['id'] ?? null;
            if (!is_string($id) || !str_starts_with($id, $datePrefix)) {
                continue;
            }
            $suffix = substr($id, strlen($datePrefix));
            if (preg_match('/^\d+$/', $suffix) === 1) {
                $max = max($max, (int) $suffix);
            }
        }

        return $datePrefix . sprintf('%03d', $max + 1);
    }

    /**
     * @param list<RecallSelectionEvent>|list<GuidanceOutcomeEvent>|list<OperatingPromptOutcomeEvent> $events
     */
    private function assertAppendIsUnique(string $path, array $events, string $type): void
    {
        if ($events === []) {
            return;
        }

        // Only a line that names one of the batch's ids or compilations can conflict with it.
        $needles = [];
        foreach ($events as $event) {
            $needles[$event->id] = true;
            $needles[$event->compilationId] = true;
        }

        $existingIds = [];
        $existingCompilationSubjects = [];
        foreach ($this->records($path, array_keys($needles)) as $record) {
            $id = $record['id'] ?? null;
            if (is_string($id) && $id !== '') {
                $existingIds[$id] = true;
            }
            $compilationId = $record['compilation_id'] ?? null;
            $subjectId = $record['guidance_id'] ?? $record['prompt_id'] ?? null;
            if (is_string($compilationId) && is_string($subjectId)) {
                $existingCompilationSubjects[$compilationId . "\0" . $subjectId] = true;
            }
        }

        $batchIds = [];
        $batchCompilationSubjects = [];
        foreach ($events as $event) {
            $id = $event->id;
            $subjectId = $event instanceof OperatingPromptOutcomeEvent ? $event->promptId : $event->guidanceId;
            $key = $event->compilationId . "\0" . $subjectId;
            if (isset($existingIds[$id]) || isset($batchIds[$id])) {
                throw new RuntimeException(sprintf('duplicate %s event id: %s', $type, $id));
            }
            if (isset($existingCompilationSubjects[$key]) || isset($batchCompilationSubjects[$key])) {
                throw new RuntimeException(sprintf(
                    'duplicate %s event for compilation %s and subject %s',
                    $type,
                    $event->compilationId,
                    $subjectId,
                ));
            }
            $batchIds[$id] = true;
            $batchCompilationSubjects[$key] = true;
        }
    }

    /**
     * @param list<RecallSelectionEvent>|list<GuidanceOutcomeEvent>|list<OperatingPromptOutcomeEvent> $events
     * @return list<string>
     */
    private function encodeLines(array $events, string $path): array
    {
        $lines = [];
        foreach ($events as $event) {
            $data = $event->toArray();
            $this->redactionGuard->assertSafe($data, $path, null, $event->id);
            $lines[] = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        }

        return $lines;
    }

    /**
     * @param list<string> $selectionLines
     * @param list<string> $outcomeLines
     * @param list<string> $operatingPromptOutcomeLines
     */
    private function appendRollbackSafe(
        string $selectionPath,
        array $selectionLines,
        string $outcomePath,
        array $outcomeLines,
        string $operatingPromptOutcomePath,
        array $operatingPromptOutcomeLines,
    ): void {
        // Remember each file's length, not its content: a failed append is undone by cutting the file back.
        $originalSizes = [
            $selectionPath => $this->sizeBeforeAppend($selectionPath),
            $outcomePath => $this->sizeBeforeAppend($outcomePath),
            $operatingPromptOutcomePath => $this->sizeBeforeAppend($operatingPromptOutcomePath),
        ];

        try {
            if ($selectionLines !== []) {
                $this->appendLines($selectionPath, $selectionLines);
            }
            if ($outcomeLines !== []) {
                $this->appendLines($outcomePath, $outcomeLines);
            }
            if ($operatingPromptOutcomeLines !== []) {
                $this->appendLines($operatingPromptOutcomePath, $operatingPromptOutcomeLines);
            }
        } catch (\Throwable $throwable) {
            foreach ($originalSizes as $path => $size) {
                $this->restoreSize($path, $size);
            }
            throw $throwable;
        }
    }

    /** @return int<0, max>|null the file's size, or null when it does not exist yet */
    private function sizeBeforeAppend(string $path): ?int
    {
        clearstatcache(true, $path);
        if (!is_file($path)) {
            return null;
        }
        $size = filesize($path);
        if ($size === false) {
            throw new RuntimeException('cannot read existing event history before append: ' . $path);
        }

        return $size;
    }

    /** @param int<0, max>|null $size */
    private function restoreSize(string $path, ?int $size): void
    {
        clearstatcache(true, $path);
        if (!is_file($path)) {
            return;
        }
        if ($size === null) {
            @unlink($path);

            return;
        }
        $handle = @fopen($path, 'r+');
        if ($handle !== false) {
            ftruncate($handle, $size);
            fclose($handle);
        }
    }

    /** @param list<string> $lines */
    private function appendLines(string $path, array $lines): void
    {
        $payload = implode("\n", $lines) . "\n";
        if (file_put_contents($path, $payload, FILE_APPEND) === false) {
            throw new RuntimeException('failed to append event history: ' . $path);
        }
    }

    /**
     * Decode the records on the lines that contain one of the needles.
     *
     * The file is streamed and only candidate lines are decoded, so the cost of an
     * append does not grow with the decoding of the whole history. A needle is
     * matched both as written by this class and with JSON's escaped slashes.
     *
     * @param list<string> $needles
     * @return \Generator<int, array<string, mixed>>
     */
    private function records(string $path, array $needles): \Generator
    {
        if ($needles === [] || !is_file($path)) {
            return;
        }
        $alternatives = [];
        foreach ($needles as $needle) {
            $alternatives[preg_quote($needle, '/')] = true;
            $alternatives[preg_quote(str_replace('/', '\\/', $needle), '/')] = true;
        }
        $candidate = '/' . implode('|', array_keys($alternatives)) . '/';
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException('cannot read event history: ' . $path);
        }

        try {
            $index = 0;
            while (($line = fgets($handle)) !== false) {
                ++$index;
                if (preg_match($candidate, $line) !== 1 || trim($line) === '') {
                    continue;
                }
                try {
                    $record = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
                } catch (JsonException $exception) {
                    throw new RuntimeException(sprintf('malformed JSONL in %s:%d: %s', $path, $index, $exception->getMessage()));
                }
                if (!is_array($record)) {
                    throw new RuntimeException(sprintf('JSONL record must be an object in %s:%d', $path, $index));
                }
                if (($record['schema_version'] ?? '1.0') !== '1.0') {
                    throw new RuntimeException(sprintf('unsupported event schema version in %s:%d', $path, $index));
                }
                $recordedAt = $record['recorded_at'] ?? $record['created_at'] ?? null;
                if (is_string($recordedAt) && DateTimeImmutable::createFromFormat(DateTimeInterface::ATOM, $recordedAt) === false) {
                    throw new RuntimeException(sprintf('malformed event timestamp in %s:%d', $path, $index));
                }
                /** @var array<string, mixed> $record */
                yield $record;
            }
        } finally {
            fclose($handle);
        }
    }
}
