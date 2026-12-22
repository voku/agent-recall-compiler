<?php

declare(strict_types=1);

namespace voku\AgentRecallCompiler\Tests;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use voku\AgentRecallCompiler\CompileRequest;
use voku\AgentRecallCompiler\Output\CompiledRecallOutputReader;
use voku\AgentRecallCompiler\RecallCompilationBlockedException;
use voku\AgentRecallCompiler\RecallCompiler;

/** A blocked compile must not leave the briefing of an earlier compile beside its blocked meta.json. */
final class BlockedCompileOutputTest extends TestCase
{
    private const array ARTIFACTS = [
        'facts.json',
        'recall.bundle.json',
        'selection-report.json',
        'system.md',
        'system.reviewer.md',
        'validation-plan.md',
    ];

    private string $root;
    private string $output;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/recall-blocked-output-' . bin2hex(random_bytes(6));
        $this->output = $this->root . '/recall/BLOCKED-1';
        mkdir($this->root . '/learning/proposals/approved', 0o775, true);
        file_put_contents($this->root . '/task.json', json_encode([
            'schema_version' => '1.0',
            'id' => 'BLOCKED-1',
            'description' => 'Change the auth context.',
            'files' => ['src/Auth.php'],
        ], JSON_THROW_ON_ERROR));
        $this->writeProposal('proposal.2026-06-18.001', 'Use the auth context.');
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->root);
    }

    public function testBlockedCompileRemovesTheArtifactsOfTheEarlierCompile(): void
    {
        $this->compile('compilation.first');
        foreach (self::ARTIFACTS as $file) {
            self::assertFileExists($this->output . '/' . $file);
        }
        file_put_contents($this->output . '/notes.md', 'Not a Recall artifact.');
        $draft = (string) file_get_contents($this->output . '/recall-log.draft.json');

        $this->compileBlocked('compilation.second');

        self::assertSame(
            ['compilation-receipt.json', 'meta.json', 'notes.md', 'recall-log.draft.json'],
            $this->files(),
            'drafts, the receipt of the earlier compile and foreign files stay',
        );
        self::assertSame($draft, file_get_contents($this->output . '/recall-log.draft.json'));

        $reader = new CompiledRecallOutputReader();
        $output = $reader->readForTask($this->root . '/recall', 'BLOCKED-1');
        self::assertNotNull($output);
        self::assertTrue($output->isBlocked());
        self::assertSame('compilation.second', $output->compilationId());
        self::assertFalse($output->hasBundle());
        self::assertFalse($output->hasFacts());
        self::assertNull($reader->briefingForTask($this->root . '/recall', 'BLOCKED-1'));
    }

    public function testBlockedCompileKeepsFilesRecallDidNotWriteOrThatChangedSince(): void
    {
        $this->compile('compilation.first');
        file_put_contents($this->output . '/system.md', "# Edited by hand\n");
        rename($this->output . '/facts.json', $this->root . '/facts.json');
        symlink($this->root . '/facts.json', $this->output . '/facts.json');

        $this->compileBlocked('compilation.second');

        self::assertSame("# Edited by hand\n", file_get_contents($this->output . '/system.md'));
        self::assertTrue(is_link($this->output . '/facts.json'));
        self::assertFileDoesNotExist($this->output . '/system.reviewer.md');
        self::assertNull(
            (new CompiledRecallOutputReader())->briefingForTask($this->root . '/recall', 'BLOCKED-1'),
            'the edited briefing is not the briefing of the blocked compile',
        );
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testAnArtifactThatCannotBeRemovedDoesNotHideTheReasonForTheBlock(bool $warningsAreExceptions): void
    {
        if (!function_exists('posix_geteuid') || posix_geteuid() === 0) {
            self::markTestSkipped('Only an unprivileged user can see that a file cannot be removed.');
        }
        $this->compile('compilation.first');
        chmod($this->output, 0o555);
        // PHPUnit lowers the level while a test runs. The handler needs it to leave suppressed warnings alone.
        $level = error_reporting(E_ALL);
        set_error_handler(
            static fn (int $type, string $message): bool => $warningsAreExceptions && (error_reporting() & $type) !== 0
                ? throw new \ErrorException($message, 0, $type)
                : true,
            E_WARNING,
        );
        try {
            $exception = $this->compileBlocked('compilation.second');
        } finally {
            restore_error_handler();
            error_reporting($level);
            chmod($this->output, 0o775);
        }

        self::assertStringStartsWith('Conflict: ', $exception->getMessage());
        self::assertStringContainsString($this->output . '/system.md', $exception->getMessage());
        self::assertNull((new CompiledRecallOutputReader())->briefingForTask($this->root . '/recall', 'BLOCKED-1'));
    }

    public function testABriefingThatCannotBeReadStaysButIsNotTheBriefing(): void
    {
        if (!function_exists('posix_geteuid') || posix_geteuid() === 0) {
            self::markTestSkipped('Only an unprivileged user can see that a file cannot be read.');
        }
        foreach (['recorded', '"output_hashes": {"system.md": false}', 'unreadable'] as $hashes) {
            $this->removeDirectory($this->output);
            $this->compile('compilation.first');
            if ($hashes === 'unreadable') {
                chmod($this->output . '/meta.json', 0o200);
            } elseif ($hashes !== 'recorded') {
                file_put_contents($this->output . '/meta.json', '{' . $hashes . '}');
            }
            chmod($this->output . '/system.md', 0);
            $level = error_reporting(E_ALL);
            set_error_handler(static fn (int $type, string $message): bool => (error_reporting() & $type) !== 0 ? throw new \ErrorException($message, 0, $type) : true, E_WARNING);
            try {
                $this->compileBlocked('compilation.second');
            } finally {
                restore_error_handler();
                error_reporting($level);
            }

            self::assertFileExists($this->output . '/system.md');
            chmod($this->output . '/system.md', 0o644);
            chmod($this->output . '/meta.json', 0o644);
            self::assertNull((new CompiledRecallOutputReader())->briefingForTask($this->root . '/recall', 'BLOCKED-1'));
            unlink($this->root . '/learning/proposals/approved/proposal.2026-06-18.002.json');
        }
    }

    public function testBlockedCompileKeepsFilesWithoutUsableEarlierMetadata(): void
    {
        foreach ([null, 'not JSON', '[]', '{"output_hashes":"x"}', '{"output_hashes":{"system.md":7}}'] as $meta) {
            $this->removeDirectory($this->output);
            mkdir($this->output, 0o775, true);
            file_put_contents($this->output . '/system.md', '# Foreign');
            if ($meta !== null) {
                file_put_contents($this->output . '/meta.json', $meta);
            }

            $this->compileBlocked('compilation.blocked');

            self::assertSame(['meta.json', 'system.md'], $this->files());
        }
    }

    public function testCompileAfterABlockedCompileWritesTheArtifactsAgain(): void
    {
        $this->compile('compilation.first');
        $this->compileBlocked('compilation.second');
        unlink($this->root . '/learning/proposals/approved/proposal.2026-06-18.002.json');

        $this->compile('compilation.third');

        $output = (new CompiledRecallOutputReader())->read($this->output);
        self::assertNotNull($output);
        self::assertFalse($output->isBlocked());
        self::assertSame('compilation.third', $output->compilationId());
        self::assertSame([], $output->integrityFailures());
        self::assertSame([], array_diff(self::ARTIFACTS, $this->files()));
    }

    private function compile(string $compilationId): void
    {
        (new RecallCompiler())->compile(new CompileRequest(
            learningRoot: $this->root . '/learning',
            taskBrief: $this->root . '/task.json',
            outputDirectory: $this->output,
            compilationId: $compilationId,
        ));
    }

    private function compileBlocked(string $compilationId): RecallCompilationBlockedException
    {
        $this->writeProposal('proposal.2026-06-18.002', 'Do not use the auth context.');
        try {
            $this->compile($compilationId);
            self::fail('The conflicting guidance did not block the compile.');
        } catch (RecallCompilationBlockedException $exception) {
            self::assertStringContainsString('Multiple active guidance items target', $exception->getMessage());

            return $exception;
        }
    }

    /** @return list<string> */
    private function files(): array
    {
        return array_values(array_diff(scandir($this->output) ?: [], ['.', '..']));
    }

    private function writeProposal(string $id, string $new): void
    {
        file_put_contents($this->root . '/learning/proposals/approved/' . $id . '.json', json_encode([
            'schema_version' => '1.0',
            'id' => $id,
            'created_at' => '2026-06-18T10:00:00+00:00',
            'action' => 'ADD',
            'target_type' => 'skill',
            'target' => 'auth',
            'scope' => ['src/'],
            'source_findings' => ['finding.2026-06-18.001'],
            'new' => $new,
            'reason' => 'Repeated auth tasks need the same procedure.',
            'boundary' => 'Only auth code.',
            'validation' => ['vendor/bin/phpunit'],
            'status' => 'approved',
            'proposed_by' => 'test',
            'approved_by' => 'test',
            'approved_at' => '2026-06-18T10:10:00+00:00',
        ], JSON_THROW_ON_ERROR));
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }
        foreach (array_diff(scandir($directory) ?: [], ['.', '..']) as $entry) {
            $path = $directory . '/' . $entry;
            is_dir($path) && !is_link($path) ? $this->removeDirectory($path) : unlink($path);
        }
        rmdir($directory);
    }
}
