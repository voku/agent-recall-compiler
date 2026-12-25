<?php

declare(strict_types=1);

namespace voku\AgentRecallCompiler\Provider;

use RuntimeException;

/**
 * Optional adapter over voku/agent-learning's public LearningCatalog.
 *
 * Which Findings are open is the owner's decision; Recall neither reads `findings/**` nor repeats that rule. An
 * installed Learning version without this read contributes nothing. Once it is there, a failure is an exception and
 * never an empty list.
 */
final readonly class AgentLearningFindingProjectionSource implements LearningFindingProjectionSource
{
    private const string DEFAULT_CATALOG_CLASS = 'voku\\AgentLearning\\LearningCatalog';

    public function __construct(private string $catalogClass = self::DEFAULT_CATALOG_CLASS)
    {
    }

    public function isAvailable(): bool
    {
        return class_exists($this->catalogClass) && method_exists($this->catalogClass, 'openValidatedFindings');
    }

    public function openFindings(string $learningRoot): array
    {
        if (!$this->isAvailable()) {
            throw new RuntimeException('Installed Learning owner does not expose LearningCatalog::openValidatedFindings().');
        }

        $catalogClass = $this->catalogClass;
        $catalog = new $catalogClass($learningRoot);
        if (!is_callable([$catalog, 'openValidatedFindings'])) {
            throw new RuntimeException('Installed Learning owner does not expose LearningCatalog::openValidatedFindings().');
        }
        $findings = $catalog->openValidatedFindings();
        if (!is_array($findings)) {
            throw new RuntimeException('LearningCatalog::openValidatedFindings() must return a list.');
        }

        $result = [];
        foreach ($findings as $finding) {
            if (!is_object($finding) || !is_callable([$finding, 'toArray'])) {
                throw new RuntimeException('LearningCatalog::openValidatedFindings() must return typed projections.');
            }
            $data = $finding->toArray();
            if (!is_array($data)) {
                throw new RuntimeException('Learning Finding projection toArray() must return an array.');
            }
            /** @var array<string, mixed> $data */
            $id = $this->string($data, 'id', 'a Finding');
            if (($data['status'] ?? null) !== 'validated') {
                throw new RuntimeException('LearningCatalog::openValidatedFindings() returned ' . $id . ', which is not validated.');
            }
            $result[] = new LearningFindingProjection(
                id: $id,
                taskId: $this->string($data, 'task_id', $id),
                confirmedAt: $this->string($data, 'validated_at', $id),
                conclusion: $this->string($data, 'validated_conclusion', $id),
                observation: $this->string($data, 'observation', $id),
                confidence: $this->string($data, 'confidence', $id),
                scope: $this->scope($data['scope'] ?? null, $id),
            );
        }

        return $result;
    }

    /** @param array<string, mixed> $data */
    private function string(array $data, string $key, string $finding): string
    {
        $value = $data[$key] ?? null;
        if (!is_string($value) || trim($value) === '') {
            throw new RuntimeException('Learning projection of ' . $finding . ' requires non-empty ' . $key . '.');
        }

        return trim($value);
    }

    /** @return list<string> the paths; the owner accepts an empty entry, which names none */
    private function scope(mixed $value, string $finding): array
    {
        if (!is_array($value)) {
            throw new RuntimeException('Learning projection of ' . $finding . ' requires array scope.');
        }
        $scope = [];
        foreach ($value as $entry) {
            if (!is_string($entry)) {
                throw new RuntimeException('Learning projection of ' . $finding . ' requires strings in scope.');
            }
            if (trim($entry) !== '') {
                $scope[] = trim($entry);
            }
        }

        return array_values(array_unique($scope));
    }
}
