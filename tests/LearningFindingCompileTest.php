<?php

declare(strict_types=1);

namespace voku\AgentRecallCompiler\Tests;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use voku\AgentRecallCompiler\Cli;
use voku\AgentRecallCompiler\Provider\AgentLearningFindingProjectionSource;

/** The real command against the installed Learning owner and real Finding records. */
final class LearningFindingCompileTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/recall-finding-compile-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/findings/validated', 0777, true);
        $this->writeFinding('finding.2026-11-29.aaaaaa', 'src/Workflow/Gate.php', 'The gate must refuse an expired approval.');
        $this->writeFinding('finding.2026-11-29.bbbbbb', 'docs/', 'The gate must refuse an expired approval in the docs.');
    }

    protected function tearDown(): void
    {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
            self::assertInstanceOf(SplFileInfo::class, $entry);
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->root);
    }

    public function testACompileOffersFindingsWhenTheInstalledOwnerCanListThem(): void
    {
        ob_start();
        $exit = (new Cli())->run([
            'agent-recall-compiler', 'compile', '--root', $this->root, '--task', 'TASK-9', '--description', 'Refuse an expired approval',
            '--file', 'src/Workflow', '--compilation-id', 'compilation.fixed', '--output-dir', $this->root . '/out',
        ]);
        ob_end_clean();
        self::assertSame(0, $exit);

        $available = (new AgentLearningFindingProjectionSource())->isAvailable();
        foreach (['system.md', 'system.reviewer.md'] as $briefing) {
            $markdown = (string) file_get_contents($this->root . '/out/' . $briefing);
            self::assertSame($available ? 1 : 0, substr_count($markdown, '## Validated Findings on These Paths'), $briefing);
            self::assertSame($available ? 1 : 0, substr_count($markdown, '**Conclusion then**: The gate must refuse an expired approval.'), $briefing);
            self::assertStringNotContainsString('in the docs', $markdown);
        }

        $report = json_decode((string) file_get_contents($this->root . '/out/selection-report.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($report);
        self::assertIsArray($report['context_explain']);
        $explained = array_values(array_filter(array_column($report['context_explain'], 'id'), static fn (mixed $id): bool => is_string($id) && str_starts_with($id, 'learning-finding:')));
        self::assertSame($available ? ['learning-finding:finding.2026-11-29.aaaaaa'] : [], $explained);
    }

    public function testArchivedFindingsFreeTheBoundedBriefingForOpenWork(): void
    {
        if (!(new AgentLearningFindingProjectionSource())->isAvailable()) {
            self::markTestSkipped('Requires the installed Learning owner with openValidatedFindings.');
        }
        $ids = ['finding.2026-11-29.aaaaaa', 'finding.2026-11-29.cccccc', 'finding.2026-11-29.dddddd'];
        foreach ($ids as $id) {
            $this->writeFinding($id, 'src/Workflow/Gate.php', 'The gate must refuse an expired approval.');
        }
        $open = 'finding.2026-11-29.eeeeee';
        $this->writeFinding($open, 'src/Workflow/Gate.php', 'Compare revision identifiers.');

        $this->compileFindings('before');
        $before = (string) file_get_contents($this->root . '/before/system.md');
        self::assertSame(3, substr_count($before, '**Conclusion then**: The gate must refuse an expired approval.'));
        self::assertStringNotContainsString('Compare revision identifiers.', $before);

        $transitions = new \voku\AgentLearning\FindingTransitionManager();
        foreach ($ids as $id) {
            $transitions->transition($this->root, $id, \voku\AgentLearning\FindingStatus::ARCHIVED, 'reviewer', reason: 'Regression check covers it.');
            self::assertFileExists($this->root . '/findings/archived/' . $id . '.json');
        }
        $this->compileFindings('after');
        foreach (['system.md', 'system.reviewer.md'] as $briefing) {
            $markdown = (string) file_get_contents($this->root . '/after/' . $briefing);
            self::assertStringContainsString('Compare revision identifiers.', $markdown);
            self::assertStringNotContainsString('The gate must refuse an expired approval.', $markdown);
        }
        $report = json_decode((string) file_get_contents($this->root . '/after/selection-report.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($report);
        self::assertIsArray($report['context_explain']);
        $explained = array_values(array_filter(array_column($report['context_explain'], 'id'), static fn (mixed $id): bool => is_string($id) && str_starts_with($id, 'learning-finding:')));
        self::assertSame(['learning-finding:' . $open], $explained);
    }

    private function compileFindings(string $label): void
    {
        ob_start();
        try {
            $exit = (new Cli())->run([
                'agent-recall-compiler', 'compile', '--root', $this->root, '--task', 'TASK-9', '--description', 'Refuse an expired approval',
                '--file', 'src/Workflow', '--compilation-id', 'compilation.' . $label, '--output-dir', $this->root . '/' . $label,
            ]);
        } finally {
            ob_end_clean();
        }
        self::assertSame(0, $exit);
    }

    public function testRecordsThatTheOwnerCannotReadDoNotStopACompile(): void
    {
        mkdir($this->root . '/notes/retired', 0777, true);
        file_put_contents($this->root . '/notes/retired/learning-note.2026-11-29.aaaaaa.json', '{');
        ob_start();
        $exit = (new Cli())->run([
            'agent-recall-compiler', 'compile', '--root', $this->root, '--task', 'TASK-9', '--description', 'Refuse an expired approval',
            '--file', 'src/Workflow', '--compilation-id', 'compilation.fixed', '--output-dir', $this->root . '/out',
        ]);
        ob_end_clean();

        self::assertSame(0, $exit);
        $available = (new AgentLearningFindingProjectionSource())->isAvailable();
        $markdown = (string) file_get_contents($this->root . '/out/system.md');
        self::assertSame($available ? 1 : 0, substr_count($markdown, 'UNKNOWN: agent-learning could not list them, so there may be some for this task. Reason: notes/retired/learning-note.2026-11-29.aaaaaa.json'));
    }

    private function writeFinding(string $id, string $scope, string $conclusion): void
    {
        file_put_contents($this->root . '/findings/validated/' . $id . '.json', json_encode([
            'id' => $id,
            'task_id' => 'TASK-1',
            'session' => 'manual:' . $id,
            'created_at' => '2026-11-29T21:11:47+00:00',
            'created_by' => 'test',
            'scope' => [$scope],
            'observation' => 'It was seen then.',
            'evidence' => [['type' => 'manual_verification', 'summary' => 'Reproduced.']],
            'hypothesis' => 'The revision was not compared.',
            'validated_conclusion' => $conclusion,
            'confidence' => 'high',
            'validation_status' => 'validated',
            'status' => 'validated',
            'sensitivity' => 'public',
        ], JSON_THROW_ON_ERROR));
    }
}
