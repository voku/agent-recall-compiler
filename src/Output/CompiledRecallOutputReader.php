<?php

declare(strict_types=1);

namespace voku\AgentRecallCompiler\Output;

use JsonException;
use RuntimeException;

/**
 * Reads compiled Recall output without creating or mutating it.
 *
 * Recall already owns writing these artifacts. Hosts should not have to know
 * artifact filenames or JSON key names to ask ordinary lifecycle questions.
 */
final readonly class CompiledRecallOutputReader
{
    /** Where the document identifying this output lives, whether or not it exists. */
    public function identityPath(string $outputDirectory): string
    {
        return (new CompiledRecallOutputPaths($outputDirectory))->identity();
    }

    /**
     * Resolve the canonical task output, falling back to Recall's legacy current
     * projection only when that projection explicitly identifies the same task.
     */
    public function readForTask(string $recallRoot, string $taskId): ?CompiledRecallOutput
    {
        $this->assertValidTaskId($taskId);

        $root = rtrim($recallRoot, '/\\');
        $canonical = $this->read($root . '/' . $taskId);
        if ($canonical !== null) {
            return $canonical;
        }

        $current = $this->read($root . '/current');
        if ($current !== null && $current->describesTask($taskId)) {
            return $current;
        }

        return null;
    }

    /**
     * Return the compiled developer briefing for one task without exposing its
     * owner-private filename to the host.
     *
     * Null when no output or no briefing exists, and when the last compilation was
     * blocked: a briefing file beside it belongs to an earlier compilation.
     */
    public function briefingForTask(string $recallRoot, string $taskId): ?CompiledRecallBriefing
    {
        $output = $this->readForTask($recallRoot, $taskId);
        if ($output === null || $output->isBlocked()) {
            return null;
        }

        $path = (new CompiledRecallOutputPaths(dirname($output->identityPath())))->briefing();
        if (!is_file($path)) {
            return null;
        }

        $content = file_get_contents($path);
        if (!is_string($content)) {
            throw new RuntimeException('Unable to read compiled Recall briefing: ' . $path);
        }

        return new CompiledRecallBriefing(
            $path,
            'sha256:' . hash('sha256', $content),
            $content,
        );
    }

    /**
     * Return the reviewer rendering of one task's compilation with its verified content.
     *
     * Null when no output exists or when the output does not advertise a reviewer briefing
     * (outputs written before it existed). An output that advertises one whose file is
     * missing or does not match its recorded hash is invalid and throws; it is never read
     * as an output without a reviewer briefing.
     */
    public function reviewerBriefingForTask(string $recallRoot, string $taskId): ?CompiledRecallBriefing
    {
        $output = $this->readForTask($recallRoot, $taskId);
        if ($output === null) {
            return null;
        }

        $paths = new CompiledRecallOutputPaths(dirname($output->identityPath()));
        $path = $paths->reviewerBriefing();
        $relativeFile = basename($path);
        $hashes = $this->decode($output->identityPath())['output_hashes'] ?? [];
        if (!is_array($hashes)) {
            throw new RuntimeException('Invalid compiled Recall output: integrity manifest is malformed: ' . $output->identityPath());
        }
        if (!array_key_exists($relativeFile, $hashes)) {
            return null;
        }

        $expectedHash = $hashes[$relativeFile];
        if (!is_string($expectedHash) || $expectedHash === '') {
            throw new RuntimeException('Invalid compiled Recall output: reviewer briefing has no recorded hash: ' . $path);
        }
        if (!is_file($path)) {
            throw new RuntimeException('Invalid compiled Recall output: advertised reviewer briefing is missing: ' . $path);
        }
        $content = file_get_contents($path);
        if (!is_string($content)) {
            throw new RuntimeException('Unable to read compiled Recall reviewer briefing: ' . $path);
        }
        $actualHash = hash('sha256', $content);
        if (!hash_equals($expectedHash, $actualHash)) {
            throw new RuntimeException('Invalid compiled Recall output: reviewer briefing does not match its recorded hash: ' . $path);
        }

        return new CompiledRecallBriefing($path, 'sha256:' . $actualHash, $content);
    }

    public function read(string $outputDirectory): ?CompiledRecallOutput
    {
        $paths = new CompiledRecallOutputPaths($outputDirectory);
        $directory = $paths->directory();
        $metaPath = $paths->identity();
        if (!is_file($metaPath)) {
            return null;
        }

        $meta = $this->decode($metaPath);
        $bundlePath = $paths->bundle();
        $bundlePresent = is_file($bundlePath);

        $boundTaskId = null;
        $boundRevision = null;
        $bundleReadable = true;
        if ($bundlePresent) {
            // A corrupt bundle is distinct from a missing or mismatched one, so
            // report it instead of throwing: the host can route to recompilation.
            try {
                $bundle = $this->decode($bundlePath);
                $task = $bundle['task'] ?? null;
                if (is_array($task)) {
                    $boundTaskId = is_string($task['id'] ?? null) ? $task['id'] : null;
                    $boundRevision = is_int($task['revision'] ?? null) ? $task['revision'] : null;
                }
            } catch (RuntimeException) {
                $bundleReadable = false;
            }
        }

        [$factsPresent, $factsReadable, $facts] = $this->facts($directory);

        return new CompiledRecallOutput(
            identityPath: $metaPath,
            describedTaskId: $this->stringOrNull($meta['task_id'] ?? null),
            compilationId: $this->stringOrNull($meta['compilation_id'] ?? null),
            bundleSha256: $this->stringOrNull($meta['bundle_sha256'] ?? null),
            snapshotSha256: $this->stringOrNull($meta['snapshot_sha256'] ?? null),
            blocked: ($meta['blocked'] ?? false) === true,
            blockReason: $this->stringOrNull($meta['block_reason'] ?? null),
            boundTaskId: $boundTaskId,
            boundContractRevision: $boundRevision,
            bundlePresent: $bundlePresent,
            bundleReadable: $bundleReadable,
            factsPresent: $factsPresent,
            factsReadable: $factsReadable,
            outcomeDraftPresent: is_file($paths->outcomeDraft()),
            taskFiles: $this->stringList($meta['task_files'] ?? null),
            selectedGuidance: $this->stringList($meta['selected_guidance'] ?? null),
            selectedConstraints: $this->constraintIds($meta['selected_constraints'] ?? null),
            facts: $facts,
            integrityFailures: $this->integrityFailures($directory, $meta),
            finalLearningPrecedentIds: $this->finalLearningPrecedentIds($directory, $this->stringOrNull($meta['bundle_sha256'] ?? null)),
        );
    }

    /**
     * Note ids the briefing rendered, as the compilation's selection report
     * recorded them. Null when the report is absent, unreadable or bound to a
     * different bundle, so callers fall back to the provider's render flag.
     *
     * @return list<string>|null
     */
    private function finalLearningPrecedentIds(string $directory, ?string $bundleSha256): ?array
    {
        $path = (new CompiledRecallOutputPaths($directory))->selectionReport();
        if ($bundleSha256 === null || !is_file($path)) {
            return null;
        }
        try {
            $report = $this->decode($path);
        } catch (RuntimeException) {
            return null;
        }
        $reportBundle = $report['bundle_sha256'] ?? null;
        $items = $report['context_explain'] ?? null;
        if (!is_string($reportBundle) || !hash_equals($bundleSha256, $reportBundle) || !is_array($items)) {
            return null;
        }

        $ids = [];
        foreach ($items as $item) {
            if (!is_array($item) || ($item['kind'] ?? null) !== 'learning_precedent' || ($item['selected'] ?? null) !== true) {
                continue;
            }
            $noteId = $item['subject_id'] ?? null;
            if (is_string($noteId) && $noteId !== '') {
                $ids[] = $noteId;
            }
        }

        return $ids;
    }

    /** @return array{bool, bool, list<RecallFact>} */
    private function facts(string $directory): array
    {
        $path = (new CompiledRecallOutputPaths($directory))->facts();
        if (!is_file($path)) {
            return [false, true, []];
        }

        try {
            $document = (new RecallFactsDocumentReader())->read($path);
        } catch (RuntimeException) {
            return [true, false, []];
        }
        if (!$document instanceof RecallFactsDocument) {
            return [false, true, []];
        }

        return [true, true, $document->facts];
    }

    /**
     * @param array<string, mixed> $meta
     * @return list<string>
     */
    private function integrityFailures(string $directory, array $meta): array
    {
        $hashes = $meta['output_hashes'] ?? [];
        if (!is_array($hashes)) {
            return ['compiled Recall output integrity manifest is malformed'];
        }

        $failures = [];
        foreach ($hashes as $relativeFile => $expectedHash) {
            if (!is_string($relativeFile) || !is_string($expectedHash)) {
                continue;
            }
            if (!$this->isSafeRelativePath($relativeFile)) {
                $failures[] = 'compiled Recall output records an unsafe relative path: ' . $relativeFile;
                continue;
            }

            $path = $directory . '/' . str_replace('\\', '/', $relativeFile);
            if (!is_file($path)) {
                $failures[] = 'compiled Recall output is missing recorded file: ' . $relativeFile;
                continue;
            }

            $actualHash = hash_file('sha256', $path);
            if (!is_string($actualHash)) {
                $failures[] = 'compiled Recall output cannot hash recorded file: ' . $relativeFile;
                continue;
            }
            if (!hash_equals($expectedHash, $actualHash)) {
                $failures[] = 'compiled Recall output file is stale: ' . $relativeFile;
            }
        }

        return $failures;
    }

    private function isSafeRelativePath(string $path): bool
    {
        if ($path === '' || str_starts_with($path, '/') || preg_match('/^[A-Za-z]:[\\\\\/]/', $path) === 1) {
            return false;
        }

        $segments = preg_split('~[\\\\/]+~', $path);
        if (!is_array($segments)) {
            return false;
        }

        return !in_array('..', $segments, true);
    }

    private function assertValidTaskId(string $taskId): void
    {
        if ($taskId === ''
            || preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]*\z/', $taskId) !== 1
            || str_contains($taskId, '..')
        ) {
            throw new RuntimeException('Invalid task id.');
        }
    }

    /** @return array<string, mixed> */
    private function decode(string $path): array
    {
        $contents = file_get_contents($path);
        if (!is_string($contents)) {
            throw new RuntimeException('Unable to read Recall output document: ' . $path);
        }

        try {
            $root = json_decode($contents, false, 512, JSON_THROW_ON_ERROR);
            $decoded = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('Invalid Recall output JSON ' . $path . ': ' . $exception->getMessage(), 0, $exception);
        }
        if (!is_object($root) || !is_array($decoded)) {
            throw new RuntimeException('Recall output JSON must decode to an object: ' . $path);
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    private function stringOrNull(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    /** @return list<string> */
    private function stringList(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $items = [];
        foreach ($value as $item) {
            if (is_string($item) && $item !== '') {
                $items[] = $item;
            }
        }

        return $items;
    }

    /** @return list<string> */
    private function constraintIds(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $ids = [];
        foreach ($value as $constraint) {
            if (is_string($constraint) && $constraint !== '') {
                // Keep backward compatibility with early/hand-written fixtures.
                $ids[] = $constraint;
                continue;
            }
            if (is_array($constraint) && is_string($constraint['id'] ?? null) && $constraint['id'] !== '') {
                $ids[] = $constraint['id'];
            }
        }

        return $ids;
    }
}
