<?php

declare(strict_types=1);

namespace voku\AgentRecallCompiler\Command;

use voku\AgentRecallCompiler\OutcomeLogger;
use voku\AgentRecallCompiler\RecallRootResolver;

final class LogOutcomeCommand
{
    public function __construct(
        private readonly RecallRootResolver $rootResolver = new RecallRootResolver(),
        private readonly OutcomeLogger $outcomeLogger = new OutcomeLogger(),
    ) {}

    public static function optionParser(): OptionParser
    {
        // The draft may also be given as the only argument.
        return new OptionParser('log-outcome', [
            new CommandOption('root', 'PATH', 'Learning root, or the project that has one (default: found from <cwd> upwards).'),
            new CommandOption('draft', 'PATH', 'Outcome draft file path.'),
            new CommandOption('by', 'ACTOR', 'Actor name.'),
            new CommandOption('commit', 'HASH', 'Commit hash or reference, or working-tree.'),
        ], maxArguments: 1);
    }

    /** @param list<string> $tokens */
    public function run(array $tokens): int
    {
        $parsed = self::optionParser()->parse($tokens);
        $root = $this->rootResolver->resolve($parsed->stringOption('root'))->root;

        $draftOption = $parsed->stringOption('draft');
        $draftArgument = $parsed->arguments[0] ?? null;
        if ($draftOption !== null && $draftArgument !== null) {
            throw new \InvalidArgumentException(sprintf(
                'log-outcome takes one draft, but got --draft %s and the argument "%s".',
                $draftOption,
                $draftArgument,
            ));
        }
        $draft = $draftOption ?? $draftArgument;
        if ($draft === null || trim($draft) === '') {
            throw new \InvalidArgumentException('log-outcome requires --draft or draft path argument');
        }

        $actor = $parsed->stringOption('by');
        if ($actor === null || trim($actor) === '') {
            throw new \InvalidArgumentException('log-outcome requires --by actor option');
        }

        $commit = $parsed->stringOption('commit');
        if ($commit === null || trim($commit) === '') {
            throw new \InvalidArgumentException('log-outcome requires --commit option');
        }

        $logged = $this->outcomeLogger->record($root, $draft, $actor, $commit);
        fwrite(\STDOUT, $logged->isEmpty()
            ? sprintf("Nothing to log for %s: the draft names no guidance and no operating prompt.\n", $logged->id)
            : sprintf(
                "Logged outcome successfully: %s\n- evaluated guidance: %d, guidance outcomes: %d, operating-prompt outcomes: %d\n",
                $logged->id,
                $logged->evaluatedGuidance,
                $logged->guidanceOutcomes,
                $logged->operatingPromptOutcomes,
            ));

        return 0;
    }
}
