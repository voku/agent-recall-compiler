<?php

declare(strict_types=1);

namespace voku\AgentRecallCompiler\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use voku\AgentRecallCompiler\Command\CompileCommand;

/** @internal */
final class CommandTest extends TestCase
{
    public function testOptionParserRejectsBareLongOptions(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Option --task requires a value.');

        CompileCommand::optionParser()->parse(['--task']);
    }

    public function testOptionParserParsesRepeatedValuedOptions(): void
    {
        $parsed = CompileCommand::optionParser()->parse(['--task', 'ABC-123', '--file', 'src/Foo.php', '--file', 'tests/FooTest.php', '--target', 'App\Foo::bar', '--target', 'App\Baz::qux']);

        self::assertSame('ABC-123', $parsed->stringOption('task'));
        self::assertSame(['src/Foo.php', 'tests/FooTest.php'], $parsed->stringOptions('file'));
        self::assertSame(['App\\Foo::bar', 'App\\Baz::qux'], $parsed->stringOptions('target'));
    }
}
