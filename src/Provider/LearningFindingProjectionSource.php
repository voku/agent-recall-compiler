<?php

declare(strict_types=1);

namespace voku\AgentRecallCompiler\Provider;

interface LearningFindingProjectionSource
{
    public function isAvailable(): bool;

    /** @return list<LearningFindingProjection> the validated Findings that the Learning owner calls open */
    public function openFindings(string $learningRoot): array;
}
