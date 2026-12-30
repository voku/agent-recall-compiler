<?php

declare(strict_types=1);

namespace voku\AgentRecallCompiler\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use voku\AgentRecallCompiler\Review\ReviewCli;
use voku\AgentRecallCompiler\Review\ReviewCoverageClaim;

/**
 * ReviewCli::withCoverageClaims() lets an embedding host pass coverage claims to the `review blindspots` and
 * `review code` commands, which cannot express them as argv (voku/agent-loop#1263).
 */
final class ReviewCliCoverageClaimsTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-recall-review-cli-claims-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/.agent-loop/recall/ABC-123', 0o775, true);
        mkdir($this->root . '/.agent-loop/tasks', 0o775, true);
        mkdir($this->root . '/src', 0o775, true);
        file_put_contents($this->root . '/.agent-loop/recall/ABC-123/meta.json', '{"task_id":"ABC-123","task_files":["src/Foo.php"]}');
        file_put_contents($this->root . '/.agent-loop/recall/ABC-123/system.md', "# Brief\n\n```php\necho 1;\n```\n");
        file_put_contents($this->root . '/.agent-loop/tasks/ABC-123.md', "# ABC-123\n\nAcceptance:\n- returns 1\n");
        file_put_contents($this->root . '/src/Foo.php', "<?php echo 1;\n");
    }

    protected function tearDown(): void
    {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($this->root);
    }

    public function testBlindspotsWithClaimsMatchesThePreparerPromptAndKeepsTheReportIdentity(): void
    {
        $claim = ReviewCoverageClaim::forCriterion('tests/FooTest.php', 'returns 1');
        $arguments = ['review', 'blindspots', 'ABC-123', '--contract-revision', '7', '--implementation-snapshot', 'sha256:' . str_repeat('a', 64)];

        $this->runQuietly(new ReviewCli($this->root), $arguments);
        $reportWithout = (string) file_get_contents($this->path('blindspots.json'));
        self::assertStringNotContainsString('coverage claims', (string) file_get_contents($this->path('blindspots.prompt.md')));

        $this->runQuietly((new ReviewCli($this->root))->withCoverageClaims([$claim]), $arguments);
        $prompt = (string) file_get_contents($this->path('blindspots.prompt.md'));

        self::assertStringContainsString('## Focused-test coverage claims (unverified)', $prompt);
        self::assertStringContainsString('- test: "tests/FooTest.php"; criterion: "returns 1"; criterion_sha256: ' . $claim->criterionSha256, $prompt);
        self::assertSame($reportWithout, (string) file_get_contents($this->path('blindspots.json')));
    }

    public function testCodeWithClaimsListsThem(): void
    {
        $claim = ReviewCoverageClaim::forCriterion('tests/FooTest.php', 'returns 1');

        $this->runQuietly(new ReviewCli($this->root), ['review', 'code', 'ABC-123']);
        self::assertStringNotContainsString('coverage claims', (string) file_get_contents($this->path('code.prompt.md')));

        $this->runQuietly((new ReviewCli($this->root))->withCoverageClaims([$claim]), ['review', 'code', 'ABC-123']);
        self::assertStringContainsString('- test: "tests/FooTest.php"; criterion: "returns 1"', (string) file_get_contents($this->path('code.prompt.md')));
    }

    public function testWithCoverageClaimsLeavesTheOriginalCliUnchanged(): void
    {
        $cli = new ReviewCli($this->root);
        $cli->withCoverageClaims([ReviewCoverageClaim::forCriterion('tests/FooTest.php', 'returns 1')]);

        $this->runQuietly($cli, ['review', 'code', 'ABC-123']);

        self::assertStringNotContainsString('coverage claims', (string) file_get_contents($this->path('code.prompt.md')));
    }

    public function testAnInvalidClaimListIsRejectedBeforeTheCliRuns(): void
    {
        $claim = ReviewCoverageClaim::forCriterion('tests/FooTest.php', 'returns 1');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('must not repeat');
        (new ReviewCli($this->root))->withCoverageClaims([$claim, $claim]);
    }

    /**
     * The exit code of `blindspots` reports the audit status (1 for a failing fixture audit), so only `code` asserts it.
     *
     * @param list<string> $arguments
     */
    private function runQuietly(ReviewCli $cli, array $arguments): void
    {
        ob_start();
        try {
            $exit = $cli->run($arguments);
        } finally {
            ob_end_clean();
        }
        if ($arguments[1] === 'code') {
            self::assertSame(0, $exit);
        }
        self::assertFileExists($this->path($arguments[1] === 'code' ? 'code.prompt.md' : 'blindspots.prompt.md'));
    }

    private function path(string $suffix): string
    {
        return $this->root . '/.agent-loop/recall/ABC-123/reviews/ABC-123.' . $suffix;
    }
}
