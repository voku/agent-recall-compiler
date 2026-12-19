<?php

declare(strict_types=1);

namespace voku\AgentRecallCompiler;

final readonly class RecallRetirement
{
    /**
     * @param list<string> $scope
     * @param list<string> $tags
     * @param ?string      $supersededBy id of the proposal this one was retired in favour of, if any
     * @param ?string      $targetType   the retired proposal's recorded target_type, if any
     * @param ?string      $patternKey   the retired proposal's recorded pattern identity, if any
     */
    public function __construct(
        public string $id,
        public string $reason,
        public array $scope,
        public string $action,
        public ?string $target,
        public array $tags = [],
        public ?string $supersededBy = null,
        public ?string $targetType = null,
        public ?string $patternKey = null,
    ) {
    }
}
