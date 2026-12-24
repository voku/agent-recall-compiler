<?php

declare(strict_types=1);

namespace voku\AgentRecallCompiler\Provider;

use RuntimeException;
use voku\AgentMap\Context\EditContextPlanner;
use voku\AgentMap\Context\EditContextPolicy;
use voku\AgentMap\Index\AgentMapIndex;
use voku\AgentMap\Index\FileEntry;
use voku\AgentMap\Index\IndexReader;
use voku\AgentMap\Search\Embedding\CorpusEmbeddingProvider;
use voku\AgentMap\Search\HybridSearch;
use voku\AgentMap\Search\SearchReadinessInspector;
use voku\AgentMap\Search\SearchIndexStore;
use voku\AgentRecallCompiler\RecallRootConfig;
use voku\AgentRecallCompiler\TaskBrief;

/**
 * Read-only adapter for agent-map indexes. agent-map owns decoding,
 * freshness checks, target resolution, relation traversal, and source slicing;
 * recall only turns those deterministic results into provider facts.
 */
final readonly class MapRecallProvider implements RecallProvider
{
    /**
     * A brief shorter than this is a label, not a query. Running hybrid search on "fix bug" returns
     * whatever the corpus happens to weight highest and would present it as a lead.
     */
    private const MIN_QUERY_LENGTH = 12;

    public function __construct(
        private string $indexPath,
        private ?string $sourceRoot = null,
        private EditContextPolicy $policy = new EditContextPolicy(),
        private IndexReader $reader = new IndexReader(),
        private EditContextPlanner $planner = new EditContextPlanner(),
        private ?string $searchDatabase = null,
        private int $searchLimit = 8,
    ) {
    }

    public function manifest(): RecallProviderManifest
    {
        return new RecallProviderManifest(
            'agent-map',
            // Implicit repository-wide architecture discovery is intentionally absent.
            // The optional ranked-search fact has a distinct provider version.
            $this->searchDatabase === null ? '3.0' : '3.1',
            array_values(array_filter([$this->indexPath, $this->sourceRoot, $this->searchDatabase])),
            required: false,
        );
    }

    public function collect(TaskBrief $task, RecallRootConfig $rootConfig): RecallProviderResult
    {
        $map = $this->reader->read($this->indexPath);
        $runtimeMap = RuntimeMap::at($map, $this->sourceRoot);
        $facts = [$this->snapshotFact($map)];

        $filesByPath = [];
        foreach ($runtimeMap->files as $file) {
            $filesByPath[$file->path] = $file;
        }
        ksort($filesByPath, SORT_STRING);

        $staleByPath = [];
        foreach ($runtimeMap->staleEntries() as $stale) {
            $staleByPath[$stale['path']] = $stale['reason'];
        }

        $inheritedSymbolIds = self::inheritedSymbolIds($runtimeMap);

        foreach ($task->files as $path) {
            $file = $filesByPath[$path] ?? null;
            if ($file === null) {
                $facts[] = new RecallFact(
                    'map.missing.' . $path,
                    'navigation_status',
                    'derived_navigation',
                    $this->indexPath,
                    [$path],
                    ['path' => $path, 'status' => 'missing'],
                );
                continue;
            }
            if (isset($staleByPath[$path])) {
                $facts[] = new RecallFact(
                    'map.stale.' . $path,
                    'navigation_status',
                    'derived_navigation',
                    $this->indexPath,
                    [$path],
                    ['path' => $path, 'status' => 'stale', 'reason' => $staleByPath[$path]],
                );
                continue;
            }

            $facts[] = $this->fileFact($runtimeMap, $file, $inheritedSymbolIds);
        }

        foreach ($task->targets as $target) {
            $plan = $this->planner->plan($runtimeMap, $target, $this->policy);
            $payload = $plan->toArray();
            $scope = [];
            foreach ($plan->slices as $slice) {
                $scope[$slice->path] = true;
            }
            $paths = array_keys($scope);
            sort($paths, SORT_STRING);

            $facts[] = new RecallFact(
                id: 'map.edit-context.' . $this->factSuffix($target),
                type: 'edit_context',
                authority: 'derived_navigation',
                sourceRef: $this->indexPath . '#' . $target,
                scope: $paths,
                payload: $payload,
            );
        }

        foreach ($this->searchFacts($runtimeMap, $task, $rootConfig) as $searchFact) {
            $facts[] = $searchFact;
        }

        // The digest agent-map owns: it leaves out the directory the index was built in, which the file names.
        return new RecallProviderResult($map->mapDigest(), $facts);
    }

    /**
     * Ranked candidates from agent-map's derived hybrid-search index.
     *
     * Explicitly opt-in and explicitly separate from the exact facts above: `edit_context` and
     * `navigation` are resolved through the canonical map, this is a ranking. It never widens the
     * effective task scope, and every reason it cannot produce candidates is emitted as a status
     * fact instead of being dropped - a silently absent candidate list is indistinguishable from
     * "the search found nothing", which is a different answer.
     *
     * @return list<RecallFact>
     */
    private function searchFacts(AgentMapIndex $map, TaskBrief $task, RecallRootConfig $rootConfig): array
    {
        if ($this->searchDatabase === null) {
            return [];
        }

        $query = trim($task->description);
        if (strlen($query) < self::MIN_QUERY_LENGTH) {
            return [$this->searchStatusFact('skipped', 'task description is too short to be a search query')];
        }

        $readiness = (new SearchReadinessInspector())->inspect($map, $this->indexPath, $this->searchDatabase);
        if (!$readiness->isReady()) {
            $databaseRef = $rootConfig->projectSourceRef($this->searchDatabase);
            $message = $readiness->message === null ? null : str_replace($this->searchDatabase, $databaseRef, $readiness->message);
            $recoveryCommand = $readiness->recoveryCommand === null ? null : $this->projectRecoveryCommand($readiness->recoveryCommand, $map->root, $rootConfig);
            $reason = $message ?? 'Search readiness is not established.';
            if ($recoveryCommand !== null) {
                $reason .= ' Recovery: ' . $recoveryCommand;
            }

            return [$this->searchStatusFact(
                $readiness->state,
                $reason,
                [
                    'reason_code' => $readiness->reason,
                    'message' => $message,
                    'database_path' => $databaseRef,
                    'map_snapshot' => $readiness->mapSnapshot,
                    'search_index_snapshot' => $readiness->searchSnapshot,
                    'recovery_command' => $recoveryCommand,
                ],
            )];
        }

        $store = new SearchIndexStore($this->searchDatabase);
        $mapSnapshot = $readiness->mapSnapshot;
        $indexSnapshot = $readiness->searchSnapshot;

        $result = (new HybridSearch(embeddings: $this->corpusProvider($store)))
            ->search($map, $store, $query, $this->searchLimit);

        /** @var list<array<string, mixed>> $hits */
        $hits = $result['results'];
        $scope = [];
        foreach ($hits as $hit) {
            if (is_string($hit['file_path'])) {
                $scope[$hit['file_path']] = true;
            }
        }
        $paths = array_keys($scope);
        sort($paths, SORT_STRING);

        return [new RecallFact(
            id: 'map.search.candidates',
            type: 'navigation_candidates',
            authority: 'derived_navigation',
            sourceRef: $this->searchDatabase,
            scope: $paths,
            payload: [
                'status' => 'ranked',
                'query' => $query,
                'limit' => $this->searchLimit,
                'effective_mode' => $result['effective_mode'],
                'degraded' => $result['degraded'],
                'degraded_reason' => $result['degraded_reason'],
                'structural_terms' => $result['structural_terms'],
                'map_snapshot' => $mapSnapshot,
                'search_index_snapshot' => $indexSnapshot,
                'results' => $hits,
            ],
        )];
    }

    /**
     * The command of agent-map with the paths it was given, for a run in the project root.
     *
     * agent-map reads `--index` and `--database` from the directory that `--root` names. A command of another form, and
     * one for a map root outside the project, stays as it is.
     */
    private function projectRecoveryCommand(string $command, string $mapRoot, RecallRootConfig $rootConfig): string
    {
        $arguments = self::searchIndexArguments($mapRoot, $this->indexPath, (string) $this->searchDatabase);
        $rootRef = $rootConfig->projectSourceRef($mapRoot);
        if ($rootRef === $mapRoot || !str_ends_with($command, $arguments)) {
            return $command;
        }

        $fromMapRoot = static function (string $path) use ($rootConfig, $rootRef): string {
            $ref = $rootConfig->projectSourceRef($path);
            if ($ref === $path || $rootRef === '.') {
                return $ref;
            }

            return str_starts_with($ref, $rootRef . '/')
                ? substr($ref, strlen($rootRef) + 1)
                : str_repeat('../', substr_count($rootRef, '/') + 1) . $ref;
        };

        return substr($command, 0, -strlen($arguments))
            . self::searchIndexArguments($rootRef, $fromMapRoot($this->indexPath), $fromMapRoot((string) $this->searchDatabase));
    }

    private static function searchIndexArguments(string $root, string $index, string $database): string
    {
        $arguments = '';
        foreach (['root' => $root, 'index' => $index, 'database' => $database] as $name => $value) {
            $arguments .= ' --' . $name . '='
                . (preg_match('#^[A-Za-z0-9_@%+=:,./-]+$#', $value) === 1 ? $value : escapeshellarg($value));
        }

        return $arguments;
    }

    /** @param array<string, mixed> $extra */
    private function searchStatusFact(string $status, string $reason, array $extra = []): RecallFact
    {
        return new RecallFact(
            id: 'map.search.status',
            type: 'navigation_candidates',
            authority: 'derived_navigation',
            sourceRef: (string) $this->searchDatabase,
            scope: [],
            payload: ['status' => $status, 'reason' => $reason] + $extra,
        );
    }

    /**
     * Ask Map to restore the weighting the stored vectors were written with. Refitting here would
     * produce a different vector space and silently compare query vectors against neighbours that
     * were never in it; a null provider degrades to structural+lexical and says so in the fact
     * payload.
     */
    private function corpusProvider(SearchIndexStore $store): ?CorpusEmbeddingProvider
    {
        return $store->semanticProvider();
    }

    private function snapshotFact(AgentMapIndex $map): RecallFact
    {
        return new RecallFact(
            id: 'map.snapshot',
            type: 'navigation_metadata',
            authority: 'derived_navigation',
            sourceRef: $this->indexPath,
            scope: [],
            payload: [
                'schema_version' => $map->schemaVersion,
                'backend' => $map->backend,
                'map_digest' => $map->mapDigest(),
                'fingerprint' => $map->fingerprint?->toArray(),
            ],
        );
    }

    /**
     * @param array<string, true> $inheritedSymbolIds
     */
    private function fileFact(AgentMapIndex $map, FileEntry $file, array $inheritedSymbolIds): RecallFact
    {
        $symbolIds = [];
        foreach ($file->symbols as $symbol) {
            if (isset($inheritedSymbolIds[$symbol->id()])) {
                continue;
            }
            $symbolIds[$symbol->id()] = true;
            foreach ($symbol->methods as $method) {
                $symbolIds[$symbol->methodId($method)] = true;
            }
        }

        $relations = [];
        foreach ($map->relations as $relation) {
            $touchesFile = $relation->file === $file->path || isset($symbolIds[$relation->sourceId]);
            if (!$touchesFile) {
                foreach ($relation->targetIds as $targetId) {
                    if (isset($symbolIds[$targetId])) {
                        $touchesFile = true;
                        break;
                    }
                }
            }
            if ($touchesFile) {
                $relations[] = $relation->toArray();
            }
        }

        $diagnostics = [];
        foreach ($map->diagnostics as $diagnostic) {
            if ($diagnostic->file === $file->path || ($diagnostic->symbolId !== null && isset($symbolIds[$diagnostic->symbolId]))) {
                $diagnostics[] = $diagnostic->toArray();
            }
        }

        $payload = $file->toArray();
        $payload['map_digest'] = $map->mapDigest();
        $payload['relations'] = $relations;
        $payload['diagnostics'] = $diagnostics;

        return new RecallFact(
            id: 'map.file.' . $file->path,
            type: 'navigation',
            authority: 'derived_navigation',
            sourceRef: $this->indexPath,
            scope: [$file->path],
            payload: $payload,
        );
    }

    /**
     * Symbol ids the map lists under more than one file.
     *
     * A file entry also carries the base classes its own symbols extend, so an
     * external parent such as PHPUnit\Framework\TestCase is attributed to every
     * file inheriting it. Matching incoming relations against those shared ids
     * makes each file absorb the relation graph of every sibling sharing a
     * parent, which grows with the square of the inheriting files. A symbol
     * listed by several files is declared by none of them.
     *
     * @return array<string, true>
     */
    private static function inheritedSymbolIds(AgentMapIndex $map): array
    {
        $owners = [];
        foreach ($map->files as $entry) {
            foreach ($entry->symbols as $symbol) {
                $owners[$symbol->id()][$entry->path] = true;
            }
        }

        $inherited = [];
        foreach ($owners as $symbolId => $paths) {
            if (count($paths) > 1) {
                $inherited[$symbolId] = true;
            }
        }

        return $inherited;
    }

    private function factSuffix(string $value): string
    {
        $slug = strtolower((string) preg_replace('/[^a-zA-Z0-9]+/', '.', trim($value)));
        $slug = trim($slug, '.');
        if ($slug === '') {
            $slug = 'value';
        }

        return substr($slug, 0, 80) . '.' . substr(hash('sha256', $value), 0, 12);
    }
}
