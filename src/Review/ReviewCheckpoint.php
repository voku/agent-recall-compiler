<?php

declare(strict_types=1);

namespace voku\AgentRecallCompiler\Review;

use InvalidArgumentException;

/**
 * An embedding host's statement that an independent review of this task was recorded, and where.
 *
 * A governed host such as `voku/agent-loop` records its independent review as workflow state, not as
 * session prose, so the session-marker check cannot see it (#353). The host passes this fact instead.
 * Recall does not verify the source; the audit report names it so the provenance stays visible.
 */
final readonly class ReviewCheckpoint
{
    public const int MAX_SOURCE_BYTES = 512;

    public function __construct(public string $source)
    {
        if (trim($source) === '' || $source !== trim($source)) {
            throw new InvalidArgumentException('Review checkpoint source must be non-empty without surrounding whitespace.');
        }
        if (strlen($source) > self::MAX_SOURCE_BYTES) {
            throw new InvalidArgumentException('Review checkpoint source must be at most ' . self::MAX_SOURCE_BYTES . ' bytes.');
        }
        if (preg_match('/[\x00-\x1F\x7F]/', $source) === 1 || preg_match('//u', $source) !== 1) {
            throw new InvalidArgumentException('Review checkpoint source must be single-line UTF-8 without control characters.');
        }
    }
}
