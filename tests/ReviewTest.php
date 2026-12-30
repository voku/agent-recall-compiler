<?php

declare(strict_types=1);

namespace voku\AgentRecallCompiler\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use voku\AgentRecallCompiler\Review\BlindSpotFinding;
use InvalidArgumentException;
use voku\AgentRecallCompiler\Review\BlindSpotReviewer;
use voku\AgentRecallCompiler\Review\ReviewAuditPreparer;
use voku\AgentRecallCompiler\Review\ReviewCheckpoint;
use voku\AgentRecallCompiler\Review\ReviewCli;
use voku\AgentRecallCompiler\Review\ReviewPromptBuilder;
use voku\AgentRecallCompiler\Review\ReviewReportWriter;

/** @internal */
final class ReviewTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-recall-review-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0o775, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->root);
    }

    public function testValidTaskIdMustStartWithAlphanumeric(): void
    {
        self::assertTrue(BlindSpotReviewer::isValidTaskId('ABC-123'));
        self::assertTrue(BlindSpotReviewer::isValidTaskId('A'));
        self::assertTrue(BlindSpotReviewer::isValidTaskId('1'));
        self::assertFalse(BlindSpotReviewer::isValidTaskId(''));
        self::assertFalse(BlindSpotReviewer::isValidTaskId('.'));
        self::assertFalse(BlindSpotReviewer::isValidTaskId('_ABC'));
        self::assertFalse(BlindSpotReviewer::isValidTaskId('a..b'));
        self::assertFalse(BlindSpotReviewer::isValidTaskId('../ABC'));
    }

    public function testMissingRecallArtifactsProducesFail(): void
    {
        $report = (new BlindSpotReviewer($this->root))->review('ABC-123', '.agent-loop/recall/ABC-123');

        $findingIds = array_map(static fn ($finding): string => $finding->id, $report->findings);

        self::assertSame('fail', $report->status());
        self::assertContains('missing_recall_meta', $findingIds);
        self::assertContains('missing_validation_plan', $findingIds);
    }

    public function testWriterCreatesReportsAndPrompt(): void
    {
        $this->write('.agent-loop/recall/ABC-123/meta.json', '{"task_id":"ABC-123","task_files":["src/Foo.php"]}');
        $this->write('.agent-loop/recall/ABC-123/validation-plan.md', 'Run vendor/bin/phpunit.');
        $this->write('.agent-loop/recall/ABC-123/recall-log.draft.json', '{"guidance_outcomes":[{"outcome":"unknown"}]}');

        $report = (new BlindSpotReviewer($this->root))->review('ABC-123', '.agent-loop/recall/ABC-123');
        (new ReviewReportWriter($this->root))->write($report, '.agent-loop/recall/ABC-123');

        self::assertSame('warn', $report->status());

        $json = (string) file_get_contents($this->root . '/.agent-loop/recall/ABC-123/reviews/ABC-123.blindspots.json');
        $markdown = (string) file_get_contents($this->root . '/.agent-loop/recall/ABC-123/reviews/ABC-123.blindspots.md');

        self::assertFileExists($this->root . '/.agent-loop/recall/ABC-123/reviews/ABC-123.blindspots.json');
        self::assertFileExists($this->root . '/.agent-loop/recall/ABC-123/reviews/ABC-123.blindspots.md');
        self::assertFileExists($this->root . '/.agent-loop/recall/ABC-123/reviews/ABC-123.blindspots.prompt.md');
        self::assertStringContainsString('"status": "warn"', $json);
        self::assertStringContainsString('Status: warn', $markdown);
        self::assertStringContainsString('missing_review_checkpoint', $markdown);
        self::assertStringContainsString('L2 blind-spot analysis prompt for ABC-123', (string) file_get_contents($this->root . '/.agent-loop/recall/ABC-123/reviews/ABC-123.blindspots.prompt.md'));
    }

    public function testCodePromptUsesTaskFilesAndUnreadableMetaIsSafe(): void
    {
        $this->write('.agent-loop/recall/ABC-123/meta.json', '{"task_id":"ABC-123","task_files":["src/Foo.php","../secret"]}');
        $this->write('src/Foo.php', '<?php echo "ok";');

        $prompt = (new ReviewPromptBuilder($this->root))->buildCodeReviewPrompt('ABC-123', '.agent-loop/recall/ABC-123');

        self::assertStringContainsString('src/Foo.php', $prompt);
        self::assertStringContainsString('guaranteed first-draft falsification review as the default correctness review', $prompt);
        self::assertStringContainsString('at most one dominant concern through HANDOFF', $prompt);
        self::assertStringContainsString('An unavailable optional lens is not a blocker', $prompt);
        self::assertStringNotContainsString('### ../secret', $prompt);

        file_put_contents($this->root . '/.agent-loop/recall/ABC-123/meta.json', '{invalid');
        $promptWithMalformedMeta = (new ReviewPromptBuilder($this->root))->buildCodeReviewPrompt('ABC-123', '.agent-loop/recall/ABC-123');
        self::assertStringContainsString('L2 code review prompt for ABC-123', $promptWithMalformedMeta);
        self::assertStringNotContainsString('### ../secret', $promptWithMalformedMeta);
    }

    public function testPromptIncludesCompactBoardAndRelatedSessionArtifacts(): void
    {
        $this->write('.agent-loop/recall/ABC-123/meta.json', '{"task_id":"ABC-123","task_files":[]}');
        $this->write('.agent-loop/recall/ABC-123/validation-plan.md', 'Run composer test.');
        $this->write('.agent-loop/todo/cards/ABC-123.md', '# Board card');
        $this->write('.agent-loop/sessions/2026-06-28-work/session.json', '{"task_id":"ABC-123"}');
        $this->write('.agent-loop/sessions/2026-06-28-work/checkpoints/001-validation.md', 'ABC-123 PHPUnit passed review blindspots checked');

        $prompt = (new ReviewPromptBuilder($this->root))->buildBlindSpotPrompt(
            (new BlindSpotReviewer($this->root))->review('ABC-123', '.agent-loop/recall/ABC-123'),
            '.agent-loop/recall/ABC-123',
        );

        self::assertStringContainsString('.agent-loop/todo/cards/ABC-123.md', $prompt);
        self::assertStringContainsString('.agent-loop/sessions/2026-06-28-work/checkpoints/001-validation.md', $prompt);
    }

    public function testPromptPreservesLatestDecisionFromOversizedRelatedSessionArtifact(): void
    {
        $this->write('.agent-loop/recall/ABC-123/meta.json', '{"task_id":"ABC-123","task_files":[]}');
        $this->write('.agent-loop/recall/ABC-123/validation-plan.md', 'Run composer test.');
        $this->write('.agent-loop/sessions/2026-06-28-work/session.json', '{"task_id":"ABC-123"}');
        $this->write(
            '.agent-loop/sessions/2026-06-28-work/decisions.md',
            str_repeat("Earlier decision.\n", 400) . 'LATEST_DECISION_MARKER',
        );

        $prompt = (new ReviewPromptBuilder($this->root))->buildBlindSpotPrompt(
            (new BlindSpotReviewer($this->root))->review('ABC-123', '.agent-loop/recall/ABC-123'),
            '.agent-loop/recall/ABC-123',
        );

        self::assertStringContainsString('LATEST_DECISION_MARKER', $prompt);
        self::assertStringContainsString('[middle truncated]', $prompt);
    }

    public function testNoReviewIsWrittenFromTheOutputOfAnotherTask(): void
    {
        $this->write('.agent-loop/recall/ABC-123/meta.json', '{"task_id":"ABC-1","task_files":[]}');
        $this->write('.agent-loop/recall/ABC-123/system.reviewer.md', 'Briefing of ABC-1');
        $directory = $this->root . '/.agent-loop/recall/ABC-123';
        $expected = 'The compiled output in ' . $directory . ' is for task ABC-1, not for ABC-12.';

        foreach ([
            static fn (string $root) => (new ReviewAuditPreparer($root))->prepare('ABC-12', '.agent-loop/recall/ABC-123'),
            static fn (string $root) => (new ReviewAuditPreparer($root))->prepare('ABC-12', $directory),
            static fn (string $root) => (new BlindSpotReviewer($root))->review('ABC-12', '.agent-loop/recall/ABC-123'),
            static fn (string $root) => (new ReviewPromptBuilder($root))->buildCodeReviewPrompt('ABC-12', '.agent-loop/recall/ABC-123'),
        ] as $number => $review) {
            try {
                $review($this->root);
                self::fail('Review ' . $number . ' used the output of another task.');
            } catch (RuntimeException $exception) {
                self::assertStringStartsWith($expected, $exception->getMessage());
            }
        }
        self::assertDirectoryDoesNotExist($directory . '/reviews');

        $this->write('.agent-loop/recall/ABC-123/meta.json', '{"task_files":[]}');
        self::assertStringContainsString('Briefing of ABC-1', (new ReviewPromptBuilder($this->root))->buildCodeReviewPrompt('ABC-12', '.agent-loop/recall/ABC-123'), 'Old output does not name its task.');
    }

    public function testReviewCliHelpAndCodeCommand(): void
    {
        $this->write('.agent-loop/recall/ABC-123/meta.json', '{"task_id":"ABC-123","task_files":["src/Foo.php"]}');
        $this->write('src/Foo.php', '<?php echo "ok";');

        $help = $this->runReviewCli(['agent-recall-compiler review', 'help']);
        self::assertSame(0, $help['exit']);
        self::assertStringContainsString('agent-recall-compiler review blindspots <task-id>', $help['output']);

        $code = $this->runReviewCli(['agent-recall-compiler review', 'code', 'ABC-123']);
        self::assertSame(0, $code['exit']);
        self::assertStringContainsString('.agent-loop/recall/ABC-123/reviews/ABC-123.code.prompt.md', $code['output']);
        self::assertFileExists($this->root . '/.agent-loop/recall/ABC-123/reviews/ABC-123.code.prompt.md');

        $localizedCode = $this->runReviewCli(['agent-recall-compiler review', 'code', 'ABC-123', '--language', 'de']);
        self::assertSame(0, $localizedCode['exit']);
        self::assertStringContainsString('Write the final review in language de.', (string) file_get_contents($this->root . '/.agent-loop/recall/ABC-123/reviews/ABC-123.code.prompt.md'));

        $invalid = $this->runReviewCli(['agent-recall-compiler review', 'code', '../foo']);
        self::assertSame(1, $invalid['exit']);

        $unknown = $this->runReviewCli(['agent-recall-compiler review', 'wat']);
        self::assertSame(1, $unknown['exit']);

        $blindspots = $this->runReviewCli(['agent-recall-compiler review', 'blindspots', 'ABC-123']);
        self::assertSame(1, $blindspots['exit']);
        self::assertFileExists($this->root . '/.agent-loop/recall/ABC-123/reviews/ABC-123.blindspots.json');
        self::assertFileExists($this->root . '/.agent-loop/recall/ABC-123/reviews/ABC-123.blindspots.md');
        self::assertFileExists($this->root . '/.agent-loop/recall/ABC-123/reviews/ABC-123.blindspots.prompt.md');

        $focused = $this->runReviewCli(['agent-recall-compiler review', 'blindspots', 'ABC-123', '--language', 'de', '--tone', 'direct', '--focus', 'rollback after timeout']);
        self::assertSame(1, $focused['exit']);
        self::assertStringContainsString('"rollback after timeout"', (string) file_get_contents($this->root . '/.agent-loop/recall/ABC-123/reviews/ABC-123.blindspots.prompt.md'));
    }

    public function testCompactSessionNotesCanSatisfyValidationAndReviewMarkers(): void
    {
        $this->write('.agent-loop/recall/ABC-123/meta.json', '{"task_id":"ABC-123","task_files":[]}');
        $this->write('.agent-loop/recall/ABC-123/validation-plan.md', 'Required validation');
        $this->write('.agent-loop/recall/ABC-123/recall-log.draft.json', '{"guidance_outcomes":[{"outcome":"unknown"}]}');
        $this->write('.agent-loop/sessions/ABC-123.md', 'ABC-123 PHPUnit passed and review blindspots checked.');

        $report = (new BlindSpotReviewer($this->root))->review('ABC-123', '.agent-loop/recall/ABC-123');

        self::assertSame('ok', $report->status());
        self::assertNotContains('missing_validation_evidence', array_map(static fn ($finding): string => $finding->id, $report->findings));
        self::assertNotContains('missing_review_checkpoint', array_map(static fn ($finding): string => $finding->id, $report->findings));
    }

    public function testHostReviewCheckpointReplacesTheMissingCheckpointWarningAndNamesItsSource(): void
    {
        $this->writeValidationWorkspace('Required validation');

        $report = (new BlindSpotReviewer($this->root))->review('ABC-123', '.agent-loop/recall/ABC-123', new ReviewCheckpoint('agent-loop pipeline review stage pass (context subagent:abc)'));
        $byId = [];
        foreach ($report->findings as $finding) {
            $byId[$finding->id] = $finding;
        }

        self::assertArrayNotHasKey('missing_review_checkpoint', $byId);
        self::assertArrayHasKey('review_checkpoint_supplied', $byId);
        self::assertSame(['Source: agent-loop pipeline review stage pass (context subagent:abc)'], $byId['review_checkpoint_supplied']->evidence);
    }

    public function testWithoutHostReviewCheckpointTheSessionMarkerCheckIsUnchanged(): void
    {
        $this->writeValidationWorkspace('Required validation');

        $findingIds = array_map(static fn ($finding): string => $finding->id, (new BlindSpotReviewer($this->root))->review('ABC-123', '.agent-loop/recall/ABC-123')->findings);

        self::assertContains('missing_review_checkpoint', $findingIds);
        self::assertNotContains('review_checkpoint_supplied', $findingIds);
    }

    public function testAuditPreparerAndCliPassTheHostReviewCheckpointToTheAudit(): void
    {
        $this->writeValidationWorkspace('Required validation');
        $checkpoint = new ReviewCheckpoint('agent-loop pipeline review stage pass');

        $artifact = (new ReviewAuditPreparer($this->root))->prepare('ABC-123', '.agent-loop/recall/ABC-123', reviewCheckpoint: $checkpoint);
        $preparedIds = array_map(static fn ($finding): string => $finding->id, $artifact->report->findings);
        self::assertContains('review_checkpoint_supplied', $preparedIds);
        self::assertNotContains('missing_review_checkpoint', $preparedIds);

        ob_start();
        $exit = (new ReviewCli($this->root))->withReviewCheckpoint($checkpoint)->run(['agent-recall', 'blindspots', 'ABC-123']);
        ob_end_clean();
        $json = (string) file_get_contents($this->root . '/.agent-loop/recall/ABC-123/reviews/ABC-123.blindspots.json');

        self::assertSame(0, $exit);
        self::assertStringContainsString('review_checkpoint_supplied', $json);
        self::assertStringNotContainsString('missing_review_checkpoint', $json);
    }

    /** @return iterable<string, array{string}> */
    public static function invalidReviewCheckpointSources(): iterable
    {
        yield 'empty' => [''];
        yield 'surrounding whitespace' => [' review '];
        yield 'multi-line' => ["review\nstage"];
        yield 'too long' => [str_repeat('x', ReviewCheckpoint::MAX_SOURCE_BYTES + 1)];
        yield 'invalid UTF-8' => ["review \xC3"];
    }

    #[DataProvider('invalidReviewCheckpointSources')]
    public function testReviewCheckpointRejectsAnUnboundedOrMalformedSource(string $source): void
    {
        $this->expectException(InvalidArgumentException::class);

        new ReviewCheckpoint($source);
    }

    public function testHistoricalSessionPlanIsNotAutoDiscovered(): void
    {
        $this->write('.agent-loop/recall/ABC-123/meta.json', '{"task_id":"ABC-123","task_files":[]}');
        $this->write('.agent-loop/recall/ABC-123/validation-plan.md', 'Required validation');
        $this->write('.agent-loop/recall/ABC-123/recall-log.draft.json', '{"guidance_outcomes":[{"outcome":"unknown"}]}');
        $this->write('session_plan/ABC-123.md', 'ABC-123 PHPUnit passed and review blindspots checked.');

        $report = (new BlindSpotReviewer($this->root))->review('ABC-123', '.agent-loop/recall/ABC-123');
        $findingIds = array_map(static fn ($finding): string => $finding->id, $report->findings);

        self::assertContains('missing_validation_evidence', $findingIds);
        self::assertContains('missing_review_checkpoint', $findingIds);
    }

    public function testSessionMatchingIsBoundaryAware(): void
    {
        $this->write('.agent-loop/recall/ABC-123/meta.json', '{"task_id":"ABC-123","task_files":[]}');
        $this->write('.agent-loop/recall/ABC-123/validation-plan.md', 'Required validation');
        $this->write('.agent-loop/recall/ABC-123/recall-log.draft.json', '{"guidance_outcomes":[{"outcome":"unknown"}]}');
        $this->write('.agent-loop/sessions/ABC-1234.md', 'ABC-1234 PHPUnit passed and review blindspots checked.');

        $report = (new BlindSpotReviewer($this->root))->review('ABC-123', '.agent-loop/recall/ABC-123');
        $findingIds = array_map(static fn ($finding): string => $finding->id, $report->findings);

        self::assertContains('missing_validation_evidence', $findingIds);
        self::assertContains('missing_review_checkpoint', $findingIds);
    }

    public function testDeclaredValidationCommandSatisfiesValidationMarkers(): void
    {
        $this->writeValidationWorkspace('Run npm ci --ignore-scripts, then npm run verify.');
        $this->write('.agent-loop/recall/ABC-123/recall.bundle.json', (string) json_encode(['task' => ['validation' => ['npm ci --ignore-scripts', 'npm run verify']]]));

        self::assertNull($this->validationFinding());
    }

    public function testDeclaredValidationCommandMatchesOnlyAsWholeCommand(): void
    {
        $this->writeValidationWorkspace('This makes the review easier; a remake is not needed.');
        $this->write('.agent-loop/recall/ABC-123/recall.bundle.json', (string) json_encode(['task' => ['validation' => ['make']]]));

        $finding = $this->validationFinding();
        self::assertNotNull($finding);
        self::assertSame(['Searched markers: PHPStan, phpstan, PHPUnit, phpunit, composer ci, composer test, tests passed, make'], $finding->evidence);
    }

    public function testDeclaredValidationCommandsAreTrimmedAndDeduplicatedInTheSearchedMarkers(): void
    {
        $this->writeValidationWorkspace('Required validation');
        $this->write('.agent-loop/recall/ABC-123/recall.bundle.json', (string) json_encode(['task' => ['validation' => ['COMPOSER CI', ' npm run verify ', 'npm run verify', 7, '  ', null, 'npm run lint']]]));

        $finding = $this->validationFinding();
        self::assertNotNull($finding);
        self::assertSame(['Searched markers: PHPStan, phpstan, PHPUnit, phpunit, composer ci, composer test, tests passed, npm run verify, npm run lint'], $finding->evidence);
    }

    /**
     * @return iterable<string, array{0: string|null}>
     */
    public static function unusableBundleProvider(): iterable
    {
        yield 'missing bundle' => [null];
        yield 'corrupt bundle' => ['{"task": {"validation": ["npm run verify"'];
        yield 'bundle is not an object' => ['"npm run verify"'];
        yield 'task is not an object' => ['{"task": "npm run verify"}'];
        yield 'validation is not a list' => ['{"task": {"validation": "npm run verify"}}'];
        yield 'no usable entries' => ['{"task": {"validation": [1, null, "   ", ["npm run verify"]]}}'];
        yield 'empty validation' => ['{"task": {"validation": []}}'];
    }

    #[DataProvider('unusableBundleProvider')]
    public function testUnusableBundleKeepsTheExistingValidationWarning(?string $bundle): void
    {
        $this->writeValidationWorkspace('Run npm run verify.');
        if ($bundle !== null) {
            $this->write('.agent-loop/recall/ABC-123/recall.bundle.json', $bundle);
        }

        set_error_handler(static function (int $severity, string $message): never {
            throw new \ErrorException($message, 0, $severity);
        });
        try {
            $finding = $this->validationFinding();
        } finally {
            restore_error_handler();
        }
        self::assertNotNull($finding);
        self::assertSame(['Searched markers: PHPStan, phpstan, PHPUnit, phpunit, composer ci, composer test, tests passed'], $finding->evidence);
    }

    public function testPromptFenceExpandsForMarkdownBackticks(): void
    {
        $this->write('.agent-loop/recall/ABC-123/meta.json', '{"task_id":"ABC-123","task_files":[]}');
        $this->write('.agent-loop/recall/ABC-123/validation-plan.md', "```php\necho 'x';\n```");

        $prompt = (new ReviewPromptBuilder($this->root))->buildCodeReviewPrompt('ABC-123', '.agent-loop/recall/ABC-123');

        self::assertStringContainsString('````text', $prompt);
    }

    /**
     * @param list<string> $argv
     *
     * @return array{exit: int, output: string}
     */
    private function runReviewCli(array $argv): array
    {
        ob_start();
        try {
            $exit = (new ReviewCli($this->root))->run($argv);
            $output = (string) ob_get_clean();
        } catch (\Throwable $throwable) {
            ob_end_clean();
            throw $throwable;
        }

        return ['exit' => $exit, 'output' => $output];
    }

    private function writeValidationWorkspace(string $validationPlan): void
    {
        $this->write('.agent-loop/recall/ABC-123/meta.json', '{"task_id":"ABC-123","task_files":[]}');
        $this->write('.agent-loop/recall/ABC-123/validation-plan.md', $validationPlan);
        $this->write('.agent-loop/recall/ABC-123/recall-log.draft.json', '{"guidance_outcomes":[{"outcome":"unknown"}]}');
    }

    private function validationFinding(): ?BlindSpotFinding
    {
        $report = (new BlindSpotReviewer($this->root))->review('ABC-123', '.agent-loop/recall/ABC-123');
        foreach ($report->findings as $finding) {
            if ($finding->id === 'missing_validation_evidence') {
                return $finding;
            }
        }

        return null;
    }

    private function write(string $relative, string $content): void
    {
        $path = $this->root . '/' . $relative;
        $directory = dirname($path);
        if (!is_dir($directory)) {
            mkdir($directory, 0o775, true);
        }
        file_put_contents($path, $content);
    }

    private function removeDirectory(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, RecursiveDirectoryIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($path);
    }
}
