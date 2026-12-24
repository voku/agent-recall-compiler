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
     * A source elsewhere, and a reference that is not an absolute path, stays as given.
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

        // A reference that is already relative stays, because the working directory need not be the project root.
        if (!self::isAbsolute($sourceRef)) {
            return $sourceRef;
        }

        // The project root and the source may name the same directory through different links. A directory name may
        // contain "#" too, so only the last one can start a fragment.
        $fragment = strrchr($sourceRef, '#');
        foreach ($fragment === false ? [''] : ['', $fragment] as $suffix) {
            $path = $this->realPathInProject(substr($sourceRef, 0, strlen($sourceRef) - strlen($suffix)), mayBeMissing: true);
            if ($path !== null) {
                return self::below((string) realpath($this->projectRoot), $path) . $suffix;
            }
        }

        return $sourceRef;
    }

    /**
     * Makes a path that a caller gave relative to the working directory absolute if it is in the project.
     *
     * After that `projectSourceRef()` can name it, whatever the working directory is. Everything else stays as given,
     * also text that is not a path, unless the caller knows that it is the path of a file that may be missing.
     */
    public function resolveArgument(string $path, bool $mayBeMissing = false): string
    {
        return self::isAbsolute($path) ? $path : $this->realPathInProject($path, $mayBeMissing) ?? $path;
    }

    private function realPathInProject(string $path, bool $mayBeMissing): ?string
    {
        $root = realpath((string) $this->projectRoot);
        $real = realpath($path);
        if ($real === false && $mayBeMissing) {
            $directory = realpath(dirname($path));
            $real = $directory === false ? false : rtrim($directory, '/\\') . '/' . basename($path);
        }

        return $root === false || $real === false || self::below($root, $real) === null ? null : $real;
    }

    private static function isAbsolute(string $path): bool
    {
        // Elsewhere than on Windows, a leading backslash starts a class name.
        return str_starts_with($path, '/') || preg_match(DIRECTORY_SEPARATOR === '\\' ? '~^(?:[A-Za-z]:)?[/\\\\]~' : '~^[A-Za-z]:[/\\\\]~', $path) === 1;
    }

    /** The part of a path below a root, with "/" between directories. A fragment is not a path and keeps its text. */
    private static function below(string $root, string $path): ?string
    {
        $root = rtrim(str_replace('\\', '/', $root), '/') . '/';
        $normalized = str_replace('\\', '/', $path);
        if (rtrim($normalized, '/') . '/' === $root) {
            return '.';
        }
        if (!str_starts_with($normalized, $root)) {
            return null;
        }

        $parts = explode('#', substr($path, strlen($root)), 2);
        $parts[0] = str_replace('\\', '/', $parts[0]);

        return implode('#', $parts);
    }
}
