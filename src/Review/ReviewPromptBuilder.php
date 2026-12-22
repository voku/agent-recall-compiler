<?php

declare(strict_types=1);

namespace voku\AgentRecallCompiler\Review;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

final class ReviewPromptBuilder
{
    private const int MAX_BYTES = 5000;
    private const int MAX_SESSION_FILE_BYTES = 2097152;
    private const string MIDDLE_TRUNCATION_MARKER = "\n[middle truncated]\n";
    private const int SESSION_HEAD_BYTES = 2490;
    private const int SESSION_TAIL_BYTES = 2490;

    public function __construct(private readonly string $workspacePath) {}

    /** @param list<ReviewCoverageClaim> $coverageClaims */
    public function buildBlindSpotPrompt(ReviewReport $report, string $outputDir, array $coverageClaims = []): string
    {
        $claimLines = ReviewCoverageClaimList::fromList($coverageClaims)->promptLines();
        $artifacts = $this->collectArtifacts($report->taskId, $outputDir);
        $lines = [
            '# L2 blind-spot analysis prompt for ' . $report->taskId,
            '',
            'You are reviewing recall-compiler workflow artifacts. Start from the artifacts below. When a probe needs more, read the repository without changing it. Evidence is an artifact below or a repository file you read; cite it by path.',
            'Expose missing validation, missing outcome logging, mismatched selected guidance, unsafe assumptions, and handoff gaps. Do not approve code or durable learning.',
            '',
            '## Deterministic preflight findings',
            '',
        ];
        foreach ($report->findings ?: [new BlindSpotFinding('no_findings', ReviewSeverity::INFO, 'No deterministic findings were produced.', [])] as $finding) {
            $lines[] = '- [' . $finding->severity->value . '] ' . $finding->id . ': ' . $finding->message;
            foreach ($finding->evidence as $evidence) {
                $lines[] = '  - ' . $evidence;
            }
        }
        $lines = array_merge($lines, [
            '',
            '## Output contract',
            '',
            'Return Markdown with headings: Summary, Critical blind spots, Evidence, Required next action, Close readiness.',
            'For each material claim, give its epistemic status and the concrete artifact/evidence that supports or contradicts it.',
            'Review findings are investigation candidates, not instructions to modify code.',
            'Close readiness must be BLOCKED, NEEDS HUMAN REVIEW, or READY FOR HUMAN CLOSE.',
            '',
        ], $claimLines, [
            '## Artifacts',
            '',
        ]);
        return $this->appendArtifacts($lines, $artifacts);
    }

    /** @param list<ReviewCoverageClaim> $coverageClaims */
    public function buildCodeReviewPrompt(string $taskId, string $outputDir, array $coverageClaims = []): string
    {
        if (!BlindSpotReviewer::isValidTaskId($taskId)) {
            throw new RuntimeException('Invalid task id.');
        }
        $claimLines = ReviewCoverageClaimList::fromList($coverageClaims)->promptLines();
        $artifacts = $this->collectArtifacts($taskId, $outputDir);
        foreach ($this->taskFilesFromMeta($outputDir) as $file) {
            $this->addArtifact($artifacts, $file);
        }
        ksort($artifacts);
        $lines = [
            '# L2 code review prompt for ' . $taskId,
            '',
            'Review the complete implementation against the task/brief, recall briefing, validation plan, and real source artifacts below.',
            'Use the guaranteed first-draft falsification review as the default correctness review; no optional engineering lens is required.',
            'An installed `code-review-*` lens may deepen at most one dominant concern through HANDOFF, with observed `path:line` evidence; do not run a default review swarm.',
            'An unavailable optional lens is not a blocker. Return `STATUS: blocked` only when required task or source evidence is unavailable, and name the exact gap.',
            'Preserve the terminal `STATUS: findings|clean|blocked` result. Do not treat it as workflow approval or claim commands were run.',
            '',
            ...$claimLines,
            '## Artifacts',
            '',
        ];
        return $this->appendArtifacts($lines, $artifacts);
    }

    /** @return array<string, string> */
    private function collectArtifacts(string $taskId, string $outputDir): array
    {
        $artifacts = [];
        // Both prompts ask for a review, so they embed the reviewer briefing. Outputs of older versions have only system.md.
        $this->addArtifact($artifacts, $this->relative($outputDir) . '/system.reviewer.md');
        $names = ['validation-plan.md', 'meta.json', 'recall-log.draft.json', 'feedback-assessment.draft.json'];
        foreach ($artifacts === [] ? ['system.md', ...$names] : $names as $name) {
            $this->addArtifact($artifacts, $this->relative($outputDir) . '/' . $name);
        }

        foreach ($this->taskIdSpecificArtifacts($taskId) as $relative) {
            $this->addArtifact($artifacts, $relative);
        }

        foreach ($this->relatedSessionFiles($taskId) as $relative) {
            $this->addArtifact($artifacts, $relative);
        }

        ksort($artifacts);
        return $artifacts;
    }

    /** @return list<string> */
    private function taskIdSpecificArtifacts(string $taskId): array
    {
        return [
            '.agent-loop/tasks/' . $taskId . '.md',
            '.agent-loop/todo/cards/' . $taskId . '.md',
            '.agent-loop/todo/jira/' . $taskId . '.md',
        ];
    }

    /** @return list<string> */
    private function relatedSessionFiles(string $taskId): array
    {
        $root = $this->path('.agent-loop/sessions');
        if (!is_dir($root)) {
            return [];
        }

        /** @var array<string, array{related: bool, files: list<string>}> $groups */
        $groups = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS));
        foreach ($iterator as $item) {
            if (!$item instanceof SplFileInfo || !$item->isFile() || !$item->isReadable() || $item->getSize() > self::MAX_SESSION_FILE_BYTES || !$this->looksTextFile($item)) {
                continue;
            }

            $path = $item->getPathname();
            $content = file_get_contents($path);
            if ($content === false) {
                continue;
            }

            $relative = $this->relativeToWorkspace($path);
            $groupKey = $this->sessionGroupKey($relative);
            $groups[$groupKey] ??= ['related' => false, 'files' => []];
            $groups[$groupKey]['files'][] = $relative;
            if ($this->containsTaskId($relative, $taskId) || $this->containsTaskId($content, $taskId)) {
                $groups[$groupKey]['related'] = true;
            }
        }

        $files = [];
        foreach ($groups as $group) {
            if ($group['related']) {
                array_push($files, ...$group['files']);
            }
        }
        sort($files);

        return $files;
    }

    private function containsTaskId(string $haystack, string $taskId): bool
    {
        return preg_match('/(?<![A-Za-z0-9._-])' . preg_quote($taskId, '/') . '(?![A-Za-z0-9._-])/i', $haystack) === 1;
    }

    private function looksTextFile(SplFileInfo $file): bool
    {
        return in_array(strtolower($file->getExtension()), ['md', 'txt', 'json', 'log', ''], true);
    }

    private function sessionGroupKey(string $relative): string
    {
        $prefix = '.agent-loop/sessions/';
        $withoutRoot = str_starts_with($relative, $prefix) ? substr($relative, strlen($prefix)) : $relative;
        $separator = strpos($withoutRoot, '/');

        return $separator === false ? $withoutRoot : substr($withoutRoot, 0, $separator);
    }

    private function relativeToWorkspace(string $path): string
    {
        $root = rtrim($this->workspacePath, '/') . '/';

        return str_starts_with($path, $root) ? substr($path, strlen($root)) : $path;
    }

    /** @return list<string> */
    private function taskFilesFromMeta(string $outputDir): array
    {
        $path = $this->path($this->relative($outputDir) . '/meta.json');
        if (!is_file($path) || !is_readable($path)) {
            return [];
        }
        $content = file_get_contents($path);
        if ($content === false) {
            return [];
        }
        $decoded = json_decode($content, true);
        if (!is_array($decoded) || !isset($decoded['task_files']) || !is_array($decoded['task_files'])) {
            return [];
        }
        $files = [];
        foreach ($decoded['task_files'] as $file) {
            if (is_string($file) && $this->isSafeRelative($file)) {
                $files[] = $file;
            }
        }
        sort($files);
        return $files;
    }

    /** @param array<string, string> $artifacts */
    private function addArtifact(array &$artifacts, string $relative): void
    {
        if (!$this->isSafeRelative($relative)) {
            return;
        }
        $path = $this->path($relative);
        if (is_link($path) || !is_file($path) || !is_readable($path)) {
            return;
        }
        $realWorkspace = realpath($this->workspacePath);
        $realPath = realpath($path);
        if (
            $realWorkspace === false
            || $realPath === false
            || !str_starts_with($realPath, rtrim($realWorkspace, '/\\') . DIRECTORY_SEPARATOR)
        ) {
            return;
        }

        $size = filesize($path);
        if (is_int($size) && $size > self::MAX_BYTES && $this->isAppendOrientedSessionArtifact($relative)) {
            $content = $this->headAndTail($path, $size);
            if ($content !== null) {
                $artifacts[$relative] = $content;

                return;
            }
        }

        $content = file_get_contents($path, false, null, 0, self::MAX_BYTES + 1);
        if ($content !== false) {
            $artifacts[$relative] = strlen($content) > self::MAX_BYTES ? rtrim(substr($content, 0, self::MAX_BYTES)) . "\n[truncated]" : rtrim($content);
        }
    }

    private function isAppendOrientedSessionArtifact(string $relative): bool
    {
        return preg_match('#\A\.agent-loop/sessions/[^/]+/(?:decisions|assumptions)\.md\z#', $relative) === 1;
    }

    private function headAndTail(string $path, int $size): ?string
    {
        $tailOffset = $size - self::SESSION_TAIL_BYTES;
        if ($tailOffset < 0) {
            return null;
        }

        $head = file_get_contents($path, false, null, 0, self::SESSION_HEAD_BYTES);
        $tail = file_get_contents($path, false, null, $tailOffset, self::SESSION_TAIL_BYTES);
        if (!is_string($head) || !is_string($tail)) {
            return null;
        }

        return rtrim($head) . self::MIDDLE_TRUNCATION_MARKER . ltrim($tail) . "\n[truncated]";
    }

    /**
     * @param list<string> $lines
     * @param array<string, string> $artifacts
     */
    private function appendArtifacts(array $lines, array $artifacts): string
    {
        if ($artifacts === []) {
            $lines[] = '_No artifacts found._';
        }
        foreach ($artifacts as $path => $content) {
            $fence = $this->fenceFor($content);
            array_push($lines, '### ' . $path, '', $fence . 'text', $content, $fence, '');
        }
        return rtrim(implode("\n", $lines)) . "\n";
    }

    private function fenceFor(string $content): string
    {
        preg_match_all('/`+/', $content, $matches);
        $max = 2;
        foreach ($matches[0] as $match) {
            $max = max($max, strlen($match));
        }

        return str_repeat('`', $max + 1);
    }

    private function isSafeRelative(string $relative): bool
    {
        if ($relative === '' || str_starts_with($relative, '/') || str_contains($relative, '\\')) {
            return false;
        }

        foreach (explode('/', trim($relative, '/')) as $segment) {
            if ($segment === '..') {
                return false;
            }
        }

        return true;
    }

    private function relative(string $path): string
    {
        $path = trim($path);
        if ($path === '') {
            return '.';
        }

        if (str_starts_with($path, '/')) {
            $root = rtrim($this->workspacePath, '/') . '/';
            if (!str_starts_with($path, $root)) {
                throw new RuntimeException('Path escapes workspace root.');
            }
            $path = rtrim(substr($path, strlen($root)), '/');
        }

        if (!$this->isSafeRelative($path)) {
            throw new RuntimeException('Path traversal is not allowed.');
        }

        return rtrim($path, '/');
    }

    private function path(string $relative): string
    {
        if (!$this->isSafeRelative($relative)) {
            throw new RuntimeException('Path traversal is not allowed.');
        }

        return rtrim($this->workspacePath, '/') . '/' . ltrim($relative, '/');
    }
}
