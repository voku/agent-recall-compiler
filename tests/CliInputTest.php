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
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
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

    public function testReviewRootOnTheCommandLineNamesTheLearningRoot(): void
    {
        $learningRoot = $this->root . '/.agent-loop/learning';
        mkdir($learningRoot . '/history', 0o775, true);
        [$exit, , $stderr] = $this->recall([
            'compile', '--task', 'DEMO-1', '--description', 'Greet', '--file', 'src/Greeter.php', '--output-dir', '.agent-loop/learning/recall/DEMO-1',
        ]);
        self::assertSame(0, $exit, $stderr);

        foreach (['.agent-loop/learning', '.'] as $root) {
            [$exit, $stdout, $stderr] = $this->recall(['review', 'blindspots', 'DEMO-1', '--root', $root, '--output-dir', 'recall/DEMO-1']);
            self::assertSame(0, $exit, $stdout . $stderr);
        }
        self::assertFileExists($learningRoot . '/recall/DEMO-1/reviews/DEMO-1.blindspots.md');
        self::assertDirectoryDoesNotExist($this->root . '/recall');
    }

    public function testAHostThatNamesItsWorkspaceIsNotRedirectedByRoot(): void
    {
        $learningRoot = $this->root . '/infra/learning';
        mkdir($learningRoot . '/history', 0o775, true);
        mkdir($this->root . '/.agent-loop');
        file_put_contents($this->root . '/.agent-loop/init.json', '{"paths":{"learning_root":"infra/learning"}}');
        [$exit, , $stderr] = $this->recall(['compile', '--task', 'DEMO-1', '--description', 'Greet', '--file', 'src/Greeter.php']);
        self::assertSame(0, $exit, $stderr);

        foreach ([$this->root, $learningRoot] as $root) {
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
        self::assertStringEndsWith("- recall-log.draft.json (nothing to log: no guidance and no operating prompt applies)\n", $stdout);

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
    private function recall(array $arguments): array
    {
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__) . '/bin/agent-recall-compiler', ...$arguments],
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
}
