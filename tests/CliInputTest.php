<?php

declare(strict_types=1);

namespace voku\AgentRecallCompiler\Tests;

use FilesystemIterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use voku\AgentRecallCompiler\CompileRequest;
use voku\AgentRecallCompiler\InlineCompileTask;
use voku\AgentRecallCompiler\RecallCompiler;
use voku\AgentRecallCompiler\Review\ReviewCli;

/**
 * Runs the real binary, because these contracts are what a coding agent sees: exit code, stdout and stderr.
 *
 * @internal
 */
final class CliInputTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-recall-cli-input-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/src', 0o775, true);
        file_put_contents($this->root . '/src/Greeter.php', "<?php\n\nfinal class Greeter {}\n");
    }

    protected function tearDown(): void
    {
        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($entries as $entry) {
            self::assertInstanceOf(SplFileInfo::class, $entry);
            $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->root);
    }

    /**
     * @param list<string> $arguments
     */
    #[DataProvider('refusedInput')]
    public function testInputThatIsNotUnderstoodIsNamedAndWritesNothing(array $arguments, string $message): void
    {
        [$exit, $stdout, $stderr] = $this->recall($arguments);

        self::assertSame(1, $exit, $stdout);
        self::assertStringContainsString($message, $stderr);
        self::assertSame('', $stdout);
        self::assertDirectoryDoesNotExist($this->root . '/.agent-loop');
        self::assertDirectoryDoesNotExist($this->root . '/.agent-recall');
    }

    /** @return iterable<string, array{list<string>, string}> */
    public static function refusedInput(): iterable
    {
        $compile = ['compile', '--task', 'DEMO-1', '--description', 'Greet', '--file', 'src/Greeter.php'];

        yield 'compile: misspelled option' => [
            ['compile', '--task', 'DEMO-1', '--descripton', 'Greet', '--file', 'src/Greeter.php'],
            'Unknown option --descripton for compile. Did you mean --description?',
        ];
        yield 'compile: option without a similar name' => [[...$compile, '--verbose', 'yes'], 'Unknown option --verbose for compile. Run'];
        yield 'compile: option of another command' => [[...$compile, '--draft', 'x.json'], 'Unknown option --draft for compile.'];
        yield 'compile: file without its option' => [
            ['compile', '--task', 'DEMO-1', '--description', 'Greet', 'src/Greeter.php'],
            'compile does not take the argument "src/Greeter.php".',
        ];
        yield 'compile: second task' => [[...$compile, '--task', 'DEMO-2'], 'Option --task may be given only once.'];
        yield 'compile: second task in the other form' => [[...$compile, '--task=DEMO-2'], 'Option --task may be given only once.'];
        yield 'compile: value that looks like an option' => [
            ['compile', '--task', 'DEMO-1', '--description', '--dry-run is ignored'],
            'Option --description requires a value. Write --description=VALUE if the value starts with "--".',
        ];
        yield 'compile: empty value' => [['compile', '--task=DEMO-1', '--description='], 'Option --description requires a value.'];
        yield 'compile: target without a map' => [[...$compile, '--target', 'Greeter::greet'], 'compile targets require --map-index'];
        yield 'compile: unknown operating prompt' => [
            [...$compile, '--operating-prompt-source', 'bundled', '--operating-prompt', '{"id":"implementation","arguments":{}}'],
            'unknown operating prompt id: implementation. Known ids: acceptance-criteria, adversarial-review, ',
        ];
        yield 'log-outcome: misspelled option' => [
            ['log-outcome', '--draft', 'x.json', '--by', 'agent', '--comit', 'abc'],
            'Unknown option --comit for log-outcome. Did you mean --commit?',
        ];
        yield 'log-outcome: second draft' => [
            ['log-outcome', 'x.json', 'y.json', '--by', 'agent', '--commit', 'abc'],
            'log-outcome does not take the argument "y.json".',
        ];
        yield 'log-outcome: draft as option and as argument' => [
            ['log-outcome', '--draft', 'x.json', 'y.json', '--by', 'agent', '--commit', 'abc'],
            'log-outcome takes one draft, but got --draft x.json and the argument "y.json".',
        ];
        yield 'log-outcome: short name without a similar option' => [
            ['log-outcome', '--to', 'x.json'],
            "Unknown option --to for log-outcome. Run 'agent-recall-compiler log-outcome --help'",
        ];
        yield 'review: option that only blindspots uses' => [
            ['review', 'code', 'DEMO-1', '--contract-revision', 'abc'],
            'Unknown option --contract-revision for review code.',
        ];
        yield 'prompt: misspelled option' => [
            ['prompt', 'future-work', '--scop', 'task'],
            'Unknown option --scop for prompt future-work. Did you mean --scope?',
        ];
        foreach (['prompt explore', 'prompt next-step', 'prompt guidance-gaps', 'review first-draft'] as $command) {
            yield $command . ': option' => [[...explode(' ', $command), '--fokus', 'x'], 'Unknown option --fokus for ' . $command . '.'];
            yield $command . ': argument' => [[...explode(' ', $command), 'DEMO-1'], $command . ' does not take the argument "DEMO-1".'];
        }
        yield 'prompt: unknown name' => [['prompt', 'future'], 'Unknown prompt: future. Expected approval-queue, explore, future-work, guidance-gaps or next-step.'];
        yield 'prompt: missing name' => [['prompt'], 'Unknown prompt: <missing>. Expected approval-queue,'];
        yield 'review: misspelled option' => [
            ['review', 'blindspots', 'DEMO-1', '--fokus', 'rollback'],
            'Unknown option --fokus for review blindspots. Did you mean --focus?',
        ];
        yield 'review: option without a value' => [['review', 'code', 'DEMO-1', '--output-dir'], 'Option --output-dir requires a value.'];
        yield 'review: second task' => [['review', 'code', 'DEMO-1', 'DEMO-2'], 'review code does not take the argument "DEMO-2".'];
    }

    /** @param list<string> $arguments */
    #[DataProvider('inlineOptionsNextToABrief')]
    public function testInlineTaskOptionsNextToABriefAreRefused(array $arguments, string $message): void
    {
        file_put_contents($this->root . '/brief.json', '{"schema_version":"1.0","id":"DEMO-1","description":"Greet","files":["src/Greeter.php"]}');

        [$exit, $stdout, $stderr] = $this->recall(['compile', '--task-brief', 'brief.json', ...$arguments]);

        self::assertSame(1, $exit, $stdout);
        self::assertSame('Error: ' . $message . "\n", $stderr);
        self::assertDirectoryDoesNotExist($this->root . '/.agent-loop');
    }

    /** @return iterable<string, array{list<string>, string}> */
    public static function inlineOptionsNextToABrief(): iterable
    {
        yield 'description' => [['--description', 'Wave'], 'compile takes the task from --task-brief and does not use --description. Put it into the brief.'];
        yield 'file' => [['--file', 'src/Other.php'], 'compile takes the task from --task-brief and does not use --file. Put it into the brief.'];
        yield 'tag' => [['--tag', 'ui'], 'compile takes the task from --task-brief and does not use --tag. Put it into the brief.'];
        yield 'another task' => [['--task', 'DEMO-2'], 'compile got --task DEMO-2, but the task of --task-brief is DEMO-1.'];
    }

    public function testTaskThatNamesTheTaskOfTheBriefIsAccepted(): void
    {
        file_put_contents($this->root . '/brief.json', '{"schema_version":"1.0","id":"DEMO-1","description":"Greet","files":["src/Greeter.php"]}');

        [$exit, , $stderr] = $this->recall(['compile', '--task', 'DEMO-1', '--task-brief', 'brief.json']);

        self::assertSame(0, $exit, $stderr);
        self::assertFileExists($this->root . '/.agent-loop/recall/DEMO-1/system.md');
    }

    /**
     * @param list<string> $arguments
     */
    #[DataProvider('helpRequests')]
    public function testHelpNamesTheOptionsOfTheCommand(array $arguments, string $expected, string $notExpected): void
    {
        [$exit, $stdout, $stderr] = $this->recall($arguments);

        self::assertSame(0, $exit, $stderr);
        self::assertSame('', $stderr);
        self::assertStringContainsString($expected, $stdout);
        self::assertStringNotContainsString($notExpected, $stdout);
        self::assertDirectoryDoesNotExist($this->root . '/.agent-loop');
    }

    /** @return iterable<string, array{list<string>, string, string}> */
    public static function helpRequests(): iterable
    {
        yield 'compile --help' => [['compile', '--help'], '--task-brief PATH', '--draft PATH'];
        yield 'compile -h' => [['compile', '-h'], '--task-brief PATH', '--draft PATH'];
        yield 'compile --help with the root a host appends' => [['compile', '--help', '--root', 'learning'], '--task-brief PATH', '--draft PATH'];
        yield 'compile with --help last' => [['compile', '--task', 'DEMO-1', '--help'], '--task-brief PATH', '--draft PATH'];
        yield 'log-outcome --help' => [['log-outcome', '--help'], '--draft PATH', '--task-brief PATH'];
        yield 'prompt --help' => [['prompt', '--help'], 'prompt next-step', '--draft PATH'];
        yield 'prompt explore --help' => [['prompt', 'explore', '--help'], 'prompt next-step', '--draft PATH'];
        yield 'review blindspots --help with the options a host appends' => [
            ['review', 'blindspots', '--help', '--language', 'en', '--tone', 'measured'],
            'review blindspots <task-id>',
            '--draft PATH',
        ];
    }

    public function testHelpListsTheOptionsOfEveryCommand(): void
    {
        [$exit, $stdout, $stderr] = $this->recall(['help']);

        self::assertSame(0, $exit, $stderr);
        foreach (['--task-brief PATH', '--draft PATH', 'prompt next-step', 'review blindspots <task-id>', '--focus TEXT', '--contract-revision N'] as $expected) {
            self::assertStringContainsString($expected, $stdout);
        }
    }

    public function testMissingValueAtTheEndDoesNotBlameAnOptionThatWasNotWritten(): void
    {
        [$exit, , $stderr] = $this->recall(['compile', '--task', 'DEMO-1', '--file']);

        self::assertSame(1, $exit);
        self::assertSame("Error: Option --file requires a value.\n", $stderr);
    }

    #[DataProvider('projectLayouts')]
    public function testEveryCommandFindsTheConfiguredLearningRoot(string $learningRoot, string $root): void
    {
        $this->guidance($learningRoot);
        $rootOption = $root === '' ? [] : ['--root', $root];

        [$exit, $stdout, $stderr] = $this->recall(['compile', '--task', 'DEMO-1', '--description', 'Greet', '--file', 'src/Greeter.php', ...$rootOption]);

        // The rule names tools/check.php, which exists in the project and not in the learning root.
        self::assertSame(0, $exit, $stderr);
        self::assertStringContainsString('selected guidance: 1', $stdout);
        /** @var array{facts: list<array{id: string, source_ref: string}>} $facts */
        $facts = json_decode((string) file_get_contents($this->root . '/.agent-loop/recall/DEMO-1/facts.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('composer.json', array_column($facts['facts'], 'source_ref', 'id')['project.capabilities'] ?? null);

        foreach (['blindspots', 'code'] as $command) {
            [$exit, $stdout, $stderr] = $this->recall(['review', $command, 'DEMO-1', ...$rootOption]);
            self::assertSame(0, $exit, $stdout . $stderr);
            [$exit, $stdout, $stderr] = $this->recall(['review', $command, 'DEMO-1', '--output-dir', '.agent-loop/recall/DEMO-1', ...$rootOption]);
            self::assertSame(0, $exit, $stdout . $stderr);
        }
        self::assertFileExists($this->root . '/.agent-loop/recall/DEMO-1/reviews/DEMO-1.blindspots.md');
        self::assertFileExists($this->root . '/.agent-loop/recall/DEMO-1/reviews/DEMO-1.code.prompt.md');
        self::assertDirectoryDoesNotExist($this->root . '/' . $learningRoot . '/.agent-loop');
        self::assertDirectoryDoesNotExist($this->root . '/' . $learningRoot . '/.agent-recall');

        [$exit, , $stderr] = $this->recall(['log-outcome', '--draft', '.agent-loop/recall/DEMO-1/recall-log.draft.json', '--by', 'agent', '--commit', 'working-tree', ...$rootOption]);
        self::assertSame(0, $exit, $stderr);
        self::assertFileExists($this->root . '/' . $learningRoot . '/history/recall-selections.jsonl');
    }

    /** @return iterable<string, array{string, string}> */
    public static function projectLayouts(): iterable
    {
        foreach (['.agent-loop/learning', 'infra/doc/agent-learning'] as $learningRoot) {
            yield $learningRoot . ' without --root' => [$learningRoot, ''];
            yield $learningRoot . ' with the project as --root' => [$learningRoot, '.'];
            yield $learningRoot . ' with the learning root as --root' => [$learningRoot, $learningRoot];
        }
    }

    public function testReviewReadsOutputBelowTheLearningRootThatItNames(): void
    {
        $this->guidance('.agent-loop/learning');
        [$exit, , $stderr] = $this->recall([
            'compile', '--task', 'DEMO-1', '--description', 'Greet', '--file', 'src/Greeter.php', '--output-dir', '.agent-loop/learning/recall/DEMO-1',
        ]);
        self::assertSame(0, $exit, $stderr);

        [$exit, $stdout, $stderr] = $this->recall(['review', 'blindspots', 'DEMO-1', '--root', '.agent-loop/learning', '--output-dir', 'recall/DEMO-1']);

        self::assertSame(0, $exit, $stdout . $stderr);
        self::assertFileExists($this->root . '/.agent-loop/learning/recall/DEMO-1/reviews/DEMO-1.blindspots.md');
        self::assertDirectoryDoesNotExist($this->root . '/recall');
    }

    public function testReviewRefusesARootThatDoesNotExist(): void
    {
        [$exit, , $stderr] = $this->recall(['review', 'code', 'DEMO-1', '--root', 'none']);

        self::assertSame(1, $exit);
        self::assertSame("[ERROR] Option --root names no directory: none\n", $stderr);
        self::assertDirectoryDoesNotExist($this->root . '/none');
    }

    public function testAHostThatNamesItsWorkspaceIsNotRedirectedByRoot(): void
    {
        $this->guidance('infra/doc/agent-learning');
        [$exit, , $stderr] = $this->recall(['compile', '--task', 'DEMO-1', '--description', 'Greet', '--file', 'src/Greeter.php']);
        self::assertSame(0, $exit, $stderr);

        foreach ([$this->root, $this->root . '/infra/doc/agent-learning', $this->root . '/none'] as $root) {
            ob_start();
            try {
                $exit = (new ReviewCli($this->root))->run([
                    'agent-recall-compiler review', 'blindspots', 'DEMO-1', '--root', $root, '--output-dir', $this->root . '/.agent-loop/recall/DEMO-1',
                ]);
            } finally {
                $stdout = (string) ob_get_clean();
            }
            self::assertSame(0, $exit, $stdout);
        }
    }

    public function testCompileSaysThatTheLearningRootDoesNotExist(): void
    {
        $this->guidance('.agent-loop/learning');

        [$exit, $stdout, $stderr] = $this->recall(['compile', '--root', '.agent-loop/learnign', '--task', 'DEMO-1', '--description', 'Greet', '--file', 'src/Greeter.php']);

        self::assertSame(0, $exit, $stderr);
        self::assertStringContainsString("- no guidance was read: the learning root .agent-loop/learnign does not exist\n", $stdout);
        self::assertStringNotContainsString('no guidance and no operating prompt applies', $stdout);

        [, $stdout] = $this->recall(['compile', '--task', 'DEMO-1', '--description', 'Greet', '--file', 'src/Greeter.php']);
        self::assertStringNotContainsString('does not exist', $stdout);
    }

    public function testADraftWithNothingToLogLeavesNoHistoryDirectory(): void
    {
        [$exit, , $stderr] = $this->recall(['compile', '--task', 'DEMO-1', '--description', 'Greet', '--file', 'src/Greeter.php']);
        self::assertSame(0, $exit, $stderr);

        [$exit, $stdout, $stderr] = $this->recall(['log-outcome', '--root', '.', '--draft', '.agent-loop/recall/DEMO-1/recall-log.draft.json', '--by', 'agent', '--commit', 'working-tree']);

        self::assertSame(0, $exit, $stderr);
        self::assertStringStartsWith('Nothing to log', $stdout);
        // A directory with `history/` counts as a learning root and would hide the real one.
        self::assertDirectoryDoesNotExist($this->root . '/history');
    }

    public function testKanbanContextMayBeInlineJson(): void
    {
        [$exit, , $stderr] = $this->recall([
            'compile', '--task', 'DEMO-1', '--description', 'Greet', '--file', 'src/Greeter.php',
            '--kanban-context', '{"schema_version":"1.0","task_id":"DEMO-1","source":{"path":"TODO.md","revision":"1"},"card":{"title":"Greet"}}',
        ]);

        self::assertSame(0, $exit, $stderr);
        self::assertSame('TODO.md', $this->sources('/.agent-loop/recall/DEMO-1')['kanban.DEMO-1'] ?? null);
    }

    public function testMissingKanbanContextIsNamedWithoutAPhpWarning(): void
    {
        [$exit, $stdout, $stderr] = $this->recall(['compile', '--task', 'DEMO-1', '--description', 'Greet', '--kanban-context', 'none.json']);

        self::assertSame(1, $exit);
        self::assertSame("Error: cannot read kanban context: none.json\n", $stderr . $stdout);
    }

    public function testApprovalQueueReadsTheMemoryOfAProjectWithAConfiguredLearningRoot(): void
    {
        $this->guidance('infra/doc/agent-learning');
        mkdir($this->root . '/infra/doc/agent-learning/proposals/candidate');
        file_put_contents($this->root . '/infra/doc/agent-learning/proposals/candidate/proposal.2026-06-17.002.json', '{"id":"proposal.2026-06-17.002","target":"Greeting"}');
        file_put_contents($this->root . '/MEMORY.md', "| Greeting | say hello | src |\n");

        [$exit, $stdout, $stderr] = $this->recall(['prompt', 'approval-queue', '--root', '.']);
        self::assertSame(0, $exit, $stderr);
        self::assertStringContainsString('already in its target: YES', $stdout);

        [$exit, $stdout, $stderr] = $this->recall(['prompt', 'approval-queue', '--root', 'typo']);
        self::assertSame(1, $exit, $stdout);
        self::assertStringContainsString('learning root does not exist: typo', $stderr);
    }

    /** A learning root is the nearest one that exists or is configured, whatever it holds. */
    #[DataProvider('innerLearningRoots')]
    public function testTheNearestLearningRootIsRead(string $configured, string $directory, string $expected): void
    {
        $this->guidance('.agent-loop/learning');
        mkdir($this->root . '/inner/' . ($directory === '' ? 'src' : $directory), 0o775, true);
        if ($configured !== '') {
            if (!is_dir($this->root . '/inner/.agent-loop')) {
                mkdir($this->root . '/inner/.agent-loop');
            }
            file_put_contents($this->root . '/inner/.agent-loop/init.json', json_encode(['paths' => ['learning_root' => $configured]], JSON_THROW_ON_ERROR));
        }

        foreach ([[], ['--root', '.']] as $rootOption) {
            [$exit, $stdout, $stderr] = $this->recall(['compile', '--task', 'DEMO-1', '--description', 'Greet', '--file', 'src/Greeter.php', ...$rootOption], '/inner');

            self::assertSame(0, $exit, $stderr);
            self::assertStringContainsString($expected, $stdout);
        }
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function innerLearningRoots(): iterable
    {
        yield 'empty' => ['', '.agent-loop/learning', "selected guidance: 0, selected constraints: 0)\n- learning root: .agent-loop/learning\n"];
        yield 'only constraints' => ['', '.agent-loop/learning/constraints/active', "selected guidance: 0, selected constraints: 0)\n- learning root: .agent-loop/learning\n"];
        yield 'configured, only constraints' => ['rules', 'rules/constraints/active', "selected guidance: 0, selected constraints: 0)\n- learning root: rules\n"];
        yield 'configured, missing' => ['rules', '', '- no guidance was read: the learning root rules does not exist'];
    }

    public function testAProjectWithoutALearningRootReadsTheOneAboveIt(): void
    {
        $this->guidance('.agent-loop/learning');
        mkdir($this->root . '/inner');

        [$exit, $stdout, $stderr] = $this->recall(['compile', '--task', 'DEMO-1', '--description', 'Greet', '--file', 'src/Greeter.php'], '/inner');

        self::assertSame(0, $exit, $stderr);
        self::assertStringContainsString('selected guidance: 1', $stdout);
        self::assertStringContainsString('- learning root: ' . $this->root . "/.agent-loop/learning\n", $stdout);
        self::assertSame('composer.json', $this->sources('/inner/.agent-loop/recall/DEMO-1')['project.capabilities'] ?? null);
    }

    #[DataProvider('outsideLearningRoots')]
    public function testALearningRootOutsideTheProjectBelongsToTheProjectThatUsesIt(bool $linked, string $root): void
    {
        $this->guidance('shared');
        mkdir($this->root . '/app/tools', 0o775, true);
        mkdir($this->root . '/app/.agent-loop');
        rename($this->root . '/tools/check.php', $this->root . '/app/tools/check.php');
        rename($this->root . '/composer.json', $this->root . '/app/composer.json');
        unlink($this->root . '/.agent-loop/init.json');
        if ($linked) {
            symlink($this->root . '/shared', $this->root . '/app/.agent-loop/learning');
        } else {
            file_put_contents($this->root . '/app/.agent-loop/init.json', '{"paths":{"learning_root":"../shared"}}');
        }

        [$exit, $stdout, $stderr] = $this->recall([
            'compile', '--task', 'DEMO-1', '--description', 'Greet', '--file', 'src/Greeter.php', ...($root === '' ? [] : ['--root', $root]),
        ], '/app');

        self::assertSame(0, $exit, $stderr);
        self::assertStringContainsString('selected guidance: 1', $stdout);
        self::assertSame('composer.json', $this->sources('/app/.agent-loop/recall/DEMO-1')['project.capabilities'] ?? null);
    }

    /** @return iterable<string, array{bool, string}> */
    public static function outsideLearningRoots(): iterable
    {
        foreach (['', '.', '../shared'] as $root) {
            yield 'configured, --root ' . $root => [false, $root];
            yield 'linked, --root ' . $root => [true, $root];
        }
        yield 'linked, --root .agent-loop/learning' => [true, '.agent-loop/learning'];
    }

    /** Two projects may name the same learning root. A named project is that directory, not one above it. */
    #[DataProvider('namedProjects')]
    public function testANamedProjectIsTheProject(string $directory, string $root, string $expected): void
    {
        $this->guidance('learn');
        mkdir($this->root . '/pkg/.agent-loop', 0o775, true);
        mkdir($this->root . '/linked/.agent-loop', 0o775, true);
        file_put_contents($this->root . '/pkg/.agent-loop/init.json', '{"paths":{"learning_root":"../learn"}}');
        symlink($this->root . '/learn', $this->root . '/linked/.agent-loop/learning');
        file_put_contents($this->root . '/MEMORY.md', "- memory of outer\n");
        foreach (['pkg', 'linked'] as $project) {
            mkdir($this->root . '/' . $project . '/tools');
            file_put_contents($this->root . '/' . $project . '/tools/check.php', "<?php\n");
            file_put_contents($this->root . '/' . $project . '/MEMORY.md', '- memory of ' . $project . "\n");
        }

        $output = $this->root . '/out';
        [$exit, , $stderr] = $this->recall([
            'compile', '--task', 'DEMO-1', '--description', 'Greet', '--file', 'src/Greeter.php', '--output-dir', $output,
            '--root', str_replace('{root}', $this->root, $root),
        ], $directory);

        self::assertSame(0, $exit, $stderr);
        self::assertStringContainsString('memory of ' . $expected, (string) file_get_contents($output . '/system.md'));
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function namedProjects(): iterable
    {
        yield 'inner project from outside' => ['', 'pkg', 'pkg'];
        yield 'inner project by its absolute path' => ['/pkg', '{root}/pkg', 'pkg'];
        yield 'inner project from inside' => ['/pkg', '.', 'pkg'];
        yield 'outer project from inside the inner one' => ['/pkg', '..', 'outer'];
        yield 'shared learning root from the inner project' => ['/pkg', '../learn', 'pkg'];
        yield 'shared learning root from the outer project' => ['', 'learn', 'outer'];
        yield 'project with a linked learning root' => ['', 'linked', 'linked'];
        yield 'linked learning root' => ['', 'linked/.agent-loop/learning', 'linked'];
        yield 'linked learning root from its directory' => ['/linked/.agent-loop', 'learning', 'linked'];
    }

    public function testALearningRootThatIsAlsoAProjectIsReadItself(): void
    {
        $this->guidance('org');
        mkdir($this->root . '/org/.agent-loop/learning/findings', 0o775, true);
        mkdir($this->root . '/org/tools');
        file_put_contents($this->root . '/org/tools/check.php', "<?php\n");

        [$exit, $stdout, $stderr] = $this->recall(['compile', '--task', 'DEMO-1', '--description', 'Greet', '--file', 'src/Greeter.php', '--root', 'org']);

        self::assertSame(0, $exit, $stderr);
        self::assertStringContainsString('selected guidance: 1', $stdout);
        self::assertStringContainsString("- learning root: org\n", $stdout);
    }

    public function testAProjectMayHaveTemplatesOrAHistory(): void
    {
        $this->guidance('.agent-loop/learning');
        mkdir($this->root . '/templates');
        mkdir($this->root . '/history');

        [$exit, $stdout, $stderr] = $this->recall(['compile', '--task', 'DEMO-1', '--description', 'Greet', '--file', 'src/Greeter.php', '--root', '.']);

        self::assertSame(0, $exit, $stderr);
        self::assertStringContainsString('selected guidance: 1', $stdout);
        self::assertStringContainsString("- learning root: .agent-loop/learning\n", $stdout);
    }

    public function testAConfiguredLearningRootCountsMoreThanAProposalsDirectoryOfTheProject(): void
    {
        $this->guidance('rules');
        mkdir($this->root . '/proposals');

        foreach ([[], ['--root', '.'], ['--root', $this->root]] as $rootOption) {
            [$exit, $stdout, $stderr] = $this->recall(['compile', '--task', 'DEMO-1', '--description', 'Greet', '--file', 'src/Greeter.php', ...$rootOption]);

            self::assertSame(0, $exit, $stderr);
            self::assertStringContainsString("selected guidance: 1, selected constraints: 0)\n- learning root: rules\n", $stdout);
        }
    }

    public function testAMalformedInitJsonIsNotReplacedByTheRulesOfAnotherProject(): void
    {
        $this->guidance('.agent-loop/learning');
        mkdir($this->root . '/pkg/.agent-loop', 0o775, true);
        file_put_contents($this->root . '/pkg/.agent-loop/init.json', '{"paths":{"learning_root":"rules",}}');

        foreach ([[], ['--root', '.']] as $rootOption) {
            [$exit, , $stderr] = $this->recall(['compile', '--task', 'DEMO-1', '--description', 'Greet', '--file', 'src/Greeter.php', ...$rootOption], '/pkg');

            self::assertSame(1, $exit);
            self::assertStringContainsString('is not a readable JSON object: ' . $this->root . '/pkg/.agent-loop/init.json', $stderr);
        }
    }

    /** README recommends the same `--root` for every command. */
    #[DataProvider('unclaimedLearningRoots')]
    public function testReviewFindsTheOutputForALearningRootThatNoProjectNames(string $config): void
    {
        $this->guidance('infra/learning');
        unlink($this->root . '/.agent-loop/init.json');
        file_put_contents($this->root . '/infra/learning/config.json', $config);
        mkdir($this->root . '/infra/learning/tools');
        copy($this->root . '/tools/check.php', $this->root . '/infra/learning/tools/check.php');
        [$exit, , $stderr] = $this->recall(['compile', '--task', 'DEMO-1', '--description', 'Greet', '--file', 'src/Greeter.php', '--root', 'infra/learning']);
        self::assertSame(0, $exit, $stderr);

        foreach (['blindspots', 'code'] as $command) {
            foreach ([[], ['--output-dir', '.agent-loop/recall/DEMO-1'], ['--output-dir', $this->root . '/.agent-loop/recall/DEMO-1']] as $output) {
                [$exit, $stdout, $stderr] = $this->recall(['review', $command, 'DEMO-1', '--root', 'infra/learning', ...$output]);
                self::assertSame(0, $exit, $stdout . $stderr);
            }
        }
        self::assertFileExists($this->root . '/.agent-loop/recall/DEMO-1/reviews/DEMO-1.blindspots.md');
        self::assertDirectoryDoesNotExist($this->root . '/infra/learning/.agent-recall');
    }

    /** @return iterable<string, array{string}> */
    public static function unclaimedLearningRoots(): iterable
    {
        yield 'with project_root' => ['{"schema_version":"1.0","project_root":"../.."}'];
        yield 'without project_root' => ['{"schema_version":"1.0"}'];
    }

    public function testReviewReadsTheSharedOutputDirectoryOnlyForItsTask(): void
    {
        $this->guidance('infra/learning');
        unlink($this->root . '/.agent-loop/init.json');
        mkdir($this->root . '/infra/learning/tools');
        copy($this->root . '/tools/check.php', $this->root . '/infra/learning/tools/check.php');
        [$exit, , $stderr] = $this->recall([
            'compile', '--task', 'DEMO-1', '--description', 'Greet', '--file', 'src/Greeter.php', '--root', 'infra/learning', '--output-dir', '.agent-recall/current',
        ]);
        self::assertSame(0, $exit, $stderr);

        [$exit, $stdout, $stderr] = $this->recall(['review', 'blindspots', 'DEMO-1', '--root', 'infra/learning']);
        self::assertSame(0, $exit, $stdout . $stderr);
        self::assertFileExists($this->root . '/.agent-recall/current/reviews/DEMO-1.blindspots.md');

        $this->recall(['review', 'blindspots', 'DEMO-2', '--root', 'infra/learning']);
        self::assertFileDoesNotExist($this->root . '/.agent-recall/current/reviews/DEMO-2.blindspots.md');
    }

    public function testReviewRefusesTheOutputOfAnotherTask(): void
    {
        $this->guidance('.agent-loop/learning');
        $compile = ['compile', '--description', 'Greet', '--file', 'src/Greeter.php'];
        [$exit, , $stderr] = $this->recall([...$compile, '--task', 'DEMO-1', '--output-dir', '.agent-recall/current']);
        self::assertSame(0, $exit, $stderr);

        foreach (['blindspots', 'code'] as $command) {
            foreach ([[], ['--root', '.'], ['--output-dir', '.agent-recall/current'], ['--output-dir', $this->root . '/.agent-recall/current']] as $options) {
                [$exit, $stdout, $stderr] = $this->recall(['review', $command, 'DEMO-2', ...$options]);
                self::assertSame(1, $exit, $stdout);
                self::assertSame('', $stdout);
                self::assertSame(
                    '[ERROR] The compiled output in ' . $this->root . '/.agent-recall/current is for task DEMO-1, not for DEMO-2.'
                    . " Run compile for DEMO-2, or name the directory of its output with --output-dir.\n",
                    $stderr,
                );
            }
        }
        self::assertDirectoryDoesNotExist($this->root . '/.agent-recall/current/reviews');
    }

    public function testReviewLooksForItsTaskBelowTheLearningRootToo(): void
    {
        $this->guidance('.agent-loop/learning');
        foreach (['DEMO-1' => '.agent-recall/current', 'DEMO-2' => '.agent-loop/learning/.agent-recall/current'] as $task => $directory) {
            [$exit, , $stderr] = $this->recall(['compile', '--task', $task, '--description', 'Greet', '--file', 'src/Greeter.php', '--output-dir', $directory]);
            self::assertSame(0, $exit, $stderr);
        }

        [$exit, $stdout, $stderr] = $this->recall(['review', 'blindspots', 'DEMO-2', '--root', '.']);

        self::assertSame(0, $exit, $stdout . $stderr);
        self::assertFileExists($this->root . '/.agent-loop/learning/.agent-recall/current/reviews/DEMO-2.blindspots.md');
    }

    public function testThePrintedLogCommandAcceptsPathsThatStartWithDashes(): void
    {
        $this->guidance('--rules');
        [$exit, $stdout, $stderr] = $this->recall(['compile', '--task', 'DEMO-1', '--description', 'Greet', '--file', 'src/Greeter.php', '--root=--rules', '--output-dir=--out']);
        self::assertSame(0, $exit, $stderr);
        self::assertStringContainsString(' log-outcome --root=--rules --draft=--out/recall-log.draft.json --by <actor>', $stdout);

        [, , $stderr] = $this->recall(['log-outcome', '--root=--rules', '--draft=--out/recall-log.draft.json', '--by', 'agent', '--commit', 'working-tree']);

        self::assertStringNotContainsString('requires a value', $stderr);
        self::assertStringNotContainsString('Unknown option', $stderr);
    }

    public function testConfiguredProjectRootIsUsedWithoutLookingForAProject(): void
    {
        $this->guidance('rules');
        file_put_contents($this->root . '/rules/config.json', '{"schema_version":"1.0","project_root":".."}');
        mkdir($this->root . '/cwd/.agent-loop', 0o775, true);
        file_put_contents($this->root . '/cwd/.agent-loop/init.json', '{broken');

        [$exit, $stdout, $stderr] = $this->recall(['compile', '--task', 'DEMO-1', '--description', 'Greet', '--file', 'src/Greeter.php', '--root', '../rules'], '/cwd');

        self::assertSame(0, $exit, $stderr);
        self::assertStringContainsString('selected guidance: 1', $stdout);
    }

    public function testAListIsNotAProposal(): void
    {
        $this->guidance('.agent-loop/learning');
        foreach (['approved', 'applied', 'retired'] as $status) {
            $file = $this->root . '/.agent-loop/learning/proposals/' . $status . '/list.json';
            if (!is_dir(dirname($file))) {
                mkdir(dirname($file));
            }
            file_put_contents($file, ' [{"id":"retired.rule"}]');

            [$exit, , $stderr] = $this->recall(['compile', '--task', 'DEMO-1', '--description', 'Greet', '--file', 'src/Greeter.php']);

            self::assertSame(1, $exit);
            self::assertSame('Error: guidance is not a readable JSON object: ' . $file . "\n", $stderr);
            unlink($file);
        }
    }

    public function testReviewPrefersTheOutputOfTheProjectToOldOutputBelowTheLearningRoot(): void
    {
        $this->guidance('.agent-loop/learning');
        foreach (['.agent-loop/learning/.agent-recall/current', '.agent-recall/current'] as $directory) {
            [$exit, , $stderr] = $this->recall(['compile', '--task', 'DEMO-1', '--description', 'Greet', '--file', 'src/Greeter.php', '--output-dir', $directory]);
            self::assertSame(0, $exit, $stderr);
        }

        foreach ([[], ['--output-dir', '.agent-recall/current']] as $output) {
            [$exit, $stdout, $stderr] = $this->recall(['review', 'blindspots', 'DEMO-1', '--root', '.', ...$output]);
            self::assertSame(0, $exit, $stdout . $stderr);
        }
        self::assertFileExists($this->root . '/.agent-recall/current/reviews/DEMO-1.blindspots.md');
        self::assertDirectoryDoesNotExist($this->root . '/.agent-loop/learning/.agent-recall/current/reviews');
    }

    /** @param list<string> $output */
    #[DataProvider('outputsBelowTheLearningRoot')]
    public function testReviewStillFindsOutputBelowTheLearningRoot(string $directory, string $root, array $output): void
    {
        $this->guidance('.agent-loop/learning');
        [$exit, , $stderr] = $this->recall([
            'compile', '--task', 'DEMO-1', '--description', 'Greet', '--file', 'src/Greeter.php', '--output-dir', '.agent-loop/learning/' . $directory,
        ]);
        self::assertSame(0, $exit, $stderr);
        $before = scandir($this->root);

        [$exit, $stdout, $stderr] = $this->recall(['review', 'blindspots', 'DEMO-1', '--root', $root, ...$output]);

        self::assertSame(0, $exit, $stdout . $stderr);
        self::assertFileExists($this->root . '/.agent-loop/learning/' . $directory . '/reviews/DEMO-1.blindspots.md');
        self::assertSame($before, scandir($this->root));
    }

    /** @return iterable<string, array{string, string, list<string>}> */
    public static function outputsBelowTheLearningRoot(): iterable
    {
        foreach (['.', '.agent-loop/learning'] as $root) {
            yield 'relative, --root ' . $root => ['recall/DEMO-1', $root, ['--output-dir', 'recall/DEMO-1']];
            yield 'default, --root ' . $root => ['.agent-recall/current', $root, []];
        }
    }

    public function testReviewFindsTheOutputWhenTheProjectRootIsASubPackage(): void
    {
        $this->guidance('.agent-loop/learning');
        mkdir($this->root . '/packages/a/tools', 0o775, true);
        rename($this->root . '/tools/check.php', $this->root . '/packages/a/tools/check.php');
        file_put_contents($this->root . '/.agent-loop/learning/config.json', '{"schema_version":"1.0","project_root":"../../packages/a"}');
        $compile = ['compile', '--task', 'DEMO-1', '--description', 'Greet', '--file', 'src/Greeter.php'];
        [$exit, , $stderr] = $this->recall($compile);
        self::assertSame(0, $exit, $stderr);
        $below = $this->root . '/.agent-loop/learning/recall/DEMO-1';
        [$exit, , $stderr] = $this->recall([...$compile, '--output-dir', $below]);
        self::assertSame(0, $exit, $stderr);

        foreach (['.', '.agent-loop/learning'] as $root) {
            foreach ([[], ['--output-dir', $this->root . '/.agent-loop/recall/DEMO-1'], ['--output-dir', $below]] as $output) {
                [$exit, $stdout, $stderr] = $this->recall(['review', 'blindspots', 'DEMO-1', '--root', $root, ...$output]);
                self::assertSame(0, $exit, $root . ' ' . implode(' ', $output) . "\n" . $stdout . $stderr);
            }
        }
        self::assertDirectoryDoesNotExist($this->root . '/packages/a/.agent-loop');
        self::assertDirectoryDoesNotExist($this->root . '/packages/a/.agent-recall');
    }

    /** @return array<string, string> */
    private function sources(string $output): array
    {
        /** @var array{facts: list<array{id: string, source_ref: string}>} $facts */
        $facts = json_decode((string) file_get_contents($this->root . $output . '/facts.json'), true, 512, JSON_THROW_ON_ERROR);

        return array_column($facts['facts'], 'source_ref', 'id');
    }

    private function guidance(string $learningRoot): void
    {
        mkdir($this->root . '/' . $learningRoot . '/proposals/approved', 0o775, true);
        file_put_contents($this->root . '/' . $learningRoot . '/config.json', '{"schema_version":"1.0"}');
        file_put_contents($this->root . '/' . $learningRoot . '/proposals/approved/proposal.2026-06-17.001.json', json_encode([
            'schema_version' => '1.0',
            'id' => 'proposal.2026-06-17.001',
            'created_at' => '2026-06-17T09:00:00+00:00',
            'action' => 'ADD',
            'target_type' => 'skill',
            'target' => 'skill.greeting',
            'scope' => ['src/'],
            'source_findings' => ['finding.2026-06-17.001'],
            'old' => null,
            'new' => 'Greet by name.',
            'reason' => 'Anonymous greetings confused readers.',
            'boundary' => 'Not for logs.',
            'validation' => ['php tools/check.php'],
            'status' => 'approved',
            'proposed_by' => 'example',
            'approved_by' => 'example',
            'approved_at' => '2026-06-17T10:00:00+00:00',
        ], JSON_THROW_ON_ERROR));
        mkdir($this->root . '/tools');
        file_put_contents($this->root . '/tools/check.php', "<?php\n");
        file_put_contents($this->root . '/composer.json', '{"name":"demo/app","require":{"php":"^8.3"}}');
        if ($learningRoot !== '.agent-loop/learning') {
            mkdir($this->root . '/.agent-loop');
            file_put_contents($this->root . '/.agent-loop/init.json', json_encode(['paths' => ['learning_root' => $learningRoot]], JSON_THROW_ON_ERROR));
        }
    }

    public function testBothOptionFormsCompileTheSameBriefing(): void
    {
        [$exit, , $stderr] = $this->recall(['compile', '--task', 'DEMO-1', '--description', 'Greet', '--file', 'src/Greeter.php', '--output-dir', 'spaced', '--compilation-id', 'compilation.same']);
        self::assertSame(0, $exit, $stderr);
        [$exit, , $stderr] = $this->recall(['compile', '--task=DEMO-1', '--description=Greet', '--file=src/Greeter.php', '--output-dir=joined', '--compilation-id=compilation.same']);
        self::assertSame(0, $exit, $stderr);

        foreach (['recall.bundle.json', 'system.md', 'system.reviewer.md', 'validation-plan.md', 'selection-report.json'] as $artifact) {
            self::assertFileEquals($this->root . '/spaced/' . $artifact, $this->root . '/joined/' . $artifact);
        }
    }

    public function testDescriptionMayStartWithTwoHyphens(): void
    {
        [$exit, , $stderr] = $this->recall(['compile', '--task', 'DEMO-1', '--description=--dry-run=yes is ignored']);

        self::assertSame(0, $exit, $stderr);
        self::assertStringContainsString(
            "## Task Description\n--dry-run=yes is ignored\n",
            (string) file_get_contents($this->root . '/.agent-loop/recall/DEMO-1/system.md'),
        );
    }

    public function testEmbeddedDescriptionMayStartWithTwoHyphens(): void
    {
        $result = (new RecallCompiler())->compile(new CompileRequest(
            learningRoot: $this->root . '/learning',
            taskBrief: null,
            outputDirectory: $this->root . '/recall',
            inlineTask: new InlineCompileTask('DEMO-1', '--dry-run=yes is ignored', []),
        ));

        self::assertStringContainsString("## Task Description\n--dry-run=yes is ignored\n", (string) file_get_contents($result->systemPath()));
    }

    public function testReviewUsesOptionsWrittenWithAnEqualsSign(): void
    {
        [$exit, , $stderr] = $this->recall(['compile', '--task', 'DEMO-1', '--description', 'Greet', '--file', 'src/Greeter.php']);
        self::assertSame(0, $exit, $stderr);

        [$exit, $stdout, $stderr] = $this->recall(['review', 'blindspots', 'DEMO-1', '--output-dir=.agent-loop/recall/DEMO-1', '--focus=rollback after timeout']);

        self::assertSame(0, $exit, $stdout . $stderr);
        self::assertDirectoryDoesNotExist($this->root . '/.agent-recall');
        self::assertStringContainsString(
            '"rollback after timeout"',
            (string) file_get_contents($this->root . '/.agent-loop/recall/DEMO-1/reviews/DEMO-1.blindspots.prompt.md'),
        );
    }

    public function testReviewReadsWhatCompileWroteByDefault(): void
    {
        [$exit, , $stderr] = $this->recall(['compile', '--task', 'DEMO-1', '--description', 'Greet', '--file', 'src/Greeter.php']);
        self::assertSame(0, $exit, $stderr);

        foreach (['blindspots', 'code'] as $command) {
            [$exit, $stdout, $stderr] = $this->recall(['review', $command, 'DEMO-1']);

            self::assertSame(0, $exit, $stdout . $stderr);
            self::assertStringContainsString(' .agent-loop/recall/DEMO-1/reviews/DEMO-1.', $stdout);
        }
        self::assertDirectoryDoesNotExist($this->root . '/.agent-recall');
    }

    public function testReviewKeepsItsFormerDirectoryForATaskCompiledThere(): void
    {
        [$exit, , $stderr] = $this->recall([
            'compile', '--task', 'DEMO-1', '--description', 'Greet', '--file', 'src/Greeter.php', '--output-dir', '.agent-recall/current',
        ]);
        self::assertSame(0, $exit, $stderr);

        [$exit, $stdout, $stderr] = $this->recall(['review', 'blindspots', 'DEMO-1']);

        self::assertSame(0, $exit, $stdout . $stderr);
        self::assertFileExists($this->root . '/.agent-recall/current/reviews/DEMO-1.blindspots.md');
        self::assertDirectoryDoesNotExist($this->root . '/.agent-loop/recall');
    }

    public function testLogOutcomeSaysWhatItRecorded(): void
    {
        $compile = ['compile', '--task', 'DEMO-1', '--description', 'Greet', '--file', 'src/Greeter.php'];
        [$exit, $stdout, $stderr] = $this->recall([...$compile, '--output-dir', 'empty', '--compilation-id', 'compilation.empty']);
        self::assertSame(0, $exit, $stderr);
        self::assertStringEndsWith("- recall-log.draft.json (nothing to log)\n", $stdout);

        [$exit, $stdout, $stderr] = $this->recall(['log-outcome', 'empty/recall-log.draft.json', '--by', 'agent', '--commit', 'working-tree']);

        self::assertSame(0, $exit, $stderr);
        self::assertSame("Nothing to log for compilation.empty: the draft names no guidance and no operating prompt.\n", $stdout);

        [$exit, , $stderr] = $this->recall([
            ...$compile, '--output-dir', 'recipe', '--compilation-id', 'compilation.recipe',
            '--operating-prompt-source', 'bundled', '--operating-prompt', '{"id":"discovery-first","arguments":{}}',
        ]);
        self::assertSame(0, $exit, $stderr);

        [$exit, $stdout, $stderr] = $this->recall(['log-outcome', 'recipe/recall-log.draft.json', '--by', 'agent', '--commit', 'working-tree']);

        self::assertSame(0, $exit, $stderr);
        self::assertSame(
            "Logged outcome successfully: compilation.recipe\n- evaluated guidance: 0, guidance outcomes: 0, operating-prompt outcomes: 1\n",
            $stdout,
        );
    }

    /** agent-loop appends its configured language and tone after the options of the caller. */
    public function testFirstReviewLanguageAndToneWin(): void
    {
        [$exit, , $stderr] = $this->recall(['compile', '--task', 'DEMO-1', '--description', 'Greet', '--file', 'src/Greeter.php']);
        self::assertSame(0, $exit, $stderr);

        [$exit, $stdout, $stderr] = $this->recall([
            'review', 'blindspots', 'DEMO-1', '--output-dir', '.agent-loop/recall/DEMO-1',
            '--language=de', '--tone=direct', '--language', 'en', '--tone', 'measured',
        ]);

        self::assertSame(0, $exit, $stdout . $stderr);
        $prompt = (string) file_get_contents($this->root . '/.agent-loop/recall/DEMO-1/reviews/DEMO-1.blindspots.prompt.md');
        self::assertStringContainsString('Write the final review in language de.', $prompt);
        self::assertStringNotContainsString('Write the final review in language en.', $prompt);
    }

    /**
     * @param list<string> $arguments
     * @return array{int, string, string}
     */
    private function recall(array $arguments, string $directory = ''): array
    {
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__) . '/bin/agent-recall-compiler', ...$arguments],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->root . $directory,
        );
        self::assertIsResource($process);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $stdout, $stderr];
    }
}
