<?php

declare(strict_types=1);

namespace voku\AgentRecallCompiler\Tests;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use voku\AgentRecallCompiler\Compilation\RecallCompilationService;
use voku\AgentRecallCompiler\Context\ContextExplainProjector;
use voku\AgentRecallCompiler\Provider\MemoryRecallProvider;
use voku\AgentRecallCompiler\Provider\ScopedDocumentRecallProvider;
use voku\AgentRecallCompiler\RecallPromptBuilder;
use voku\AgentRecallCompiler\RecallRepository;
use voku\AgentRecallCompiler\RecallRootConfig;
use voku\AgentRecallCompiler\TaskBrief;

/**
 * Characterizes how MEMORY.md and registered project documents are selected today (#346), so that a later
 * selector is measured against recorded behavior instead of assumptions. Tests named "...Today" pin a known gap:
 * when one starts failing, the behavior changed and docs/memory-and-document-selection.md needs the same change.
 */
final class MemoryAndDocumentSelectionCharacterizationTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/memory-document-characterization-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/learning', 0777, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->root);
    }

    public function testACriticalRuleUnderANeutralHeadingIsDroppedWhenTheHeadingDoesNotMatchToday(): void
    {
        $this->writeLargeMemory([
            'Billing' => 'Never round invoice lines individually; round the invoice total once.',
            'Invoice export' => 'Exports are CSV.',
            'Authentication' => 'Hash passwords with bcrypt cost 12.',
        ]);

        $payload = $this->memoryPayload(new TaskBrief('INV-1', 'Change how invoice totals are rounded', ['src/Invoice/Total.php']));

        self::assertTrue($payload['is_pruned']);
        self::assertStringContainsString('Exports are CSV.', $payload['content'], 'the heading names a task term');
        // "invoice", "totals" and "rounded" occur in the Billing section body, but only headings are matched,
        // and "Billing" holds no required-section keyword: the rule the task depends on is not delivered.
        self::assertStringNotContainsString('Never round invoice lines individually', $payload['content']);
    }

    public function testARequiredSectionKeywordKeepsAnUnrelatedSectionToday(): void
    {
        $this->writeLargeMemory([
            'Workflow for e-mail templates' => 'Render templates with escaping.',
            'Billing' => 'Round the invoice total once.',
        ]);

        $payload = $this->memoryPayload(new TaskBrief('AUTH-1', 'Fix password validator bounds', ['src/Auth/PasswordValidator.php']));

        // "workflow" is a required-section keyword, so the section is kept for an unrelated task.
        self::assertStringContainsString('Workflow for e-mail templates', $payload['content']);
        self::assertStringNotContainsString('Round the invoice total once.', $payload['content']);
    }

    public function testWhenNoSectionMatchesTheWholeMemoryIsReturnedWithoutAReason(): void
    {
        $this->writeLargeMemory([
            'Billing' => 'Never round invoice lines individually.',
            'Authentication' => 'Hash passwords with bcrypt cost 12.',
        ]);

        $payload = $this->memoryPayload(new TaskBrief('INV-1', 'Change how invoice totals are rounded', ['src/Invoice/Total.php']));

        // Nothing matched, so nothing is dropped: the fallback delivers every section, the critical rule included,
        // and reports it exactly like a small file or a task without signals.
        self::assertFalse($payload['is_pruned']);
        self::assertStringContainsString('Never round invoice lines individually.', $payload['content']);
        self::assertSame(['content', 'is_pruned', 'canonical_source_ref', 'source_sha256'], array_keys($payload));
    }

    public function testALargeMemoryWithoutSecondLevelHeadingsIsReturnedWhole(): void
    {
        $memory = "# Notes\n\n" . str_repeat("Billing: round the invoice total once.\n", 400);
        file_put_contents($this->root . '/MEMORY.md', $memory);
        self::assertGreaterThan(12000, strlen($memory));

        $payload = $this->memoryPayload(new TaskBrief('INV-1', 'Round invoice totals', ['src/Invoice/Total.php']));

        self::assertSame(trim($memory), $payload['content']);
        self::assertFalse($payload['is_pruned']);
        self::assertSame('MEMORY.md', $payload['canonical_source_ref']);
        self::assertSame(hash_file('sha256', $this->root . '/MEMORY.md'), $payload['source_sha256']);
    }

    public function testASymlinkedMemoryIsIndistinguishableFromNoMemoryToday(): void
    {
        file_put_contents($this->root . '/real-memory.md', "Billing: round the invoice total once.\n");
        symlink($this->root . '/real-memory.md', $this->root . '/MEMORY.md');
        $task = new TaskBrief('INV-1', 'Round invoice totals', ['src/Invoice/Total.php']);
        $provider = new MemoryRecallProvider();

        $linked = $provider->collect($task, $this->rootConfig());
        unlink($this->root . '/MEMORY.md');
        $absent = $provider->collect($task, $this->rootConfig());

        // The symlink is refused for containment, but nothing reports that a MEMORY.md existed and was not read.
        self::assertSame([], $linked->facts);
        self::assertSame($absent->sourceDigest, $linked->sourceDigest);
    }

    public function testABriefingMarksAPrunedMemoryAsAnExcerptWithTheFullSourceHash(): void
    {
        $this->writeLargeMemory([
            'Core invariants' => 'Never bypass security boundaries.',
            'Billing' => 'Round the invoice total once.',
        ]);
        $task = new TaskBrief('AUTH-1', 'Fix password validator bounds', ['src/Auth/PasswordValidator.php']);

        $compilation = (new RecallCompilationService([new MemoryRecallProvider(new RecallRepository())]))->compile($task, $this->rootConfig());
        $memory = $this->memoryFact($compilation->facts)['payload']['content'];
        $briefing = (new RecallPromptBuilder())->buildSystemMd($task, $memory, $compilation->result, null, $compilation->facts);

        self::assertStringContainsString('Never bypass security boundaries.', $briefing);
        self::assertStringNotContainsString('Round the invoice total once.', $briefing);
        self::assertStringContainsString('an omitted section is not evidence that no rule exists', $briefing);
        self::assertStringContainsString('Full source SHA-256: ' . hash_file('sha256', $this->root . '/MEMORY.md'), $briefing);
    }

    public function testABriefingOfAWholeMemoryCarriesNoExcerptNote(): void
    {
        file_put_contents($this->root . '/MEMORY.md', "# Memory\n\n## Billing\nRound the invoice total once.\n");
        $task = new TaskBrief('INV-1', 'Round invoice totals', ['src/Invoice/Total.php']);

        $compilation = (new RecallCompilationService([new MemoryRecallProvider(new RecallRepository())]))->compile($task, $this->rootConfig());
        $briefing = (new RecallPromptBuilder())->buildSystemMd($task, $this->memoryFact($compilation->facts)['payload']['content'], $compilation->result, null, $compilation->facts);

        self::assertStringContainsString('Round the invoice total once.', $briefing);
        self::assertStringNotContainsString('**Excerpt**', $briefing);
    }

    public function testMemoryGetsNoContextExplainItemToday(): void
    {
        $this->writeLargeMemory(['Billing' => 'Round the invoice total once.', 'Authentication' => 'Hash passwords.']);
        $task = new TaskBrief('INV-1', 'Round invoice totals', ['src/Invoice/Total.php'], tags: ['billing']);

        $compilation = (new RecallCompilationService([new MemoryRecallProvider(new RecallRepository())]))->compile($task, $this->rootConfig());
        $explain = (new ContextExplainProjector())->project($task, $compilation->facts, $compilation->result);

        self::assertTrue($this->memoryFact($compilation->facts)['payload']['is_pruned']);
        self::assertSame([], array_filter($explain, static fn (array $item): bool => str_contains(json_encode($item, JSON_THROW_ON_ERROR), 'MEMORY.md')), 'which MEMORY.md sections were kept or omitted, and why, is not explained');
    }

    public function testProjectWideDocumentsAreSelectedForEveryTaskAndScopedOnesOnlyOnAPathOrTagMatch(): void
    {
        $manifest = $this->writeDocuments([
            ['id' => 'global.policy', 'type' => 'adr', 'source' => 'docs/global.md', 'scope' => []],
            ['id' => 'billing.rounding', 'type' => 'adr', 'source' => 'docs/billing.md', 'scope' => ['src/Billing/']],
            ['id' => 'identity.ldap', 'type' => 'skill', 'source' => 'docs/identity.md', 'scope' => ['src/Identity/'], 'tags' => ['ldap']],
        ]);
        $provider = new ScopedDocumentRecallProvider($manifest);

        $unrelated = $provider->collect(new TaskBrief('T-1', 'Rename a helper', ['src/Util/Strings.php']), $this->rootConfig());
        $billing = $provider->collect(new TaskBrief('T-2', 'Round invoice totals', ['src/Billing/Total.php']), $this->rootConfig());
        $tagged = $provider->collect(new TaskBrief('T-3', 'Sync users', ['modules/Sync.php'], tags: ['ldap']), $this->rootConfig());

        self::assertSame(['document.global.policy'], $this->factIds($unrelated->facts));
        self::assertSame(['document.billing.rounding', 'document.global.policy'], $this->factIds($billing->facts));
        self::assertSame(['document.global.policy', 'document.identity.ldap'], $this->factIds($tagged->facts));
        // An excluded document leaves no fact and no exclusion record.
        self::assertCount(1, $unrelated->facts);
    }

    public function testATruncatedDocumentIsFlaggedAndHashedWhole(): void
    {
        $text = "# Billing\n\n" . str_repeat("Round the invoice total once.\n", 20) . "Never round invoice lines individually.\n";
        $manifest = $this->writeDocuments([
            ['id' => 'billing.rounding', 'type' => 'adr', 'source' => 'docs/billing.md', 'scope' => [], 'max_chars' => 120],
        ], ['docs/billing.md' => $text]);

        $payload = (new ScopedDocumentRecallProvider($manifest))->collect(new TaskBrief('T-1', 'Round', ['src/Billing/Total.php']), $this->rootConfig())->facts[0]->payload;

        self::assertTrue($payload['truncated']);
        self::assertStringEndsWith("\n[truncated by document manifest]", $payload['content']);
        self::assertLessThanOrEqual(120, mb_strlen(substr($payload['content'], 0, -strlen("\n[truncated by document manifest]"))));
        self::assertStringNotContainsString('Never round invoice lines individually.', $payload['content'], 'a rule after the cut is not delivered');
        self::assertSame(hash('sha256', rtrim($text)), $payload['content_sha256'], 'the hash covers the whole document, not the excerpt');
        self::assertSame('docs/billing.md', $payload['canonical_source_ref']);
    }

    public function testAMissingRegisteredDocumentFailsClosed(): void
    {
        $manifest = $this->writeDocuments([
            ['id' => 'billing.rounding', 'type' => 'adr', 'source' => 'docs/missing.md', 'scope' => []],
        ], []);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('document source not found for billing.rounding');
        (new ScopedDocumentRecallProvider($manifest))->collect(new TaskBrief('T-1', 'Round', ['src/Billing/Total.php']), $this->rootConfig());
    }

    /** @param array<string, string> $sections heading => rule; each section is padded so the file exceeds 12000 bytes */
    private function writeLargeMemory(array $sections): void
    {
        $memory = "# Project Memory\n\n";
        foreach ($sections as $heading => $rule) {
            $memory .= "## {$heading}\n{$rule}\n" . str_repeat("Further notes on invoices, totals and rounding history.\n", 120) . "\n";
        }
        file_put_contents($this->root . '/MEMORY.md', $memory);
        self::assertGreaterThan(12000, strlen($memory));
    }

    /**
     * @param list<array<string, mixed>> $facts
     * @return array<string, mixed>
     */
    private function memoryFact(array $facts): array
    {
        $memory = array_values(array_filter($facts, static fn (array $fact): bool => ($fact['type'] ?? null) === 'memory'));
        self::assertCount(1, $memory);

        return $memory[0];
    }

    /** @return array<string, mixed> */
    private function memoryPayload(TaskBrief $task): array
    {
        $result = (new MemoryRecallProvider())->collect($task, $this->rootConfig());
        self::assertCount(1, $result->facts);

        return $result->facts[0]->payload;
    }

    /**
     * @param list<array<string, mixed>> $documents
     * @param array<string, string>|null $sources path => content; null writes a short rule for every source
     */
    private function writeDocuments(array $documents, ?array $sources = null): string
    {
        mkdir($this->root . '/docs', 0777, true);
        $sources ??= array_fill_keys(array_column($documents, 'source'), "Rule text.\n");
        foreach ($sources as $path => $content) {
            file_put_contents($this->root . '/' . $path, $content);
        }
        $manifest = $this->root . '/documents.json';
        file_put_contents($manifest, json_encode(['schema_version' => '1.0', 'documents' => $documents], JSON_THROW_ON_ERROR));

        return $manifest;
    }

    /**
     * @param list<\voku\AgentRecallCompiler\Provider\RecallFact> $facts
     * @return list<string>
     */
    private function factIds(array $facts): array
    {
        $ids = array_map(static fn ($fact): string => $fact->id, $facts);
        sort($ids);

        return $ids;
    }

    private function rootConfig(): RecallRootConfig
    {
        return new RecallRootConfig($this->root . '/learning', 'constraints', projectRoot: $this->root);
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir) || is_link($dir)) {
            return;
        }
        foreach (array_diff(scandir($dir) ?: [], ['.', '..']) as $file) {
            $path = $dir . '/' . $file;
            is_dir($path) && !is_link($path) ? $this->removeDirectory($path) : unlink($path);
        }
        rmdir($dir);
    }
}
