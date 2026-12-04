<?php

declare(strict_types=1);

namespace voku\AgentRecallCompiler;

enum OutcomeValue: string
{
    case HELPFUL = 'helpful';
    case IRRELEVANT = 'irrelevant';
    case HARMFUL = 'harmful';
    case NOT_USED = 'not_used';
    case UNKNOWN = 'unknown';

    /**
     * A guidance outcome row with this value is rejected without a non-empty
     * comment. The compiled outcome draft lists these rules from here too.
     */
    public function requiresGuidanceComment(): bool
    {
        return $this !== self::NOT_USED;
    }

    /** A guidance outcome row with this value is rejected when applied=false. */
    public function requiresApplied(): bool
    {
        return $this === self::HELPFUL || $this === self::HARMFUL;
    }

    /** A guidance outcome row with this value is rejected without attribution. */
    public function requiresAttribution(): bool
    {
        return $this === self::HELPFUL;
    }
}
