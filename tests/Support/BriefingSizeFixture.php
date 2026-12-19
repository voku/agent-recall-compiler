<?php

declare(strict_types=1);

namespace voku\AgentRecallCompiler\Tests\Support;

use voku\AgentRecallCompiler\ConstraintManifest;
use voku\AgentRecallCompiler\EvaluatedGuidance;
use voku\AgentRecallCompiler\ExclusionReason;
use voku\AgentRecallCompiler\GuidanceType;
use voku\AgentRecallCompiler\RecallGuidance;
use voku\AgentRecallCompiler\RecallRejection;
use voku\AgentRecallCompiler\RecallResult;
use voku\AgentRecallCompiler\SelectionReason;
use voku\AgentRecallCompiler\TaskBrief;

/**
 * Deterministic compile input for the builder/reviewer briefing regression (voku/agent-loop#1868).
 *
 * It holds one of every item the reviewer briefing must keep or shorten: selected guidance,
 * a hard constraint, a rejected proposal, an outcome warning, navigation availability,
 * navigation facts, repository edit context, a scoped ADR, a rendered and an omitted Learning precedent,
 * guidance excluded as stale, as conflicting, as irrelevant and as already loaded.
 */
final class BriefingSizeFixture
{
    public const string BUNDLE_DIGEST = 'sha256:1868fixture';

    public static function task(): TaskBrief
    {
        return new TaskBrief(
            id: 'GH-1868-FIXTURE',
            description: 'Change how the gateway retries a failed upstream request.',
            files: ['src/Gateway/Retry.php', 'docs'],
            acceptanceCriteria: ['A failed upstream request is retried at most three times.', 'The retry delay is logged.'],
            behaviorAnchors: ['tests/Gateway/RetryTest.php::testRetriesAtMostThreeTimes'],
            nonGoals: ['No change to the upstream timeout.'],
        );
    }

    public static function memory(): string
    {
        return "## Gateway\n- Retries never change the request body.";
    }

    public static function result(): RecallResult
    {
        $selected = new RecallGuidance(
            id: 'proposal.gateway.retry',
            action: 'ADD',
            targetType: 'memory',
            target: 'MEMORY.md',
            scope: ['src/Gateway'],
            old: null,
            new: 'Log every retry with its delay.',
            reason: 'Reviewed durable guidance.',
            boundary: 'Only for upstream calls.',
            validation: [],
            status: 'approved',
        );

        return new RecallResult(
            [$selected],
            [new RecallRejection('proposal.gateway.infinite', 'Unbounded retries hid outages.', ['src/Gateway'], 'ADD', 'MEMORY.md')],
            ['Guidance proposal.gateway.retry was ignored in 2 of 5 recent outcomes.'],
            [new ConstraintManifest(
                'constraint.gateway.retry-limit',
                'phpstan',
                'gateway.retryLimit',
                ['src/Gateway'],
                ['vendor/bin/phpstan analyse src/Gateway'],
                'proposal.gateway.retry-limit',
                'active',
            )],
            [],
            [
                new EvaluatedGuidance('proposal.gateway.retry', GuidanceType::MEMORY, true, true, SelectionReason::SCOPE_OVERLAP, null, ['src/Gateway/Retry.php'], 'proposal.gateway.retry'),
                new EvaluatedGuidance('proposal.gateway.stale', GuidanceType::MEMORY, true, false, null, ExclusionReason::STALE, ['src/Gateway/Retry.php'], 'proposal.gateway.stale'),
                new EvaluatedGuidance('proposal.gateway.conflict', GuidanceType::MEMORY, true, false, null, ExclusionReason::CONFLICTING, ['src/Gateway/Retry.php'], 'proposal.gateway.conflict'),
                new EvaluatedGuidance('proposal.billing.rounding', GuidanceType::MEMORY, true, false, null, ExclusionReason::NO_SCOPE_OVERLAP, [], 'proposal.billing.rounding'),
                new EvaluatedGuidance('proposal.gateway.loaded', GuidanceType::SKILL, true, false, null, ExclusionReason::CANONICAL_HOME_LOADED, ['src/Gateway/Retry.php'], 'proposal.gateway.loaded'),
            ],
        );
    }

    /** @return list<array<string, mixed>> */
    public static function facts(): array
    {
        return [
            [
                'id' => 'navigation-status.docs',
                'type' => 'navigation_status',
                'authority' => 'derived_navigation',
                'source_ref' => '/repo/.agent-loop/map/php-symbols.json',
                'payload' => ['path' => 'docs', 'status' => 'missing'],
            ],
            [
                'id' => 'navigation.retry',
                'type' => 'navigation',
                'source_ref' => '/repo/.agent-loop/map/php-symbols.json',
                'payload' => [
                    'path' => 'src/Gateway/Retry.php',
                    'symbols' => [[
                        'kind' => 'class',
                        'fqn' => 'Gateway\\Retry',
                        'line_start' => 10,
                        'line_end' => 80,
                        'methods' => [
                            ['name' => 'run', 'line_start' => 20, 'line_end' => 60],
                            ['name' => 'delay', 'line_start' => 62, 'line_end' => 78],
                        ],
                    ]],
                ],
            ],
            [
                'id' => 'edit-context.retry',
                'type' => 'edit_context',
                'source_ref' => '/repo/.agent-loop/map/php-symbols.json',
                'payload' => [
                    'target' => ['requested' => 'Gateway\\Retry::run', 'resolved' => 'Gateway\\Retry::run', 'file' => 'src/Gateway/Retry.php', 'line_start' => 20, 'line_end' => 60],
                    'slices' => [[
                        'path' => 'src/Gateway/Retry.php',
                        'line_start' => 20,
                        'line_end' => 24,
                        'roles' => ['primary'],
                        'reasons' => ['requested target'],
                        'content' => "public function run(): void\n{\n    // retry loop\n}",
                    ]],
                    'blind_spots' => [[
                        'kind' => 'dynamic_call',
                        'path' => 'src/Gateway/Retry.php',
                        'line' => 42,
                        'message' => 'Dynamic method call could not be resolved.',
                    ]],
                ],
            ],
            [
                'id' => 'adr.0007',
                'type' => 'adr',
                'authority' => 'project_adr',
                'source_ref' => 'docs/adr/0007-retries.md',
                'scope' => ['src/Gateway'],
                'payload' => ['document_id' => 'adr-0007', 'content' => 'Retries are bounded and logged.'],
            ],
            self::precedent('learning-note.gateway.backoff', render: true),
            self::precedent('learning-note.gateway.review', render: false, state: 'review_needed'),
        ];
    }

    /** @return array<string, mixed> */
    private static function precedent(string $noteId, bool $render, string $state = 'current'): array
    {
        return [
            'id' => 'learning-precedent.' . $noteId,
            'type' => 'learning_precedent',
            'authority' => 'learning_precedent',
            'source_ref' => 'agent-learning:' . $noteId,
            'scope' => ['src/Gateway'],
            'conflict_key' => null,
            'priority' => 0,
            'lifecycle' => $state === 'current' ? 'active' : 'historical',
            'payload' => [
                'note_id' => $noteId,
                'pattern_key' => 'gateway.' . $noteId,
                'title' => 'Bound retries with exponential backoff',
                'content' => $render ? [
                    'context' => 'A previous gateway retried forever during an outage.',
                    'guidance' => 'Cap retries and back off exponentially.',
                    'why_it_works' => 'A cap bounds the load on a failing upstream.',
                    'when_to_apply' => 'Any retry loop around an upstream call.',
                    'when_not_to_apply' => 'Idempotency-key replays.',
                    'verification' => 'Run the gateway retry tests.',
                    'failed_approaches' => ['Retrying without a cap.'],
                ] : [],
                'source_findings' => ['finding.gateway.001'],
                'source_proposals' => [],
                'note_digest' => str_repeat('b', 64),
                'evidence_state' => $state,
                'matching_task_files' => ['src/Gateway/Retry.php'],
                'matching_tags' => [],
                'match_reasons' => ['scope_match'],
                'scope_specificity' => 3,
                'render' => $render,
                'omission_reason' => null,
            ],
        ];
    }
}
