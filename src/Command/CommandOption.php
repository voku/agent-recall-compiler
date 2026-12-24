<?php

declare(strict_types=1);

namespace voku\AgentRecallCompiler\Command;

/** One option of a command. The parser accepts exactly the declared options and the help text lists them. */
final readonly class CommandOption
{
    public function __construct(
        public string $name,
        public string $placeholder,
        public string $description,
        public bool $repeatable = false,
    ) {}
}
