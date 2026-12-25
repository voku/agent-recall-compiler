<?php

declare(strict_types=1);

namespace voku\AgentRecallCompiler\Provider;

use voku\AgentMap\Index\AgentMapIndex;

/** Binds a stored agent-map index to the checkout it is read in. */
final class RuntimeMap
{
    /**
     * Every other part of the index is kept, so the result has the digest of the stored map.
     * `AgentMapIndex::withRoot()` does the same, but not every supported agent-map version has it.
     */
    public static function at(AgentMapIndex $map, ?string $sourceRoot): AgentMapIndex
    {
        return new AgentMapIndex(
            schemaVersion: $map->schemaVersion,
            root: $sourceRoot === null || trim($sourceRoot) === '' ? $map->root : rtrim($sourceRoot, '/\\'),
            backend: $map->backend,
            files: $map->files,
            relations: $map->relations,
            diagnostics: $map->diagnostics,
            fingerprint: $map->fingerprint,
            localBindings: $map->localBindings,
            localExits: $map->localExits,
        );
    }
}
