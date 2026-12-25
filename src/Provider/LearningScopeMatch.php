<?php

declare(strict_types=1);

namespace voku\AgentRecallCompiler\Provider;

/**
 * The one rule for whether a task path and the scope path of a LearningNote or Finding belong together, and how
 * closely. Guidance and constraints use the rule of RecallDecisionEngine, which also accepts patterns.
 *
 * @internal
 */
final readonly class LearningScopeMatch
{
    /**
     * Either side may name a directory: a task planned for "src/Workflow" also touches a record on
     * "src/Workflow/Gate.php".
     *
     * @return int|null the length of the path both sides share, so every record inside a named directory counts the
     *                  same, however long its own path is; only the same path gets the extra weight. Null when they
     *                  do not belong together.
     */
    public static function specificity(string $taskPath, string $scopePath): ?int
    {
        $taskPath = rtrim($taskPath, '/');
        $scopePath = rtrim($scopePath, '/');
        if (
            $taskPath === ''
            || $scopePath === ''
            || (!str_starts_with($taskPath . '/', $scopePath . '/') && !str_starts_with($scopePath . '/', $taskPath . '/'))
        ) {
            return null;
        }

        return min(strlen($taskPath), strlen($scopePath)) + ($taskPath === $scopePath ? 10000 : 0);
    }

    public static function normalizePath(string $path): string
    {
        $path = str_replace('\\', '/', trim($path));
        if ($path === '/' || $path === '*') {
            return $path;
        }

        $path = preg_replace('~/+~', '/', $path) ?? $path;
        // Drop "./" segments and the leading slash, never the dot of a dot-named path such as ".github".
        $path = preg_replace('~^(?:\./|/)+~', '', $path) ?? $path;

        return $path === '.' ? '' : $path;
    }
}
