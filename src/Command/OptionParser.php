<?php

declare(strict_types=1);

namespace voku\AgentRecallCompiler\Command;

use InvalidArgumentException;

/**
 * Parses `--name VALUE` and `--name=VALUE` for one command.
 *
 * Input that is not declared is refused by name. Dropping it would compile or audit something else than the
 * caller asked for and still report success.
 */
final readonly class OptionParser
{
    /** @var array<string, CommandOption> */
    private array $options;

    /** @param list<CommandOption> $options */
    public function __construct(
        private string $command,
        array $options,
        private int $maxArguments = 0,
    ) {
        $this->options = array_column($options, null, 'name');
    }

    /**
     * Whether `--help` or `-h` stands where an option name is expected, not as the value of another option.
     *
     * @param list<string> $tokens
     */
    public static function asksForHelp(array $tokens): bool
    {
        $count = count($tokens);
        for ($i = 0; $i < $count; ++$i) {
            if ($tokens[$i] === '--help' || $tokens[$i] === '-h') {
                return true;
            }
            if (
                str_starts_with($tokens[$i], '--')
                && !str_contains($tokens[$i], '=')
                && !str_starts_with($tokens[$i + 1] ?? '--', '--')
            ) {
                ++$i;
            }
        }

        return false;
    }

    /** @param list<string> $tokens */
    public function parse(array $tokens): ParsedOptions
    {
        $options = [];
        $arguments = [];
        $count = count($tokens);
        for ($i = 0; $i < $count; ++$i) {
            $token = $tokens[$i];
            if (!str_starts_with($token, '--')) {
                if (count($arguments) >= $this->maxArguments) {
                    throw new InvalidArgumentException(sprintf(
                        '%s does not take the argument "%s". %s',
                        $this->command,
                        $token,
                        $this->helpHint(),
                    ));
                }
                $arguments[] = $token;
                continue;
            }

            $parts = explode('=', substr($token, 2), 2);
            $name = $parts[0];
            $option = $this->options[$name] ?? throw new InvalidArgumentException(sprintf(
                'Unknown option --%s for %s. %s',
                $name,
                $this->command,
                $this->suggestion($name) ?? $this->helpHint(),
            ));
            if (!$option->repeatable && isset($options[$name])) {
                throw new InvalidArgumentException(sprintf('Option --%s may be given only once.', $name));
            }

            if (isset($parts[1])) {
                if ($parts[1] === '') {
                    throw new InvalidArgumentException(sprintf('Option --%s requires a value.', $name));
                }
                $options[$name][] = $parts[1];
                continue;
            }

            $value = $tokens[++$i] ?? null;
            if ($value === null || str_starts_with($value, '--')) {
                throw new InvalidArgumentException(
                    sprintf('Option --%s requires a value.', $name)
                    . ($value === null ? '' : sprintf(' Write --%s=VALUE if the value starts with "--".', $name)),
                );
            }
            $options[$name][] = $value;
        }

        return new ParsedOptions($options, $arguments);
    }

    /** One line per option, for the help text. */
    public function describeOptions(): string
    {
        $lines = '';
        foreach ($this->options as $option) {
            $lines .= sprintf(
                "  %-41s %s%s\n",
                '--' . $option->name . ' ' . $option->placeholder,
                $option->description,
                $option->repeatable ? ' Repeatable.' : '',
            );
        }

        return $lines;
    }

    private function suggestion(string $name): ?string
    {
        $closest = null;
        // A short name is within two edits of any other short name.
        $limit = min(2, intdiv(strlen($name), 3));
        foreach (array_keys($this->options) as $candidate) {
            $distance = levenshtein($name, $candidate);
            if ($distance <= $limit) {
                $closest = $candidate;
                $limit = $distance - 1;
            }
        }

        return $closest === null ? null : sprintf('Did you mean --%s?', $closest);
    }

    private function helpHint(): string
    {
        return sprintf("Run 'agent-recall-compiler %s --help' for its options.", $this->command);
    }
}
