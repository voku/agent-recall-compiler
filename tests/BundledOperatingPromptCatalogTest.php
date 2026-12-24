<?php

declare(strict_types=1);

namespace voku\AgentRecallCompiler\Tests;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use voku\AgentRecallCompiler\BundledOperatingPromptManifest;
use voku\AgentRecallCompiler\Cli;
use voku\AgentRecallCompiler\PackageResources;
use voku\AgentRecallCompiler\OutcomeLogger;
use voku\AgentRecallCompiler\OperatingPromptCatalog;
use voku\AgentRecallCompiler\RecallSelectionEvent;
use voku\AgentRecallCompiler\Reflection\GuidanceGapPromptBuilder;

final class BundledOperatingPromptCatalogTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/agent-recall-bundled-prompts-' . bin2hex(random_bytes(6));
        foreach ([
            '/proposals/approved',
            '/proposals/applied',
            '/proposals/rejected',
            '/constraints/active',
            '/history',
        ] as $directory) {
            self::assertTrue(mkdir($this->root . $directory, 0777, true));
        }
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->root)) {
            return;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $item) {
            $path = $item->getPathname();
            $item->isDir() ? rmdir($path) : unlink($path);
        }
        rmdir($this->root);
    }

    public function testBundledAdversarialReviewCompilesThroughTheRealCli(): void
    {
        $manifest = dirname(__DIR__) . '/resources/skills/agent-recall-consumer/operating-prompts.json';
        self::assertFileExists($manifest);

        $output = $this->root . '/output';
        $request = json_encode([
            'id' => 'adversarial-review',
            'arguments' => ['minimum_failure_modes' => 3],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        self::assertSame(0, (new Cli())->run([
            'agent-recall-compiler',
            'compile',
            '--root',
            $this->root,
            '--task',
            'BUNDLED-PROMPT-1',
            '--description',
            'Review the current implementation as a first draft.',
            '--file',
            'src/Example.php',
            '--operating-prompt-manifest',
            $manifest,
            '--operating-prompt',
            $request,
            '--output-dir',
            $output,
            '--compilation-id',
            'compilation.BUNDLED-PROMPT-1.fixed',
        ]));

        $system = (string) file_get_contents($output . '/system.md');
        self::assertStringContainsString('### adversarial-review (L2)', $system);
        self::assertStringContainsString('distinct plausible failure-mode hypotheses or attack scenarios', $system);
        self::assertStringContainsString('Do not manufacture defects merely to satisfy the numeric floor', $system);
        self::assertStringContainsString('Ground each finding in a location, consequence and fix.', $system);
        self::assertStringContainsString('Illustration only: Cache.php:42:', $system);
        self::assertStringNotContainsString('Use a checklist of verifiable steps.', $system);
        self::assertStringContainsString('CLEAN remains valid', $system);
    }

    public function testBundledTodoCardHandoffCompilesSelfContainedHandoffContractThroughTheRealCli(): void
    {
        $manifest = dirname(__DIR__) . '/resources/skills/agent-recall-consumer/operating-prompts.json';
        self::assertFileExists($manifest);

        $output = $this->root . '/handoff-output';
        $request = json_encode([
            'id' => 'todo-card-handoff',
            'arguments' => [],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        self::assertSame(0, (new Cli())->run([
            'agent-recall-compiler',
            'compile',
            '--root',
            $this->root,
            '--task',
            'BUNDLED-PROMPT-2',
            '--description',
            'Prepare durable follow-up work for another coding agent.',
            '--file',
            'src/Example.php',
            '--operating-prompt-manifest',
            $manifest,
            '--operating-prompt',
            $request,
            '--output-dir',
            $output,
            '--compilation-id',
            'compilation.BUNDLED-PROMPT-2.fixed',
        ]));

        $system = (string) file_get_contents($output . '/system.md');
        self::assertStringContainsString('### todo-card-handoff (L2)', $system);
        self::assertStringContainsString('has no access to the current chat, Session-private context, hidden reasoning, or prior agent memory', $system);
        self::assertStringContainsString('if that authority is missing or conflicting, return BLOCKED', $system);
        self::assertStringContainsString('Keep VERIFIED facts separate from INFERRED or UNKNOWN claims', $system);
        self::assertStringContainsString('Preserve package and workflow owner boundaries', $system);
        self::assertStringContainsString('Update an existing matching card when one already owns the work', $system);
        self::assertStringContainsString('Do not manufacture backlog, decisions, commands, paths, or architecture', $system);
        self::assertStringContainsString('begin with bounded verification rather than rediscovering the entire history', $system);
    }

    public function testConsumerSkillMatchesCurrentCliDefaultsAndCommands(): void
    {
        $skill = (string) file_get_contents(dirname(__DIR__) . '/resources/skills/agent-recall-consumer/SKILL.md');

        self::assertStringNotContainsString('infra/doc/agent-learning', $skill);
        self::assertStringNotContainsString('.agent-recall-output', $skill);
        self::assertStringContainsString('<project>/.agent-loop/learning, or paths.learning_root in <project>/.agent-loop/init.json', $skill);
        self::assertStringContainsString('<cwd>/.agent-loop/recall/<task-id>', $skill);

        $cliFile = (new ReflectionClass(Cli::class))->getFileName();
        self::assertIsString($cliFile);
        $cliSource = (string) file_get_contents($cliFile);

        foreach (['compile', 'log-outcome', 'prompt', 'review'] as $command) {
            self::assertStringContainsString("'{$command}' =>", $cliSource);
            self::assertStringContainsString('agent-recall-compiler ' . $command, $skill);
        }
        self::assertStringContainsString('prompt future-work --scope project', $skill);
        self::assertStringContainsString('prompt guidance-gaps', $skill);
        self::assertStringContainsString('review first-draft', $skill);
        self::assertStringContainsString('"id":"todo-card-handoff","arguments":{}', $skill);
    }

    public function testConsumerDiscoveryEntrypointUsesTheActualBundledRecipe(): void
    {
        $skill = file_get_contents(dirname(__DIR__) . '/resources/skills/agent-recall-consumer/SKILL.md');
        $reference = file_get_contents(dirname(__DIR__) . '/resources/skills/agent-recall-consumer/DISCOVERY.md');
        self::assertIsString($skill);
        self::assertIsString($reference);

        self::assertStringContainsString('discovery-first investigations', $skill);
        self::assertStringContainsString('[DISCOVERY.md](DISCOVERY.md)', $skill);
        self::assertStringContainsString('**not** automatic recipe selection', $skill);
        self::assertStringContainsString('--operating-prompt-source bundled', $reference);
        self::assertStringContainsString('"id":"discovery-first","arguments":{}', $reference);
        self::assertStringContainsString('Constructing L1 is not conducting the investigation', $reference);
        self::assertStringContainsString('**not** proof that the source file or its symbols do not exist', $reference);

        $recipe = OperatingPromptCatalog::bundled()->recipe('discovery-first');
        self::assertSame(2, $recipe->level);
        self::assertFalse($recipe->requiresMutationAuthority());

        $output = $this->root . '/discovery-output';
        self::assertSame(0, (new Cli())->run([
            'agent-recall-compiler',
            'compile',
            '--root',
            $this->root,
            '--task',
            'DISCOVERY-SKILL-1',
            '--description',
            'Re-ground an unclear current PR.',
            '--operating-prompt-source',
            'bundled',
            '--operating-prompt',
            '{"id":"discovery-first","arguments":{}}',
            '--output-dir',
            $output,
            '--compilation-id',
            'compilation.DISCOVERY-SKILL-1.fixed',
        ]));

        $system = file_get_contents($output . '/system.md');
        self::assertIsString($system);
        self::assertStringContainsString('### discovery-first (L2)', $system);
        self::assertStringContainsString('Do not implement during the discovery pass', $system);
    }

    public function testConsumerSkillMatchesGuidanceGapPromptContract(): void
    {
        $skill = (string) file_get_contents(dirname(__DIR__) . '/resources/skills/agent-recall-consumer/SKILL.md');
        $prompt = (new GuidanceGapPromptBuilder())->build();

        foreach (['implementation-notes.html', 'HUMAN_DECISION_REQUIRED'] as $needle) {
            self::assertStringContainsString($needle, $prompt);
            self::assertStringContainsString($needle, $skill);
        }

        self::assertStringContainsString('not a default workflow stage', $prompt);
        self::assertStringContainsString('not a default workflow stage', $skill);
        self::assertStringContainsString('do not commit it unless', $prompt);
        self::assertStringContainsString('do not commit it unless', $skill);
        self::assertStringContainsString('Do not automatically edit documentation or skills', $prompt);
        self::assertStringContainsString('Do not automatically edit docs or skills', $skill);
    }

    public function testConsumerSkillMatchesOutcomeHonestyContract(): void
    {
        $skill = (string) file_get_contents(dirname(__DIR__) . '/resources/skills/agent-recall-consumer/SKILL.md');

        $loggerFile = (new ReflectionClass(OutcomeLogger::class))->getFileName();
        self::assertIsString($loggerFile);
        self::assertStringContainsString(
            'guidance_outcomes_withheld_reason',
            (string) file_get_contents($loggerFile),
        );

        $selectionFile = (new ReflectionClass(RecallSelectionEvent::class))->getFileName();
        self::assertIsString($selectionFile);
        self::assertStringContainsString(
            'outcome_withheld_reason',
            (string) file_get_contents($selectionFile),
        );

        foreach (['guidance_outcomes_withheld_reason', 'outcome_withheld_reason'] as $field) {
            self::assertStringContainsString($field, $skill);
        }

        // Sparse judgements: an empty list is the normal case, an added row is a claim.
        self::assertStringContainsString('starts with an empty `guidance_outcomes` list', $skill);
        self::assertStringContainsString('unjudged selections are neutral', $skill);
        self::assertStringContainsString('An added `unknown` row needs a comment', $skill);
        self::assertStringContainsString('Never manufacture `not_used` or `irrelevant`', $skill);
        self::assertStringNotContainsString('Silent omission without that declared withholding fails', $skill);
    }

    public function testPackageResourcesResolvesShippedAssets(): void
    {
        self::assertSame('resources/skills', PackageResources::SKILLS);
        self::assertDirectoryExists(PackageResources::skillsRoot());
        self::assertDirectoryExists(PackageResources::consumerSkillRoot());
        self::assertFileExists(PackageResources::consumerOperatingPrompts());
        self::assertFileExists(PackageResources::consumerOperatingPromptsMetadata());
        self::assertSame(
            PackageResources::consumerOperatingPrompts(),
            BundledOperatingPromptManifest::consumer(),
        );
    }
}
