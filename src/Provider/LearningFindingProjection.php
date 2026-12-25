<?php

declare(strict_types=1);

namespace voku\AgentRecallCompiler\Provider;

use InvalidArgumentException;

/**
 * One validated Finding as the Learning owner reports it. Its conclusion was confirmed at $confirmedAt;
 * nothing has checked it against the current source since.
 */
final readonly class LearningFindingProjection
{
    /** @param list<string> $scope empty when the Finding names no path */
    public function __construct(
        public string $id,
        public string $taskId,
        public string $confirmedAt,
        public string $conclusion,
        public string $observation,
        public string $confidence,
        public array $scope,
    ) {
        foreach (['id' => $id, 'task id' => $taskId, 'conclusion' => $conclusion, 'observation' => $observation, 'confidence' => $confidence] as $name => $value) {
            if (trim($value) === '') {
                throw new InvalidArgumentException('Learning projection of Finding "' . $id . '" requires a non-empty ' . $name . '.');
            }
        }
        if (preg_match('/^\d{4}-\d{1,2}-\d{1,2}(?:[T ]|$)/D', $confirmedAt) !== 1) {
            throw new InvalidArgumentException('Learning projection of Finding "' . $id . '" requires a confirmation time that starts with a date (YYYY-MM-DD).');
        }
        foreach ($scope as $entry) {
            if (trim($entry) === '') {
                throw new InvalidArgumentException('Learning projection of Finding "' . $id . '" requires non-empty scope entries.');
            }
        }
    }
}
