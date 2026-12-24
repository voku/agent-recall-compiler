<?php

declare(strict_types=1);

namespace voku\AgentRecallCompiler;

/** What one call of `log-outcome` appended to the Learning history. */
final readonly class LoggedOutcome
{
    public function __construct(
        public string $id,
        public int $evaluatedGuidance,
        public int $guidanceOutcomes,
        public int $operatingPromptOutcomes,
    ) {
    }

    public function isEmpty(): bool
    {
        return $this->evaluatedGuidance + $this->guidanceOutcomes + $this->operatingPromptOutcomes === 0;
    }
}
