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

        // A reference that is already relative stays, because the working directory need not be the project root.
        if (!self::isAbsolute($sourceRef)) {
            return $sourceRef;
        }

        // A fragment is not a path. A "#" starts one unless it is part of a file or directory name that exists.
        for ($hash = strpos($sourceRef, '#'); $hash !== false; $hash = strpos($sourceRef, '#', $hash + 1)) {
            if (!file_exists(substr($sourceRef, 0, $hash + strcspn($sourceRef, '/\\', $hash)))) {
                $file = substr($sourceRef, 0, $hash);

                return ($this->inProject($file) ?? $file) . substr($sourceRef, $hash);
            }
        }

        return $this->inProject($sourceRef) ?? $sourceRef;
    }

    /**
     * Makes a path that a caller gave relative to the working directory absolute if it is in the project.
     *
     * After that `projectSourceRef()` can name it, whatever the working directory is. Everything else stays as given,
     * also text that is not a path, unless the caller knows that it is the path of a file that may be missing.
     */
    public function resolveArgument(string $path, bool $mayBeMissing = false): string
    {
        if (self::isAbsolute($path) || (!$mayBeMissing && !file_exists($path))) {
            return $path;
        }

        return $this->canonicalInProject($path) ?? $path;
    }

    /** Names a path for a command that reads it from a directory. An absolute path outside the project stays. */
    public function pathFrom(string $directory, string $path): string
    {
        $target = $this->canonicalInProject($path);
        if ($target === null && self::isAbsolute($path)) {
            return $path;
        }

        // ".." leaves the directory that a link leads to, not the one that has the link.
        $from = explode('/', trim(self::withSlashes(realpath($directory) ?: self::absolute($directory)), '/'));
        $to = explode('/', trim(self::withSlashes($target ?? self::absolute($path)), '/'));
        while ($from !== [] && $to !== [] && $from[0] === $to[0]) {
            array_shift($from);
            array_shift($to);
        }

        return implode('/', [...array_fill(0, count($from), '..'), ...$to]) ?: '.';
    }

    private function canonicalInProject(string $path): ?string
    {
        $relative = $this->inProject($path);
        $root = realpath((string) $this->projectRoot);

        return match (true) {
            $relative === null || $root === false => null,
            $relative === '.' => $root,
            default => rtrim($root, '/\\') . '/' . $relative,
        };
    }

    /**
     * The path relative to the project root, or null for a path elsewhere.
     *
     * It is the text below the nearest directory that is the project root, so a link in the project keeps its own name
     * and a missing file has one too, whichever link leads to the project.
     */
    private function inProject(string $path): ?string
    {
        if ($this->projectRoot === null || trim($this->projectRoot) === '') {
            return null;
        }
        $root = realpath($this->projectRoot);
        if ($root === false) {
            return self::below($this->projectRoot, $path);
        }

        $path = self::absolute($path);
        $real = null;
        for ($directory = $path; ; $directory = dirname($directory)) {
            $resolved = realpath($directory);
            if ($resolved === $root) {
                return self::below($directory, $path);
            }
            if ($resolved !== false) {
                $real ??= $resolved . substr($path, strlen($directory));
            }
            if (dirname($directory) === $directory) {
                break;
            }
        }

        // A link elsewhere may lead to a directory in the project.
        return $real === null ? null : self::below($root, $real);
    }

    /** An absolute path without `.` and `..`. The parent of a link is the parent of what it leads to. */
    private static function absolute(string $path): string
    {
        $given = self::isAbsolute($path) ? $path : getcwd() . '/' . $path;
        $separated = self::withSlashes($given);
        if (preg_match('~/(?:\.{0,2}/|\.{1,2}$)~', $separated) !== 1) {
            return $given;
        }

        $parts = [];
        foreach (explode('/', $separated) as $position => $part) {
            if ($part === '..') {
                $directory = implode('/', $parts);
                // What follows may be missing or have a fragment, so the whole path cannot be asked for its target.
                $parts = match (true) {
                    count($parts) === 1 => $parts,
                    is_link($directory) && ($target = realpath($directory)) !== false => explode('/', rtrim(self::withSlashes(dirname($target)), '/')),
                    default => array_slice($parts, 0, -1),
                };
            } elseif ($position === 0 || ($part !== '' && $part !== '.')) {
                $parts[] = $part;
            }
        }

        return implode('/', $parts) ?: '/';
    }

    /** Elsewhere than on Windows, a backslash is part of a name. */
    private static function withSlashes(string $path): string
    {
        return DIRECTORY_SEPARATOR === '\\' ? str_replace('\\', '/', $path) : $path;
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
