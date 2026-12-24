<?php

declare(strict_types=1);

namespace voku\AgentRecallCompiler\Tests;

use FilesystemIterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Runs `examples/` as shipped, because a coding agent copies them.
 *
 * voku/agent-learning is only a development dependency. A project that installs Recall alone does not have it, and
 * no other test would notice a class that is missing there, so each case also runs without it.
 *
 * @internal
 */
final class ShippedExamplesTest extends TestCase
{
    private const string COMPILATION = 'compilation.PROJECT-123.2026-06-18.001';

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-recall-examples-' . bin2hex(random_bytes(6));
        $source = dirname(__DIR__) . '/examples';
        mkdir($this->root, 0o775, true);
        foreach ($this->entries($source, false) as $entry) {
            $target = $this->root . substr($entry->getPathname(), strlen($source));
            $entry->isDir() ? mkdir($target) : copy($entry->getPathname(), $target);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->entries($this->root, true) as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->root);
    }

    /** @return iterable<string, array{bool}> */
    public static function installs(): iterable
    {
        yield 'with agent-learning' => [true];
        yield 'Recall alone' => [false];
    }

    #[DataProvider('installs')]
    public function testEndToEndExampleRuns(bool $withAgentLearning): void
    {
        $this->compile(self::COMPILATION, $withAgentLearning);

        self::assertStringContainsString('Do not read the session in a service.', (string) file_get_contents($this->root . '/out/system.md'));
        $draft = $this->json('out/recall-log.draft.json');
        $completed = $this->json('end-to-end/recall-log.completed.json');
        self::assertSame($draft['evaluated_guidance'], $completed['evaluated_guidance']);
        self::assertSame($draft['compilation_id'], $completed['compilation_id']);

        [$exit, $stdout, $stderr] = $this->log('end-to-end/recall-log.completed.json', $withAgentLearning);

        self::assertSame(0, $exit, $stderr);
        self::assertStringContainsString('- evaluated guidance: 1, guidance outcomes: 1, operating-prompt outcomes: 0', $stdout);
        self::assertStringContainsString('"outcome":"helpful"', $this->history('outcomes.jsonl'));

        // A second session on the same day reads the ids of the first.
        $this->compile('compilation.PROJECT-123.2026-06-18.002', $withAgentLearning);
        [$exit, , $stderr] = $this->log('out/recall-log.draft.json', $withAgentLearning);

        self::assertSame(0, $exit, $stderr);
        $selections = $this->history('recall-selections.jsonl');
        self::assertSame(2, substr_count($selections, "\n"));
        self::assertSame(2, substr_count($selections, $withAgentLearning ? '"schema_version":"2.0"' : '"schema_version":"1.0"'));
        self::assertSame(2, preg_match_all('/recall-selection\.[0-9-]+\.[0-9]+/', $selections, $ids));
        self::assertCount(2, array_unique($ids[0]));
    }

    public function testHistoryOfAgentLearningNeedsAgentLearning(): void
    {
        $this->compile(self::COMPILATION, true);
        [$exit, , $stderr] = $this->log('end-to-end/recall-log.completed.json', true);
        self::assertSame(0, $exit, $stderr);
        $before = $this->history('recall-selections.jsonl');

        [$exit, , $stderr] = $this->log('end-to-end/recall-log.completed.json', false);

        self::assertSame(1, $exit);
        self::assertStringContainsString('recall-selections.jsonl:1', $stderr);
        self::assertStringContainsString('install voku/agent-learning ^0.27', $stderr);
        self::assertSame($before, $this->history('recall-selections.jsonl'));
    }

    #[DataProvider('installs')]
    public function testApprovedGuidanceThatCannotBeReadStopsTheCompile(bool $withAgentLearning): void
    {
        file_put_contents($this->root . '/agent-learning/proposals/approved/proposal.2026-06-17.002.json', '{"schema_version":"1.0",');

        [$exit, , $stderr] = $this->recall(['compile', '--root', 'agent-learning', '--task-brief', 'end-to-end/task-brief.json', '--output-dir', 'out'], $withAgentLearning);

        self::assertSame(1, $exit);
        self::assertStringContainsString('proposal.2026-06-17.002.json', $stderr);
        self::assertFileDoesNotExist($this->root . '/out/system.md');
    }

    /** The draft was compiled before the file broke, and its rule is still readable. */
    #[DataProvider('installs')]
    public function testUnreadableGuidanceDoesNotStopTheOutcomeOfAnotherRule(bool $withAgentLearning): void
    {
        $this->compile(self::COMPILATION, $withAgentLearning);
        mkdir($this->root . '/agent-learning/proposals/retired');
        file_put_contents($this->root . '/agent-learning/proposals/retired/proposal.2025-01-01.001.json', '{"schema_version":"1.0",');
        file_put_contents($this->root . '/agent-learning/proposals/approved/proposal.2025-01-01.002.json', '');

        [$exit, , $stderr] = $this->log('end-to-end/recall-log.completed.json', $withAgentLearning);
        self::assertSame(0, $exit, $stderr);

        // Its own rule cannot be read: the message names the files that may hold it.
        file_put_contents($this->root . '/agent-learning/proposals/approved/proposal.2026-06-17.001.json', '{');
        [$exit, , $stderr] = $this->log('out/recall-log.draft.json', $withAgentLearning);

        self::assertSame(1, $exit);
        self::assertStringContainsString("referenced guidance 'proposal.2026-06-17.001' does not exist in learning repository", $stderr);
        self::assertStringContainsString('approved/proposal.2026-06-17.001.json', $stderr);
    }

    private function compile(string $compilationId, bool $withAgentLearning): void
    {
        [$exit, , $stderr] = $this->recall([
            'compile', '--root', 'agent-learning', '--task-brief', 'end-to-end/task-brief.json', '--output-dir', 'out', '--compilation-id', $compilationId,
        ], $withAgentLearning);
        self::assertSame(0, $exit, $stderr);
    }

    /** @return array{int, string, string} */
    private function log(string $draft, bool $withAgentLearning): array
    {
        return $this->recall(['log-outcome', '--root', 'agent-learning', '--draft', $draft, '--by', 'agent', '--commit', 'working-tree'], $withAgentLearning);
    }

    /**
     * @param list<string> $arguments
     * @return array{int, string, string}
     */
    private function recall(array $arguments, bool $withAgentLearning): array
    {
        $code = '$loader = require ' . var_export(dirname(__DIR__) . '/vendor/autoload.php', true) . ';'
            . ($withAgentLearning ? '' : '$loader->unregister(); spl_autoload_register(static fn (string $class): ?bool => str_starts_with($class, "voku\\\\AgentLearning\\\\") ? null : $loader->loadClass($class));')
            . 'exit((new voku\AgentRecallCompiler\Cli())->run($argv));';
        $process = proc_open(
            [PHP_BINARY, '-r', $code, '--', ...$arguments],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->root,
        );
        self::assertIsResource($process);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $stdout, $stderr];
    }

    private function history(string $file): string
    {
        return (string) file_get_contents($this->root . '/agent-learning/history/' . $file);
    }

    /** @return array<string, mixed> */
    private function json(string $file): array
    {
        $data = json_decode((string) file_get_contents($this->root . '/' . $file), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        /** @var array<string, mixed> $data */
        return $data;
    }

    /** @return iterable<SplFileInfo> */
    private function entries(string $directory, bool $childFirst): iterable
    {
        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            $childFirst ? RecursiveIteratorIterator::CHILD_FIRST : RecursiveIteratorIterator::SELF_FIRST,
        );
        foreach ($entries as $entry) {
            self::assertInstanceOf(SplFileInfo::class, $entry);
            yield $entry;
        }
    }
}
