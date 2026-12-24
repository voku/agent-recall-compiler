<?php

declare(strict_types=1);

namespace voku\AgentRecallCompiler;

use InvalidArgumentException;
use RuntimeException;
use Throwable;
use voku\AgentRecallCompiler\Command\CommandOption;
use voku\AgentRecallCompiler\Command\CompileCommand;
use voku\AgentRecallCompiler\Command\LogOutcomeCommand;
use voku\AgentRecallCompiler\Command\OptionParser;
use voku\AgentRecallCompiler\Reflection\ApprovalQueuePromptBuilder;
use voku\AgentRecallCompiler\Reflection\ExplorePromptBuilder;
use voku\AgentRecallCompiler\Reflection\FutureWorkPromptBuilder;
use voku\AgentRecallCompiler\Reflection\FutureWorkScope;
use voku\AgentRecallCompiler\Reflection\GuidanceGapPromptBuilder;
use voku\AgentRecallCompiler\Reflection\NextStepPromptBuilder;
use voku\AgentRecallCompiler\Review\ReviewCli;

final class Cli
{
    /**
     * @param list<string> $argv
     */
    public function run(array $argv): int
    {
        $tokens = $argv;
        array_shift($tokens);
        $command = array_shift($tokens) ?? 'help';

        if (in_array($command, ['compile', 'log-outcome', 'prompt'], true) && OptionParser::asksForHelp($tokens)) {
            fwrite(STDOUT, "Usage: agent-recall-compiler " . $this->commandHelp($command));

            return 0;
        }

        try {
            return match ($command) {
                'compile' => (new CompileCommand())->run($this->compileTokensWithDefaultPaths($tokens)),
                'log-outcome' => (new LogOutcomeCommand())->run($tokens),
                'prompt' => $this->promptCommand($tokens),
                'review' => $this->reviewCommand($tokens),
                'help', '--help', '-h' => $this->helpCommand(),
                default => $this->unknownCommand($command),
            };
        } catch (RecallCompilationBlockedException $e) {
            fwrite(STDERR, "BLOCKED: " . $e->getMessage() . "\n");
            fwrite(STDERR, "Resolve the conflict in the approved guidance, then recompile.\n");
            return 1;
        } catch (Throwable $e) {
            fwrite(STDERR, "Error: " . $e->getMessage() . "\n");
            return 1;
        }
    }

    private function helpCommand(): int
    {
        // One write: with several, a reader such as `head` that stops early makes PHP print a broken-pipe notice.
        fwrite(STDOUT, <<<'TXT'
            Usage: agent-recall-compiler <command> [options]

            Commands:
              compile             Compile briefing prompts for a given task.
              log-outcome         Log a session's outcome feedback back into learning history.
              prompt              Render context-light prompt helpers such as future-work reflection.
              review              Generate deterministic blind-spot reports and L2 review prompts.

            Run 'agent-recall-compiler <command> --help' for one command.


            TXT
            . 'Usage: ' . implode("\nUsage: ", array_map($this->commandHelp(...), ['prompt', 'compile', 'log-outcome']))
            . "\n" . ReviewCli::usage());

        return 0;
    }

    private function commandHelp(string $command): string
    {
        $valueForms = "Options take a value as --name VALUE or --name=VALUE.\n";

        return match ($command) {
            'compile' => "compile (--task ID | --task-brief PATH) [options]\n\nOptions:\n"
                . CompileCommand::optionParser()->describeOptions() . $valueForms,
            'log-outcome' => "log-outcome --draft PATH --by ACTOR --commit HASH [--root PATH]\n\nOptions:\n"
                . LogOutcomeCommand::optionParser()->describeOptions() . $valueForms,
            default => "prompt <name>\n\n"
                . "  prompt future-work [--scope project|task]\n  prompt explore\n  prompt next-step\n  prompt guidance-gaps\n"
                . "  prompt approval-queue --root <learning-root> [--memory PATH]\n",
        };
    }

    private function unknownCommand(string $command): int
    {
        fwrite(STDERR, "Unknown command: " . $command . "\n");
        fwrite(STDERR, "Run 'agent-recall-compiler help' to view usage.\n");
        return 1;
    }

    /**
     * @param list<string> $tokens
     * @return list<string>
     */
    private function compileTokensWithDefaultPaths(array $tokens): array
    {
        $cwd = getcwd();
        if ($cwd === false) {
            throw new RuntimeException('Unable to determine current working directory.');
        }
        $cwd = rtrim(str_replace('\\', '/', $cwd), '/');

        // Defaults go first, so an option without a value at the end is not followed by one.
        if ($this->optionValue($tokens, 'root') === null) {
            array_unshift($tokens, '--root', $cwd . '/.agent-loop/learning');
        }

        if ($this->optionValue($tokens, 'output-dir') !== null) {
            return $tokens;
        }

        $taskBrief = $this->optionValue($tokens, 'task-brief');
        $taskId = $taskBrief !== null
            ? (new JsonTaskBriefResolver())->resolveFile($taskBrief)->id
            : $this->optionValue($tokens, 'task');

        if ($taskId === null || trim($taskId) === '') {
            return $tokens;
        }
        if (preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]*\z/', $taskId) !== 1 || str_contains($taskId, '..')) {
            throw new InvalidArgumentException('Task id cannot be used as the default recall output directory: ' . $taskId);
        }

        array_unshift($tokens, '--output-dir', $cwd . '/.agent-loop/recall/' . $taskId);

        return $tokens;
    }

    /** @param list<string> $tokens */
    private function optionValue(array $tokens, string $name): ?string
    {
        $prefix = '--' . $name . '=';
        $count = count($tokens);
        for ($i = 0; $i < $count; ++$i) {
            if (str_starts_with($tokens[$i], $prefix)) {
                $value = substr($tokens[$i], strlen($prefix));
                if ($value === '') {
                    throw new InvalidArgumentException('Option --' . $name . ' requires a value.');
                }

                return $value;
            }
            if ($tokens[$i] !== '--' . $name) {
                continue;
            }
            if ($i + 1 >= $count || str_starts_with($tokens[$i + 1], '--')) {
                throw new InvalidArgumentException('Option --' . $name . ' requires a value.');
            }

            return $tokens[$i + 1];
        }

        return null;
    }

    /** @param list<string> $tokens */
    private function promptCommand(array $tokens): int
    {
        $promptName = array_shift($tokens) ?? '';

        if ($promptName === 'approval-queue') {
            $parsed = (new OptionParser('prompt approval-queue', [
                new CommandOption('root', 'PATH', 'Learning root.'),
                new CommandOption('memory', 'PATH', 'Repository memory file.'),
            ]))->parse($tokens);
            $root = $parsed->stringOption('root')
                ?? throw new InvalidArgumentException('prompt approval-queue requires --root <learning-root>.');
            fwrite(STDOUT, (new ApprovalQueuePromptBuilder())->build(
                (new RecallRootResolver())->resolve($root)->root,
                $parsed->stringOption('memory'),
            ));

            return 0;
        }

        if ($promptName === 'guidance-gaps') {
            (new OptionParser('prompt guidance-gaps', []))->parse($tokens);
            fwrite(STDOUT, (new GuidanceGapPromptBuilder())->build() . "\n");

            return 0;
        }

        if ($promptName === 'explore') {
            (new OptionParser('prompt explore', []))->parse($tokens);
            fwrite(STDOUT, (new ExplorePromptBuilder())->build() . "\n");

            return 0;
        }

        if ($promptName === 'next-step') {
            (new OptionParser('prompt next-step', []))->parse($tokens);
            fwrite(STDOUT, (new NextStepPromptBuilder())->build() . "\n");

            return 0;
        }

        if ($promptName !== 'future-work') {
            throw new InvalidArgumentException(
                'Unknown prompt: ' . ($promptName !== '' ? $promptName : '<missing>')
                . '. Expected approval-queue, explore, future-work, guidance-gaps or next-step.',
            );
        }

        $scope = (new OptionParser('prompt future-work', [
            new CommandOption('scope', 'project|task', 'What the reflection covers (default: project).'),
        ]))->parse($tokens)->stringOption('scope') ?? FutureWorkScope::PROJECT->value;
        fwrite(STDOUT, (new FutureWorkPromptBuilder())->buildFromString($scope) . "\n");

        return 0;
    }

    /** @param list<string> $tokens */
    private function reviewCommand(array $tokens): int
    {
        $workspacePath = getcwd();
        if ($workspacePath === false) {
            throw new RuntimeException('Unable to determine current working directory.');
        }

        return (new ReviewCli($workspacePath, rootNamesWorkspace: true))->run(array_merge(['agent-recall-compiler review'], $tokens));
    }
}
