<?php

declare(strict_types=1);

namespace voku\AgentRecallCompiler\Rendering;

/**
 * The code fence that text embedded in a prompt cannot close.
 *
 * Markdown closes a fenced block at the first line with at least as many backticks as the
 * opening line, so the fence has to be longer than the longest run of backticks in the text.
 *
 * @internal
 */
final readonly class CodeFence
{
    /** @param int<3, max> $minimum length of the fence for text without a run of that many backticks */
    public static function forContent(string $content, int $minimum = 3): string
    {
        preg_match_all('/`{3,}/', $content, $matches);
        $length = $minimum;
        foreach ($matches[0] as $run) {
            $length = max($length, strlen($run) + 1);
        }

        return str_repeat('`', $length);
    }
}
