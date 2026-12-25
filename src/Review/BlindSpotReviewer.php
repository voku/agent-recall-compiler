<?php

declare(strict_types=1);

namespace voku\AgentRecallCompiler\Review;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;

final class BlindSpotReviewer
{
    /** @var list<string> */
    private const array VALIDATION_MARKERS = ['PHPStan', 'phpstan', 'PHPUnit', 'phpunit', 'composer ci', 'composer test', 'tests passed'];
    /** @var list<string> */
    private const array OUTCOME_MARKERS = ['log-outcome', 'recall-log.draft.json', 'outcome=', '"outcome"'];
    /** @var list<string> */
    private const array REVIEW_MARKERS = ['review blindspots', 'review-blindspots', 'L2 blind-spot'];
    /** @var list<string> */
    private const array TOKEN_NOISE_MARKERS = ['docker compose logs', 'grep -R', 'composer install', 'npm install'];
    private const int MAX_SESSION_FILE_BYTES = 2097152;

    /** @var list<string> */
    private const array SECURITY_MARKERS = ['auth', 'login', 'password', 'csrf', 'xss', 'sql', 'permission', 'role'];

    public function __construct(private readonly string $workspacePath) {}

    public static function isValidTaskId(string $taskId): bool
    {
        return $taskId !== ''
            && preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]*\z/', $taskId) === 1
            && !str_contains($taskId, '..');
    }

    /**
     * @param ReviewCheckpoint|null $reviewCheckpoint a host-recorded independent review; when given, it replaces
     *                                                the session-marker search and the report names its source
     */
    public function review(string $taskId, string $outputDir, ?ReviewCheckpoint $reviewCheckpoint = null): ReviewReport
    {
        if (!self::isValidTaskId($taskId)) {
            throw new RuntimeException('Invalid task id.');
        }

        ReviewedOutput::assertNotOfAnotherTask($this->path($this->relative($outputDir)), $taskId);

        $findings = [];
        $meta = $this->relative($outputDir) . '/meta.json';
        if (!is_file($this->path($meta))) {
            $findings[] = new BlindSpotFinding('missing_recall_meta', ReviewSeverity::FAIL, 'Recall compiler metadata is missing for this task.', ['Expected file: ' . $meta]);
        }

        $validation = $this->relative($outputDir) . '/validation-plan.md';
        if (!is_file($this->path($validation))) {
            $findings[] = new BlindSpotFinding('missing_validation_plan', ReviewSeverity::FAIL, 'The compiled validation plan is missing.', ['Expected file: ' . $validation]);
        }

        $text = $this->collectReviewText($taskId, $outputDir);
        $declaredCommands = $this->declaredValidationCommands($outputDir);
        if ($this->matchedMarkers($text, self::VALIDATION_MARKERS) === [] && $this->matchedCommands($text, $declaredCommands) === []) {
            $findings[] = new BlindSpotFinding('missing_validation_evidence', ReviewSeverity::WARN, 'No validation evidence marker was found near recall artifacts.', ['Searched markers: ' . implode(', ', [...self::VALIDATION_MARKERS, ...$declaredCommands])]);
        }
        if ($this->matchedMarkers($text, self::OUTCOME_MARKERS) === []) {
            $findings[] = new BlindSpotFinding('missing_outcome_closeout', ReviewSeverity::WARN, 'No evidence shows recall outcome close-out was prepared or logged.', ['Searched markers: ' . implode(', ', self::OUTCOME_MARKERS)]);
        }
        if ($reviewCheckpoint !== null) {
            $findings[] = new BlindSpotFinding('review_checkpoint_supplied', ReviewSeverity::INFO, 'The host recorded an independent review checkpoint for this task.', ['Source: ' . $reviewCheckpoint->source]);
        } elseif ($this->matchedMarkers($text, self::REVIEW_MARKERS) === []) {
            $findings[] = new BlindSpotFinding('missing_review_checkpoint', ReviewSeverity::WARN, 'No blind-spot review checkpoint marker was found.', ['Searched markers: ' . implode(', ', self::REVIEW_MARKERS)]);
        }
        $noise = $this->matchedMarkers($text, self::TOKEN_NOISE_MARKERS);
        if ($noise !== []) {
            $findings[] = new BlindSpotFinding('token_noise_risk', ReviewSeverity::INFO, 'Recall artifacts mention commands that can create token noise.', ['Matched markers: ' . implode(', ', $noise)]);
        }

        // The security signal looks at what the task touches (its files and targets), not at the Recall
        // artifacts: system.md embeds the selected guidance prose, which names words such as role, sql and
        // permission by construction, so scanning it made the warning fire for 220 of 223 real reports.
        $touched = $this->taskTouchedPaths($outputDir);
        $security = $this->matchedSecurityMarkers(implode("\n", $touched));
        if ($security !== []) {
            $matchedPaths = array_values(array_filter($touched, fn (string $path): bool => $this->matchedSecurityMarkers($path) !== []));
            $findings[] = new BlindSpotFinding(
                'security_sensitive_context',
                ReviewSeverity::WARN,
                'Task files or targets mention security-sensitive terms.',
                ['Matched markers: ' . implode(', ', $security), 'In: ' . implode(', ', array_slice($matchedPaths, 0, 5))],
            );
        }

        return new ReviewReport($taskId, $findings);
    }

    /**
     * Paths the task declares it touches, read from the compiled meta.json.
     *
     * @return list<string>
     */
    private function taskTouchedPaths(string $outputDir): array
    {
        $path = $this->path($this->relative($outputDir) . '/meta.json');
        $content = is_file($path) && is_readable($path) ? file_get_contents($path) : false;
        $meta = $content === false ? null : json_decode($content, true);
        if (!is_array($meta)) {
            return [];
        }

        $paths = [];
        foreach (['task_files', 'task_targets'] as $key) {
            foreach (is_array($meta[$key] ?? null) ? $meta[$key] : [] as $entry) {
                if (is_string($entry) && $entry !== '') {
                    $paths[] = $entry;
                }
            }
        }

        return array_values(array_unique($paths));
    }

    /**
     * Validation commands the task itself declares, read from the compiled recall.bundle.json `task.validation`.
     *
     * They are extra markers for the missing_validation_evidence check, so a task that validates with e.g.
     * `npm run verify` is judged like a PHP task that names `composer ci`. This is marker parity only, not
     * execution evidence: validation-plan.md lists every declared command and is part of the review text, so
     * a declared command is always found there, exactly as a plan naming `composer ci` satisfies the PHP
     * markers whether or not it ran. A missing, unreadable or malformed bundle yields [] and never throws.
     *
     * @return list<string> trimmed, non-blank, in declaration order, without repeats or PHP-marker duplicates
     */
    private function declaredValidationCommands(string $outputDir): array
    {
        $path = $this->path($this->relative($outputDir) . '/recall.bundle.json');
        $content = is_file($path) && is_readable($path) ? file_get_contents($path) : false;
        $bundle = $content === false ? null : json_decode($content, true);
        // `??` yields null without a notice when the bundle or its task is not an array.
        $validation = $bundle['task']['validation'] ?? null;
        if (!is_array($validation)) {
            return [];
        }

        $known = array_map(strtolower(...), self::VALIDATION_MARKERS);
        $commands = [];
        foreach ($validation as $entry) {
            if (!is_string($entry)) {
                continue;
            }
            $command = trim($entry);
            if ($command === '' || in_array(strtolower($command), $known, true)) {
                continue;
            }
            $known[] = strtolower($command);
            $commands[] = $command;
        }

        return $commands;
    }

    /**
     * Declared commands that occur in the text as a whole command, so `make` does not match inside "makes".
     *
     * @param list<string> $commands
     *
     * @return list<string>
     */
    private function matchedCommands(string $text, array $commands): array
    {
        $matches = [];
        foreach ($commands as $command) {
            if (preg_match('/(?<![A-Za-z0-9])' . preg_quote($command, '/') . '(?![A-Za-z0-9])/i', $text) === 1) {
                $matches[] = $command;
            }
        }

        return $matches;
    }

    private function collectReviewText(string $taskId, string $outputDir): string
    {
        $chunks = [];
        foreach (['system.md', 'validation-plan.md', 'meta.json', 'recall-log.draft.json', 'feedback-assessment.draft.json'] as $name) {
            $path = $this->path($this->relative($outputDir) . '/' . $name);
            if (is_file($path) && is_readable($path)) {
                $content = file_get_contents($path);
                if ($content !== false) {
                    $chunks[] = $content;
                }
            }
        }
        $sessionText = $this->collectRelatedSessionText($taskId);
        if ($sessionText !== '') {
            $chunks[] = $sessionText;
        }

        return implode("\n", $chunks);
    }

    private function collectRelatedSessionText(string $taskId): string
    {
        $root = $this->path('.agent-loop/sessions');
        if (!is_dir($root)) {
            return '';
        }

        $chunks = [];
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

            if ($this->containsTaskId($this->relativeToWorkspace($path), $taskId) || $this->containsTaskId($content, $taskId)) {
                $chunks[] = $this->stripTemplatePlaceholders($content);
            }
        }

        return implode("\n", $chunks);
    }

    private function containsTaskId(string $haystack, string $taskId): bool
    {
        return preg_match('/(?<![A-Za-z0-9._-])' . preg_quote($taskId, '/') . '(?![A-Za-z0-9._-])/i', $haystack) === 1;
    }

    private function stripTemplatePlaceholders(string $text): string
    {
        $kept = [];
        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            if (preg_match('/\A(?:[-*]\s*)?\*[^*]+\*\z/', trim($line)) === 1) {
                continue;
            }
            $kept[] = $line;
        }

        return implode("\n", $kept);
    }

    private function looksTextFile(SplFileInfo $file): bool
    {
        return in_array(strtolower($file->getExtension()), ['md', 'txt', 'json', 'log', ''], true);
    }

    private function relativeToWorkspace(string $path): string
    {
        $root = rtrim($this->workspacePath, '/') . '/';

        return str_starts_with($path, $root) ? substr($path, strlen($root)) : $path;
    }

    /** @return list<string> */
    private function matchedSecurityMarkers(string $text): array
    {
        $matches = [];
        foreach (self::SECURITY_MARKERS as $marker) {
            if (preg_match('/(?<![A-Za-z0-9])' . preg_quote($marker, '/') . '(?![A-Za-z0-9])/i', $text) === 1) {
                $matches[] = $marker;
            }
        }

        return $matches;
    }

    /**
     * @param list<string> $markers
     *
     * @return list<string>
     */
    private function matchedMarkers(string $text, array $markers): array
    {
        $matches = [];
        $haystack = strtolower($text);
        foreach ($markers as $marker) {
            if (str_contains($haystack, strtolower($marker))) {
                $matches[] = $marker;
            }
        }
        return $matches;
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

        return $this->safeRelative($path);
    }

    private function safeRelative(string $relative): string
    {
        $relative = trim($relative, '/');
        if ($relative === '') {
            return '.';
        }

        foreach (explode('/', $relative) as $segment) {
            if ($segment === '..') {
                throw new RuntimeException('Path traversal is not allowed.');
            }
        }

        return $relative;
    }

    private function path(string $relative): string
    {
        return rtrim($this->workspacePath, '/') . '/' . $this->safeRelative($relative);
    }
}
