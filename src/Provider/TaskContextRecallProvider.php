<?php

declare(strict_types=1);

namespace voku\AgentRecallCompiler\Provider;

use voku\AgentRecallCompiler\CanonicalJson;
use voku\AgentRecallCompiler\OperatingPromptRequest;
use voku\AgentRecallCompiler\RecallRootConfig;
use voku\AgentRecallCompiler\TaskBrief;

/** Converts the sealed task input into structured facts for every renderer. */
final class TaskContextRecallProvider implements RecallProvider
{
    public function manifest(): RecallProviderManifest
    {
        return new RecallProviderManifest('task-context', '1.0', []);
    }

    public function collect(TaskBrief $task, RecallRootConfig $rootConfig): RecallProviderResult
    {
        $sourcePath = $task->sourcePath === null ? null : $rootConfig->projectSourceRef($task->sourcePath);
        $payload = [
            'task_id' => $task->id,
            'goal' => $task->description,
            'files' => $task->files,
            'scope' => $task->scopes,
            'non_goals' => $task->nonGoals,
            'validation' => $task->validation,
            'acceptance_criteria' => $task->acceptanceCriteria,
            'behavior_anchors' => $task->behaviorAnchors,
            'tags' => $task->tags,
            'targets' => $task->targets,
            'status' => $task->status,
            'revision' => $task->revision,
            'source_path' => $sourcePath,
            'governed_run' => $task->governedRun?->toArray(),
        ];
        if ($task->operatingPrompts !== []) {
            $payload['operating_prompts'] = array_map(
                static fn (OperatingPromptRequest $request): array => $request->toArray(),
                $task->operatingPrompts,
            );
        }

        return new RecallProviderResult(
            CanonicalJson::digest($payload),
            [new RecallFact(
                'task.' . $task->id,
                'task_context',
                $task->governedRun !== null
                    ? 'approved_contract_bound_to_governed_run'
                    : ($task->status === 'approved' ? 'approved_task_input' : 'task_input'),
                $sourcePath ?? 'inline',
                $task->scopes === [] ? $task->files : $task->scopes,
                $payload,
                'task:' . $task->id,
            )],
        );
    }
}
