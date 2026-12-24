<?php

declare(strict_types=1);

namespace voku\AgentRecallCompiler;

final readonly class RecallRootConfig
{
    public function __construct(
        public string $root,
        public string $activeConstraintsDir,
        public ?string $projectRoot = null,
    ) {
    }

    /**
     * Names a source below the project root relative to it, with its `#fragment` if it has one.
     *
     * Artifacts name their sources this way, so the same repository gives the same bundle in every directory.
     * A source elsewhere, and a reference that is not a path, stays as given.
     */
    public function projectSourceRef(string $sourceRef): string
    {
        if ($this->projectRoot === null || trim($this->projectRoot) === '') {
            return $sourceRef;
        }

        $relative = self::below($this->projectRoot, $sourceRef);
        if ($relative !== null) {
            return $relative;
        }

        // The project root and the source may name the same directory through different links. A reference that is
        // already relative stays, because the working directory need not be the project root.
        $path = explode('#', $sourceRef, 2)[0];
        if (preg_match('~^(?:[A-Za-z]:)?[/\\\\]~', $path) !== 1) {
            return $sourceRef;
        }

        $realRoot = realpath($this->projectRoot);
        $realPath = realpath($path);
        $relative = $realRoot === false || $realPath === false ? null : self::below($realRoot, $realPath);

        return $relative === null ? $sourceRef : $relative . substr($sourceRef, strlen($path));
    }

    private static function below(string $root, string $path): ?string
    {
        $root = rtrim(str_replace('\\', '/', $root), '/') . '/';
        $path = str_replace('\\', '/', $path);
        if (rtrim($path, '/') . '/' === $root) {
            return '.';
        }

        return str_starts_with($path, $root) ? substr($path, strlen($root)) : null;
    }
}
