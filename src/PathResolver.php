<?php

declare(strict_types=1);

namespace voku\AgentRecallCompiler;

use InvalidArgumentException;
use RuntimeException;

final class PathResolver
{
    private const string DEFAULT_LEARNING_ROOT = '.agent-loop/learning';

    /**
     * Resolve a learning root, or the one of a project directory. If null, search the project upwards from CWD.
     */
    public function resolve(?string $path = null): string
    {
        if ($path !== null && trim($path) !== '') {
            $real = realpath($path);
            $target = $real !== false ? str_replace('\\', '/', $real) : rtrim(str_replace('\\', '/', $path), '/');

            // A repository of rules may also have a `.agent-loop/learning`. Its rules are what the caller named, unless
            // its configuration names others.
            return self::holdsRules($target) && $this->configuredLearningRootFromInitJson($target) === null
                ? $target
                : $this->learningRootOf($target) ?? $target;
        }

        $cwd = getcwd();
        if ($cwd === false) {
            throw new InvalidArgumentException('cannot resolve current working directory');
        }

        foreach ($this->upwardsFrom($cwd) as $directory) {
            $learningRoot = $this->learningRootOf($directory);
            if ($learningRoot !== null) {
                return $learningRoot;
            }
        }

        return str_replace('\\', '/', $cwd . '/' . self::DEFAULT_LEARNING_ROOT);
    }

    /**
     * The project that a learning root belongs to: the first directory, at or above one of the given ones, that has it.
     *
     * @param list<string> $directories
     */
    public function projectOf(string $learningRoot, array $directories): ?string
    {
        foreach ($directories as $start) {
            foreach ($this->upwardsFrom($start) as $directory) {
                if ($this->learningRootOf($directory) === $learningRoot) {
                    return $directory;
                }
            }
        }

        return null;
    }

    /**
     * What makes a directory a project: `.agent-loop/init.json` names its learning root, or it has the default one.
     */
    private function learningRootOf(string $directory): ?string
    {
        $learningRoot = $this->configuredLearningRootFromInitJson($directory);
        if ($learningRoot === null) {
            $learningRoot = $directory . '/' . self::DEFAULT_LEARNING_ROOT;
            if (!is_dir($learningRoot)) {
                return null;
            }
        }
        $real = realpath($learningRoot);

        return $real !== false ? str_replace('\\', '/', $real) : $learningRoot;
    }

    /** Whether a directory is a learning root itself. Not `history/` or `templates/`, which other projects have too. */
    private static function holdsRules(string $directory): bool
    {
        return is_dir($directory . '/findings') || is_dir($directory . '/proposals');
    }

    /** @return iterable<string> */
    private function upwardsFrom(string $directory): iterable
    {
        $directory = realpath($directory);
        while ($directory !== false) {
            yield str_replace('\\', '/', $directory);
            $parent = dirname($directory);
            $directory = $parent === $directory ? false : $parent;
        }
    }

    private function configuredLearningRootFromInitJson(string $projectDirectory): ?string
    {
        $initJsonPath = $projectDirectory . '/.agent-loop/init.json';
        if (!is_file($initJsonPath)) {
            return null;
        }

        // Without it, the rules of another project above this one could be read instead.
        $decoded = json_decode((string) @file_get_contents($initJsonPath), true);
        if (!is_array($decoded)) {
            throw new RuntimeException('project configuration is not a readable JSON object: ' . $initJsonPath);
        }

        $configured = $decoded['paths']['learning_root'] ?? null;
        if (!is_string($configured) || trim($configured) === '') {
            return null;
        }

        $configured = trim($configured);
        if (str_starts_with($configured, '/') || preg_match('/^[A-Za-z]:[\\\\\\/]/', $configured) === 1) {
            return rtrim(str_replace('\\', '/', $configured), '/');
        }

        return rtrim(str_replace('\\', '/', $projectDirectory . '/' . $configured), '/');
    }
}
