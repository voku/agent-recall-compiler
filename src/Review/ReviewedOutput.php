<?php

declare(strict_types=1);

namespace voku\AgentRecallCompiler\Review;

use RuntimeException;
use voku\AgentRecallCompiler\Output\CompiledRecallOutputReader;

/**
 * Keeps a review from describing one task with the compiled output of another.
 *
 * Output that is missing, unreadable or does not name its task is not refused: the audit reports what is missing.
 *
 * @internal
 */
final class ReviewedOutput
{
    public static function assertNotOfAnotherTask(string $directory, string $taskId): void
    {
        $described = self::describedTaskId($directory);
        if ($described !== null && $described !== $taskId) {
            throw new RuntimeException(sprintf(
                'The compiled output in %s is for task %s, not for %s. Run compile for %3$s, or name the directory of its output with --output-dir.',
                rtrim($directory, '/\\'),
                $described,
                $taskId,
            ));
        }
    }

    /** Whether a directory has compiled output that a review of the task may read. */
    public static function existsFor(string $directory, string $taskId): bool
    {
        return is_file($directory . '/meta.json') && in_array(self::describedTaskId($directory), [null, $taskId], true);
    }

    private static function describedTaskId(string $directory): ?string
    {
        try {
            return (new CompiledRecallOutputReader())->read($directory)?->describedTaskId();
        } catch (RuntimeException) {
            return null;
        }
    }
}
