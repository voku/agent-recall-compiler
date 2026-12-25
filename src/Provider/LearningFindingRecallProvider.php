<?php

declare(strict_types=1);

namespace voku\AgentRecallCompiler\Provider;

use Exception;
use voku\AgentRecallCompiler\CanonicalJson;
use voku\AgentRecallCompiler\RecallRootConfig;
use voku\AgentRecallCompiler\TaskBrief;

/**
 * Offers open validated Findings that are about the paths of the task, below LearningNotes in authority.
 *
 * The path decides whether a Finding is offered at all. Shared words only decide which of the matching ones come
 * first, so prose never brings in a Finding whose scope has nothing to do with the task.
 *
 * Findings are an optional extra: when the owner cannot list them, the compilation goes on and says so.
 */
final readonly class LearningFindingRecallProvider implements ConditionalRecallProvider
{
    private const int MAX_RENDERED_FINDINGS = 3;
    private const int MAX_CONTENT_CHARS = 1800;

    /**
     * Files at the project root that almost every change touches. Sharing only one of them says nothing about
     * what a task is about.
     */
    private const array COMMON_FILES = ['CHANGELOG.md', 'composer.lock'];

    public function __construct(
        private LearningFindingProjectionSource $source = new AgentLearningFindingProjectionSource(),
    ) {
    }

    public function isAvailable(RecallRootConfig $rootConfig): bool
    {
        return $this->source->isAvailable() && is_dir($rootConfig->root);
    }

    public function manifest(): RecallProviderManifest
    {
        return new RecallProviderManifest('agent-learning-findings', '1.0', [], required: false);
    }

    public function collect(TaskBrief $task, RecallRootConfig $rootConfig): RecallProviderResult
    {
        $files = array_values(array_diff(
            array_unique(array_map(LearningScopeMatch::normalizePath(...), $task->files)),
            self::COMMON_FILES,
        ));
        if ($files === []) {
            return $this->result([]);
        }
        try {
            $findings = $this->source->openFindings($rootConfig->root);
        } catch (Exception $exception) {
            return $this->result([$this->unavailable($exception, $rootConfig)]);
        }

        $taskWords = $this->words(implode(' ', [
            $task->description,
            ...array_map(static fn (string $file): string => pathinfo($file, PATHINFO_FILENAME), $files),
        ]));

        $matches = [];
        foreach ($findings as $finding) {
            $match = $this->match($finding, $files);
            if ($match === null) {
                continue;
            }
            $sharedWords = array_keys(array_intersect_key($taskWords, $this->words($finding->conclusion . ' ' . $finding->observation)));
            sort($sharedWords, SORT_STRING);
            $matches[] = [...$match, 'finding' => $finding, 'words' => array_map(strval(...), $sharedWords)];
        }
        usort($matches, static fn (array $left, array $right): int => [count($right['words']), $right['specificity'], $left['finding']->id]
            <=> [count($left['words']), $left['specificity'], $right['finding']->id]);

        $facts = [];
        foreach ($matches as $rank => $match) {
            $finding = $match['finding'];
            $render = $rank < self::MAX_RENDERED_FINDINGS;
            $facts[] = new RecallFact(
                id: 'learning-finding.' . $finding->id,
                type: 'learning_finding',
                authority: 'learning_finding',
                sourceRef: 'agent-learning:' . $finding->id,
                scope: $finding->scope,
                payload: [
                    'finding_id' => $finding->id,
                    'task_id' => $finding->taskId,
                    'confirmed_at' => $finding->confirmedAt,
                    'confidence' => $finding->confidence,
                    'conclusion' => $render ? $this->bounded($finding->conclusion) : '',
                    'observation' => $render ? $this->bounded($finding->observation) : '',
                    'matching_task_files' => $match['files'],
                    'matching_finding_scope' => $match['scope'],
                    'shared_words' => $match['words'],
                    'scope_specificity' => $match['specificity'],
                    'rank' => $rank + 1,
                    'render' => $render,
                    'omission_reason' => $render ? null : 'context_budget',
                ],
                lifecycle: 'historical',
            );
        }

        return $this->result($facts);
    }

    /** @param list<RecallFact> $facts */
    private function result(array $facts): RecallProviderResult
    {
        return new RecallProviderResult(
            sourceDigest: CanonicalJson::digest([
                'provider' => $this->manifest()->id,
                'facts' => array_map(static fn (RecallFact $fact): array => $fact->toArray(), $facts),
            ]),
            facts: $facts,
        );
    }

    private function unavailable(Exception $exception, RecallRootConfig $rootConfig): RecallFact
    {
        // Paths below the project, so the same state gives the same fact in every directory.
        $roots = array_map(static fn (string $root): string => rtrim($root, '/') . '/', array_filter([$rootConfig->root, $rootConfig->projectRoot ?? '']));

        return new RecallFact(
            id: 'learning-finding.unavailable',
            type: 'learning_finding_status',
            authority: 'learning_finding',
            sourceRef: 'agent-learning:findings',
            scope: [],
            payload: ['status' => 'unavailable', 'reason' => $this->bounded(str_replace($roots, '', mb_scrub($exception->getMessage(), 'UTF-8')))],
            lifecycle: 'historical',
        );
    }

    /**
     * @param list<string> $files
     * @return array{files: list<string>, scope: list<string>, specificity: int}|null
     */
    private function match(LearningFindingProjection $finding, array $files): ?array
    {
        $matchingFiles = [];
        $matchingScope = [];
        $specificity = 0;
        foreach ($files as $file) {
            foreach ($finding->scope as $entry) {
                $scope = LearningScopeMatch::normalizePath($entry);
                // "*" is the whole project and says nothing about a path, also not for a task that names it.
                $shared = $scope === '*' ? null : LearningScopeMatch::specificity($file, $scope);
                if ($shared !== null) {
                    $matchingFiles[$file] = $file;
                    $matchingScope[$entry] = $entry;
                    $specificity = max($specificity, $shared);
                }
            }
        }
        if ($matchingFiles === []) {
            return null;
        }
        sort($matchingFiles, SORT_STRING);
        sort($matchingScope, SORT_STRING);

        return ['files' => $matchingFiles, 'scope' => $matchingScope, 'specificity' => $specificity];
    }

    /**
     * The distinct words of at least four letters; "LearningCatalog" counts as "learning" and "catalog".
     *
     * @return array<string, true>
     */
    private function words(string $text): array
    {
        $text = preg_replace('/(?<=[\p{Ll}\p{N}])(?=\p{Lu})/u', ' ', $text) ?? $text;
        preg_match_all('/\p{L}[\p{L}\p{N}]{3,}/u', $text, $words);

        return array_fill_keys(array_map(static fn (string $word): string => mb_strtolower($word, 'UTF-8'), $words[0]), true);
    }

    private function bounded(string $text): string
    {
        if (mb_strlen($text, 'UTF-8') <= self::MAX_CONTENT_CHARS) {
            return $text;
        }

        return rtrim(mb_substr($text, 0, self::MAX_CONTENT_CHARS, 'UTF-8')) . ' [truncated by Learning Finding provider]';
    }
}
