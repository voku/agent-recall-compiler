<?php

declare(strict_types=1);

namespace voku\AgentRecallCompiler\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentLearning\LearningLineageService;
use voku\AgentRecallCompiler\TaskBrief;
use voku\AgentRecallCompiler\TaskBriefParser;
use voku\AgentRecallCompiler\RecallRepository;
use voku\AgentRecallCompiler\RecallDecisionEngine;
use voku\AgentRecallCompiler\RecallPromptBuilder;
use voku\AgentRecallCompiler\OutcomeLogger;
use voku\AgentRecallCompiler\OutcomeValue;
use voku\AgentRecallCompiler\RecallGuidance;
use voku\AgentRecallCompiler\ExclusionReason;
use voku\AgentRecallCompiler\RecallRejection;
use voku\AgentRecallCompiler\RecallRetirement;
use voku\AgentRecallCompiler\RecallResult;
use voku\AgentRecallCompiler\ConstraintManifest;
use voku\AgentRecallCompiler\Compilation\FactResolver;
use voku\AgentRecallCompiler\Provider\RecallFact;
use voku\AgentLearning\RecallCompilationRecord;

final class RecallCompilerTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/recall-compiler-test-' . bin2hex(random_bytes(8));
        mkdir($this->root . '/proposals/approved', 0777, true);
        mkdir($this->root . '/proposals/applied', 0777, true);
        mkdir($this->root . '/proposals/rejected', 0777, true);
        mkdir($this->root . '/constraints/active', 0777, true);
        mkdir($this->root . '/history', 0777, true);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->root);
    }

    public function testParsesTaskBriefSuccessfully(): void
    {
        $briefPath = $this->root . '/task-brief.json';
        file_put_contents($briefPath, json_encode([
            'id' => 'ITPNG-123',
            'description' => 'Test task brief description',
            'files' => ['src/Auth.php', 'tests/AuthTest.php']
        ]));

        $parser = new TaskBriefParser();
        $brief = $parser->parseFile($briefPath);

        self::assertSame('ITPNG-123', $brief->id);
        self::assertSame('Test task brief description', $brief->description);
        self::assertSame(['src/Auth.php', 'tests/AuthTest.php'], $brief->files);
        self::assertSame([], $brief->tags);
    }

    public function testParsesTaskBriefRelevanceTags(): void
    {
        $briefPath = $this->root . '/task-brief.json';
        file_put_contents($briefPath, json_encode([
            'id' => 'ITPNG-123',
            'files' => ['modules/employee/Sync.php'],
            'tags' => ['identity', 'ldap', 'identity'],
        ]));

        $brief = (new TaskBriefParser())->parseFile($briefPath);

        self::assertSame(['identity', 'ldap'], $brief->tags);
    }

    public function testParsesApprovedSessionWorkBriefAsTaskContext(): void
    {
        $briefPath = $this->root . '/work-brief.json';
        file_put_contents($briefPath, json_encode([
            'schema_version' => '1.0',
            'task_id' => 'PROJECT-123',
            'goal' => 'Keep the changed view inside its reviewed scope.',
            'scope' => ['modules/ExampleView.php', 'tests/ExampleViewTest.php'],
            'non_goals' => ['Do not alter neighbouring modules.'],
            'validation' => ['vendor/bin/phpunit tests/ExampleViewTest.php'],
            'status' => 'approved',
            'revision' => 2,
        ], JSON_THROW_ON_ERROR));

        $brief = (new TaskBriefParser())->parseFile($briefPath);

        self::assertSame('PROJECT-123', $brief->id);
        self::assertSame('Keep the changed view inside its reviewed scope.', $brief->description);
        self::assertSame(['modules/ExampleView.php', 'tests/ExampleViewTest.php'], $brief->files);
        self::assertSame(['Do not alter neighbouring modules.'], $brief->nonGoals);
        self::assertSame(['vendor/bin/phpunit tests/ExampleViewTest.php'], $brief->validation);
        self::assertSame('approved', $brief->status);
        self::assertSame(2, $brief->revision);
    }

    public function testCompileWritesReplayableBundleFromApprovedWorkBrief(): void
    {
        file_put_contents($this->root . '/constraints/active/constraint.project.view.json', json_encode([
            'schema_version' => '1.0',
            'id' => 'constraint.project.view',
            'engine' => 'phpstan',
            'rule_identifier' => 'project.view',
            'scope' => ['modules/'],
            'validation_commands' => ['make phpstan STATIC_ANALYSE_FILES="modules/OtherView.php"'],
            'source_proposal' => 'proposal.2026-06-13.001',
            'status' => 'active',
        ], JSON_THROW_ON_ERROR));
        $briefPath = $this->root . '/work-brief.json';
        file_put_contents($briefPath, json_encode([
            'schema_version' => '1.0',
            'task_id' => 'PROJECT-123',
            'goal' => 'Update the example view.',
            'scope' => ['modules/ExampleView.php'],
            'non_goals' => ['Do not alter other views.'],
            'validation' => ['vendor/bin/phpunit tests/ExampleViewTest.php'],
            'status' => 'approved',
            'revision' => 1,
        ], JSON_THROW_ON_ERROR));

        $first = $this->root . '/bundle-first';
        $second = $this->root . '/bundle-second';
        $argv = [
            'agent-recall-compiler', 'compile', '--root', $this->root,
            '--task', 'PROJECT-123', '--task-brief', $briefPath,
            '--compilation-id', 'compilation.PROJECT-123.fixed',
        ];
        self::assertSame(0, (new \voku\AgentRecallCompiler\Cli())->run([...$argv, '--output-dir', $first]));
        self::assertSame(0, (new \voku\AgentRecallCompiler\Cli())->run([...$argv, '--output-dir', $second]));

        foreach (['recall.bundle.json', 'facts.json', 'selection-report.json', 'system.md', 'meta.json', 'validation-plan.md'] as $file) {
            self::assertSame(
                file_get_contents($first . '/' . $file),
                file_get_contents($second . '/' . $file),
                $file . ' must replay byte-for-byte for the same snapshot',
            );
        }

        $bundle = json_decode((string) file_get_contents($first . '/recall.bundle.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('approved', $bundle['task']['status']);
        self::assertSame(['modules/ExampleView.php'], $bundle['task']['files']);
        // Open Findings are a source of their own once the installed agent-learning can list them (0.27.3).
        $findings = (new \voku\AgentRecallCompiler\Provider\AgentLearningFindingProjectionSource())->isAvailable() ? ['agent-learning-findings'] : [];
        self::assertSame(
            ['agent-learning', ...$findings, 'agent-learning-notes', 'memory', 'task-context'],
            array_map(static fn (array $provider): string => $provider['manifest']['id'], $bundle['snapshot']['providers']),
        );

        $plan = (string) file_get_contents($first . '/validation-plan.md');
        self::assertStringContainsString('vendor/bin/phpunit tests/ExampleViewTest.php', $plan);
        self::assertStringNotContainsString("```bash\nmake phpstan STATIC_ANALYSE_FILES=\"modules/OtherView.php\"", $plan);
        self::assertStringContainsString('Omitted Task-External Manifest Commands', $plan);
        self::assertStringNotContainsString('Generated at', (string) file_get_contents($first . '/system.md'));
        self::assertFileExists($first . '/compilation-receipt.json');
    }

    public function testCompileIncludesScopedGitTrackedProjectDocuments(): void
    {
        mkdir($this->root . '/docs', 0777, true);
        file_put_contents($this->root . '/docs/skill.md', "# Example skill\n\nKeep the view isolated from neighbouring modules.\n");
        file_put_contents($this->root . '/documents.json', json_encode([
            'schema_version' => '1.0',
            'documents' => [[
                'id' => 'project.example-view',
                'type' => 'skill',
                'source' => 'docs/skill.md',
                'scope' => ['modules/'],
                'max_chars' => 200,
            ]],
        ], JSON_THROW_ON_ERROR));
        $briefPath = $this->root . '/work-brief.json';
        file_put_contents($briefPath, json_encode([
            'schema_version' => '1.0',
            'task_id' => 'PROJECT-123',
            'goal' => 'Update the example view.',
            'scope' => ['modules/ExampleView.php'],
            'status' => 'approved',
            'revision' => 1,
        ], JSON_THROW_ON_ERROR));
        $output = $this->root . '/document-out';

        self::assertSame(0, (new \voku\AgentRecallCompiler\Cli())->run([
            'agent-recall-compiler', 'compile', '--root', $this->root,
            '--task', 'PROJECT-123', '--task-brief', $briefPath,
            '--document-manifest', $this->root . '/documents.json',
            '--output-dir', $output, '--compilation-id', 'compilation.PROJECT-123.documents',
        ]));

        $facts = json_decode((string) file_get_contents($output . '/facts.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('document.project.example-view', $facts['facts'][0]['id']);
        self::assertSame('project_skill', $facts['facts'][0]['authority']);
        self::assertStringContainsString('Scoped Project Documents', (string) file_get_contents($output . '/system.md'));
        self::assertStringContainsString('Keep the view isolated', (string) file_get_contents($output . '/system.md'));
    }

    public function testCompileIncludesGitTrackedProjectDocumentByRelevanceTagAcrossDirectories(): void
    {
        // A second project might organize identity/LDAP code under a completely different
        // directory than the first project's modules/employee/. Tags let this document manifest
        // select the right skill regardless of that layout.
        mkdir($this->root . '/docs', 0777, true);
        file_put_contents($this->root . '/docs/identity-skill.md', "# Identity skill\n\nAlways confirm LDAP group membership before writing back.\n");
        file_put_contents($this->root . '/documents.json', json_encode([
            'schema_version' => '1.0',
            'documents' => [[
                'id' => 'project.identity-handling',
                'type' => 'skill',
                'source' => 'docs/identity-skill.md',
                'scope' => ['src/Identity/'],
                'tags' => ['identity', 'ldap'],
                'max_chars' => 200,
            ]],
        ], JSON_THROW_ON_ERROR));
        $briefPath = $this->root . '/work-brief.json';
        file_put_contents($briefPath, json_encode([
            'schema_version' => '1.0',
            'task_id' => 'PROJECT-123',
            'goal' => 'Sync employees from the directory.',
            'scope' => ['modules/employee/Sync.php'],
            'tags' => ['identity', 'ldap'],
            'status' => 'approved',
            'revision' => 1,
        ], JSON_THROW_ON_ERROR));
        $output = $this->root . '/document-tag-out';

        self::assertSame(0, (new \voku\AgentRecallCompiler\Cli())->run([
            'agent-recall-compiler', 'compile', '--root', $this->root,
            '--task', 'PROJECT-123', '--task-brief', $briefPath,
            '--document-manifest', $this->root . '/documents.json',
            '--output-dir', $output, '--compilation-id', 'compilation.PROJECT-123.document-tags',
        ]));

        $facts = json_decode((string) file_get_contents($output . '/facts.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('document.project.identity-handling', $facts['facts'][0]['id']);
        self::assertStringContainsString('LDAP group membership', (string) file_get_contents($output . '/system.md'));
    }

    public function testFactResolverUsesExplicitAuthorityAndBlocksAmbiguousEqualPrecedence(): void
    {
        $resolved = (new FactResolver())->resolve([
            new RecallFact('skill.example', 'skill', 'project_skill', 'skills/example.md', [], ['text' => 'use X'], 'policy.example'),
            new RecallFact('adr.example', 'adr', 'project_adr', 'docs/adr-1.md', [], ['text' => 'use Y'], 'policy.example'),
        ]);
        self::assertSame('adr.example', $resolved->facts[0]['id']);
        self::assertSame(['skill.example'], $resolved->decisions[0]['superseded_ids']);

        $this->expectException(\voku\AgentRecallCompiler\RecallCompilationBlockedException::class);
        $this->expectExceptionMessage('Unresolved fact conflict for "policy.ambiguous"');
        (new FactResolver())->resolve([
            new RecallFact('skill.left', 'skill', 'project_skill', 'skills/left.md', [], ['text' => 'use X'], 'policy.ambiguous'),
            new RecallFact('skill.right', 'skill', 'project_skill', 'skills/right.md', [], ['text' => 'use Y'], 'policy.ambiguous'),
        ]);
    }

    public function testCompileUsesPortableKanbanProjectionAndMapRootOverride(): void
    {
        mkdir($this->root . '/workspace/modules', 0777, true);
        file_put_contents($this->root . '/workspace/modules/ExampleView.php', "<?php\nfinal class ExampleView {}\n");
        $hash = hash_file('sha256', $this->root . '/workspace/modules/ExampleView.php');
        self::assertIsString($hash);
        file_put_contents($this->root . '/map.json', json_encode([
            'schema_version' => '2.0',
            'root' => '/var/www/html',
            'files' => [[
                'path' => 'modules/ExampleView.php',
                'sha256' => 'sha256:' . $hash,
                'namespace' => '',
                'symbols' => [[
                    'name' => 'ExampleView',
                    'fqn' => 'ExampleView',
                    'kind' => 'class',
                    'line_start' => 2,
                    'line_end' => 2,
                ]],
            ]],
        ], JSON_THROW_ON_ERROR));
        file_put_contents($this->root . '/kanban-context.json', json_encode([
            'schema_version' => '1.0',
            'task_id' => 'PROJECT-123',
            'source' => ['path' => 'todo/cards/PROJECT-123.md', 'revision' => 'sha256:card-revision'],
            'card' => [
                'title' => 'Keep the example view narrow',
                'lane' => 'READY',
                'status' => 'Selected',
                'priority' => 1,
                'next_action' => 'Compile the sealed context.',
            ],
        ], JSON_THROW_ON_ERROR));
        $briefPath = $this->root . '/work-brief.json';
        file_put_contents($briefPath, json_encode([
            'schema_version' => '1.0',
            'task_id' => 'PROJECT-123',
            'goal' => 'Update the example view.',
            'scope' => ['modules/ExampleView.php'],
            'status' => 'approved',
            'revision' => 1,
        ], JSON_THROW_ON_ERROR));
        $output = $this->root . '/portable-context-out';

        self::assertSame(0, (new \voku\AgentRecallCompiler\Cli())->run([
            'agent-recall-compiler', 'compile', '--root', $this->root,
            '--task', 'PROJECT-123', '--task-brief', $briefPath,
            '--kanban-context', $this->root . '/kanban-context.json',
            '--map-index', $this->root . '/map.json', '--map-root', $this->root . '/workspace',
            '--output-dir', $output, '--compilation-id', 'compilation.PROJECT-123.portable-context',
        ]));

        $facts = json_decode((string) file_get_contents($output . '/facts.json'), true, 512, JSON_THROW_ON_ERROR);
        $byId = [];
        foreach ($facts['facts'] as $fact) {
            $byId[$fact['id']] = $fact;
        }
        self::assertSame('READY', $byId['kanban.PROJECT-123']['payload']['card']['lane']);
        self::assertSame('ExampleView', $byId['map.file.modules/ExampleView.php']['payload']['symbols'][0]['fqn']);
        self::assertStringContainsString('Task Coordination Facts', (string) file_get_contents($output . '/system.md'));
    }

    public function testDecidesGuidanceMatchingScope(): void
    {
        $activeGuidance = [
            new RecallGuidance('g-1', 'ADD', 'skill', 'auth', ['src/Auth'], null, 'Wording 1', 'Reason 1', 'Boundary 1', ['make test'], 'approved'),
            new RecallGuidance('g-2', 'REPLACE', 'skill', 'db', ['src/Database'], 'Old', 'New', 'Reason 2', 'Boundary 2', [], 'applied'),
            new RecallGuidance('g-global', 'ADD', 'skill', 'any', ['/'], null, 'Wording global', 'Reason global', null, [], 'approved')
        ];

        $rejectedGuidance = [
            new RecallRejection('r-1', 'Contradictory', ['src/Auth'], 'ADD', 'auth-different-target')
        ];

        $outcomes = [
            [
                'task_id' => 'ITPNG-100',
                'guidance_used' => ['g-1'],
                'harmful' => ['g-1'],
                'comment' => 'Caused side effects'
            ]
        ];

        $engine = new RecallDecisionEngine();
        $task = new TaskBrief('ITPNG-123', 'Implement auth logic', ['src/Auth/OAuth.php']);

        $result = $engine->decide($task, $activeGuidance, $rejectedGuidance, $outcomes);

        // Matches g-1 (scope src/Auth covers src/Auth/OAuth.php) and g-global (scope / is global)
        self::assertCount(2, $result->selectedGuidance);
        self::assertSame('g-1', $result->selectedGuidance[0]->id);
        self::assertSame('g-global', $result->selectedGuidance[1]->id);

        // Matches rejected r-1
        self::assertCount(1, $result->selectedRejections);
        self::assertSame('r-1', $result->selectedRejections[0]->id);

        // Outcome-driven warning should trigger for g-1
        self::assertCount(1, $result->warnings);
        self::assertStringContainsString("Guidance 'g-1' was previously marked as HARMFUL in task 'ITPNG-100'. Reason: Caused side effects", $result->warnings[0]);
    }

    public function testDecidesGuidanceMatchingRelevanceTagWithoutPathOverlap(): void
    {
        // The exact cross-directory case from the architecture review: an LDAP learning
        // registered under src/Identity/ must still apply to a task touching
        // modules/employee/, because they share a declared relevance tag even though
        // neither path is a prefix of the other.
        $activeGuidance = [
            new RecallGuidance('g-ldap', 'ADD', 'skill', 'ldap-sync', ['src/Identity/'], null, 'Wording', 'Reason', null, [], 'approved', ['identity', 'ldap']),
            new RecallGuidance('g-unrelated', 'ADD', 'skill', 'billing', ['src/Billing/'], null, 'Wording', 'Reason', null, [], 'approved', ['billing']),
        ];

        $engine = new RecallDecisionEngine();
        $task = new TaskBrief('PROJECT-123', 'Sync employees from the directory', ['modules/employee/Sync.php'], tags: ['identity', 'ldap']);

        $result = $engine->decide($task, $activeGuidance, [], []);

        self::assertCount(1, $result->selectedGuidance);
        self::assertSame('g-ldap', $result->selectedGuidance[0]->id);

        $evaluated = [];
        foreach ($result->evaluatedGuidance as $item) {
            $evaluated[$item->guidanceId] = $item;
        }
        self::assertSame(\voku\AgentRecallCompiler\SelectionReason::TAG_OVERLAP, $evaluated['g-ldap']->selectionReason);
        self::assertSame([], $evaluated['g-ldap']->taskFiles);
    }

    public function testDecidesThrowsOnTargetConflict(): void
    {
        $activeGuidance = [
            new RecallGuidance('g-1', 'ADD', 'skill', 'auth', ['src/Auth'], null, 'Wording 1', 'Reason 1', 'Boundary 1', [], 'approved'),
            new RecallGuidance('g-2', 'ADD', 'skill', 'auth', ['src/Auth'], null, 'Wording 2', 'Reason 2', 'Boundary 2', [], 'approved'),
        ];

        $engine = new RecallDecisionEngine();
        $task = new TaskBrief('ITPNG-123', 'Implement auth logic', ['src/Auth/OAuth.php']);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("Conflict: Multiple active guidance items target 'auth'");
        $engine->decide($task, $activeGuidance, [], []);
    }

    public function testAppliedGuidanceCanShareProvenTargetSnapshot(): void
    {
        $content = 'new 1 and new 2';
        $hash = hash('sha256', $content);
        $items = [
            new RecallGuidance('g-1', 'REPLACE', 'skill', 'auth', ['src/Auth'], 'old 1', 'new 1', 'reason', null, [], 'applied', appliedTargetSourceRef: 'auth', appliedTargetContentHash: $hash),
            new RecallGuidance('g-2', 'REPLACE', 'skill', 'auth', ['src/Auth'], 'old 2', 'new 2', 'reason', null, [], 'applied', appliedTargetSourceRef: 'auth', appliedTargetContentHash: $hash),
        ];
        $result = (new RecallDecisionEngine())->decide(new TaskBrief('ITPNG-123', 'Auth', ['src/Auth/OAuth.php']), $items, [], [], readTaskFile: static fn (string $path): ?string => $path === 'auth' ? $content : null);
        self::assertCount(2, $result->selectedGuidance);
    }

    public function testAppliedGuidanceWithoutVerifiedCurrentWordingStillBlocks(): void
    {
        $content = 'new 1 and new 2';
        $hash = hash('sha256', $content);
        $items = [
            new RecallGuidance('g-1', 'REPLACE', 'skill', 'auth', ['src/Auth'], 'old 1', 'new 1', 'reason', null, [], 'applied', appliedTargetSourceRef: 'auth', appliedTargetContentHash: $hash),
            new RecallGuidance('g-2', 'REPLACE', 'skill', 'auth', ['src/Auth'], 'old 2', 'missing', 'reason', null, [], 'applied', appliedTargetSourceRef: 'auth', appliedTargetContentHash: $hash),
        ];
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Multiple active guidance items');
        (new RecallDecisionEngine())->decide(new TaskBrief('ITPNG-123', 'Auth', ['src/Auth/OAuth.php']), $items, [], [], readTaskFile: static fn (string $path): ?string => $path === 'auth' ? $content : null);
    }

    public function testAppliedGuidanceWithDifferentTargetSnapshotsStillBlocks(): void
    {
        $content = 'new 1 and new 2';
        $items = [
            new RecallGuidance('g-1', 'REPLACE', 'skill', 'auth', ['src/Auth'], 'old 1', 'new 1', 'reason', null, [], 'applied', appliedTargetSourceRef: 'auth', appliedTargetContentHash: hash('sha256', $content)),
            new RecallGuidance('g-2', 'REPLACE', 'skill', 'auth', ['src/Auth'], 'old 2', 'new 2', 'reason', null, [], 'applied', appliedTargetSourceRef: 'auth', appliedTargetContentHash: str_repeat('b', 64)),
        ];
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Multiple active guidance items');
        (new RecallDecisionEngine())->decide(new TaskBrief('ITPNG-123', 'Auth', ['src/Auth/OAuth.php']), $items, [], [], readTaskFile: static fn (string $path): ?string => $path === 'auth' ? $content : null);
    }

    public function testAppliedGuidanceForANamedSkillTargetCanShareItsProvenFileSnapshot(): void
    {
        // A skill is targeted by name, but the applied proof names the file the guidance was written into.
        $content = "# Unit testing\n\nnew 1\n\nnew 2\n";
        $hash = hash('sha256', $content);
        $file = 'docs/skills/unit-testing/SKILL.md';
        $items = [
            new RecallGuidance('g-1', 'ADD', 'skill', 'unit-testing', ['src/Auth'], null, 'new 1', 'reason', null, [], 'applied', appliedTargetSourceRef: $file, appliedTargetContentHash: $hash),
            new RecallGuidance('g-2', 'ADD', 'skill', 'unit-testing', ['src/Billing'], null, 'new 2', 'reason', null, [], 'applied', appliedTargetSourceRef: $file, appliedTargetContentHash: $hash),
        ];
        $result = (new RecallDecisionEngine())->decide(
            new TaskBrief('ITPNG-123', 'Auth and billing', ['src/Auth/OAuth.php', 'src/Billing/Invoice.php']),
            $items,
            [],
            [],
            readTaskFile: static fn (string $path): ?string => $path === $file ? $content : null,
        );
        self::assertCount(2, $result->selectedGuidance);
    }

    public function testAppliedGuidanceForANamedTargetWithDifferentProofFilesStillBlocks(): void
    {
        $content = 'new 1 and new 2';
        $hash = hash('sha256', $content);
        $items = [
            new RecallGuidance('g-1', 'ADD', 'skill', 'unit-testing', ['src/Auth'], null, 'new 1', 'reason', null, [], 'applied', appliedTargetSourceRef: 'docs/a/SKILL.md', appliedTargetContentHash: $hash),
            new RecallGuidance('g-2', 'ADD', 'skill', 'unit-testing', ['src/Auth'], null, 'new 2', 'reason', null, [], 'applied', appliedTargetSourceRef: 'docs/b/SKILL.md', appliedTargetContentHash: $hash),
        ];
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("Multiple active guidance items target 'unit-testing'");
        (new RecallDecisionEngine())->decide(new TaskBrief('ITPNG-123', 'Auth', ['src/Auth/OAuth.php']), $items, [], [], readTaskFile: static fn (string $path): string => $content);
    }

    public function testAppliedGuidanceForANamedTargetWhoseProofFileChangedStillBlocks(): void
    {
        $file = 'docs/skills/unit-testing/SKILL.md';
        $hash = hash('sha256', 'new 1 and new 2');
        $items = [
            new RecallGuidance('g-1', 'ADD', 'skill', 'unit-testing', ['src/Auth'], null, 'new 1', 'reason', null, [], 'applied', appliedTargetSourceRef: $file, appliedTargetContentHash: $hash),
            new RecallGuidance('g-2', 'ADD', 'skill', 'unit-testing', ['src/Auth'], null, 'new 2', 'reason', null, [], 'applied', appliedTargetSourceRef: $file, appliedTargetContentHash: $hash),
        ];
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Multiple active guidance items');
        (new RecallDecisionEngine())->decide(new TaskBrief('ITPNG-123', 'Auth', ['src/Auth/OAuth.php']), $items, [], [], readTaskFile: static fn (string $path): ?string => $path === $file ? 'new 1 and new 2, edited later' : null);
    }

    public function testAppliedGuidanceForAFileTargetWhoseProofNamesAnotherFileStillBlocks(): void
    {
        $content = 'new 1 and new 2';
        $hash = hash('sha256', $content);
        $items = [
            new RecallGuidance('g-1', 'ADD', 'file', 'docs/a.md', ['src/Auth'], null, 'new 1', 'reason', null, [], 'applied', appliedTargetSourceRef: 'docs/b.md', appliedTargetContentHash: $hash),
            new RecallGuidance('g-2', 'ADD', 'file', 'docs/a.md', ['src/Auth'], null, 'new 2', 'reason', null, [], 'applied', appliedTargetSourceRef: 'docs/b.md', appliedTargetContentHash: $hash),
        ];
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("Multiple active guidance items target 'docs/a.md'");
        (new RecallDecisionEngine())->decide(new TaskBrief('ITPNG-123', 'Auth', ['src/Auth/OAuth.php']), $items, [], [], readTaskFile: static fn (string $path): string => $content);
    }

    public function testAFileTargetWithTheProofOfAnotherFileBlocksAlsoBehindASkillTarget(): void
    {
        $content = 'new 1 and new 2';
        $hash = hash('sha256', $content);
        $items = [
            new RecallGuidance('g-1', 'ADD', 'skill', 'x', ['*'], null, 'new 1', 'reason', null, [], 'applied', appliedTargetSourceRef: 'skills/x/SKILL.md', appliedTargetContentHash: $hash),
            new RecallGuidance('g-2', 'ADD', 'file', 'x', ['src/Auth'], null, 'new 2', 'reason', null, [], 'applied', appliedTargetSourceRef: 'skills/x/SKILL.md', appliedTargetContentHash: $hash),
        ];
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("Multiple active guidance items target 'x' (g-1, g-2)");
        (new RecallDecisionEngine())->decide(new TaskBrief('ITPNG-123', 'Auth', ['src/Auth/OAuth.php']), $items, [], [], readTaskFile: static fn (string $path): string => $content);
    }

    public function testDecidesThrowsOnDirectiveConflict(): void
    {
        $activeGuidance = [
            new RecallGuidance('g-1', 'ADD', 'skill', 'auth1', ['src/Auth'], null, 'Duplicate wording', 'Reason 1', 'Boundary 1', [], 'approved'),
            new RecallGuidance('g-2', 'ADD', 'skill', 'auth2', ['src/Auth'], null, 'Duplicate wording', 'Reason 2', 'Boundary 2', [], 'approved'),
        ];

        $engine = new RecallDecisionEngine();
        $task = new TaskBrief('ITPNG-123', 'Implement auth logic', ['src/Auth/OAuth.php']);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("Conflict: Duplicate directive text detected in multiple guidance items");
        $engine->decide($task, $activeGuidance, [], []);
    }

    public function testDecidesThrowsOnContradiction(): void
    {
        $activeGuidance = [
            new RecallGuidance('g-1', 'ADD', 'skill', 'auth', ['src/Auth'], null, 'Wording 1', 'Reason 1', 'Boundary 1', [], 'approved'),
        ];
        $rejectedGuidance = [
            new RecallRejection('r-1', 'Target is bad', ['src/Auth'], 'ADD', 'auth')
        ];

        $engine = new RecallDecisionEngine();
        $task = new TaskBrief('ITPNG-123', 'Implement auth logic', ['src/Auth/OAuth.php']);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("Conflict: Selected guidance 'g-1' targets 'auth', which contradicts rejected proposal 'r-1'");
        $engine->decide($task, $activeGuidance, $rejectedGuidance, []);
    }

    public function testDecidesAllowsApprovedDeleteOfTargetWithRejectedReplace(): void
    {
        // A DELETE asserts no guidance text; it removes the target, so it cannot
        // contradict a rejected rewording of that same target.
        $activeGuidance = [
            new RecallGuidance('g-delete', 'DELETE', 'memory', 'MEMORY.md#tooling-test-isolation', ['src/Auth'], 'Old row', null, 'Row is obsolete', null, [], 'approved'),
        ];
        $rejectedGuidance = [
            new RecallRejection('r-replace', 'Rewording declined', ['src/Auth'], 'REPLACE', 'MEMORY.md#tooling-test-isolation'),
        ];

        $result = (new RecallDecisionEngine())->decide(
            new TaskBrief('ITPNG-123', 'Implement auth logic', ['src/Auth/OAuth.php']),
            $activeGuidance,
            $rejectedGuidance,
            [],
        );

        self::assertSame(['g-delete'], array_map(static fn(RecallGuidance $guidance): string => $guidance->id, $result->selectedGuidance));
        self::assertSame(['r-replace'], array_map(static fn(RecallRejection $rejection): string => $rejection->id, $result->selectedRejections));
    }

    public function testDecidesDoesNotSelectAnAppliedDeleteAsActiveGuidance(): void
    {
        // Once applied, a DELETE's target is gone and it carries no guidance text. Selecting it
        // would spend briefing budget on a placeholder and name a row that no longer exists
        // (observed in voku/agent-loop task REMOVE-INPROC-RULE, #296). It stays evaluated as
        // inactive, so the exclusion is still explainable.
        $activeGuidance = [
            new RecallGuidance('g-applied-delete', 'DELETE', 'memory', 'Tooling test isolation', ['MEMORY.md'], 'Old row', null, 'Row is obsolete', null, [], 'applied'),
            new RecallGuidance('g-pending-delete', 'DELETE', 'memory', 'Other row', ['MEMORY.md'], 'Other old row', null, 'Row is obsolete', null, [], 'approved'),
            new RecallGuidance('g-applied-replace', 'REPLACE', 'memory', 'Kept row', ['MEMORY.md'], 'Old', 'New wording', 'Clarified', null, [], 'applied'),
        ];

        $result = (new RecallDecisionEngine())->decide(
            new TaskBrief('ITPNG-123', 'Edit memory', ['MEMORY.md']),
            $activeGuidance,
            [],
            [],
        );

        self::assertSame(
            ['g-applied-replace', 'g-pending-delete'],
            array_map(static fn(RecallGuidance $guidance): string => $guidance->id, $result->selectedGuidance),
        );
        $evaluated = [];
        foreach ($result->evaluatedGuidance as $item) {
            $evaluated[$item->guidanceId] = $item;
        }
        self::assertFalse($evaluated['g-applied-delete']->selected);
        self::assertSame(ExclusionReason::INACTIVE, $evaluated['g-applied-delete']->exclusionReason);
        self::assertTrue($evaluated['g-pending-delete']->selected);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function textAssertingActions(): iterable
    {
        yield 'replace' => ['REPLACE'];
        yield 'add' => ['ADD'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('textAssertingActions')]
    public function testDecidesStillThrowsWhenTextAssertingGuidanceTargetsRejectedProposal(string $action): void
    {
        $activeGuidance = [
            new RecallGuidance('g-1', $action, 'memory', 'MEMORY.md#tooling-test-isolation', ['src/Auth'], $action === 'REPLACE' ? 'Old row' : null, 'New row', 'Reason', null, [], 'approved'),
        ];
        $rejectedGuidance = [
            new RecallRejection('r-1', 'Rewording declined', ['src/Auth'], 'REPLACE', 'MEMORY.md#tooling-test-isolation'),
        ];

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("Conflict: Selected guidance 'g-1' targets 'MEMORY.md#tooling-test-isolation', which contradicts rejected proposal 'r-1'");
        (new RecallDecisionEngine())->decide(
            new TaskBrief('ITPNG-123', 'Implement auth logic', ['src/Auth/OAuth.php']),
            $activeGuidance,
            $rejectedGuidance,
            [],
        );
    }

    public function testDecidesAllowsRejectedDuplicateOfSelectedGuidance(): void
    {
        $activeGuidance = [
            new RecallGuidance(
                'g-1',
                'ADD',
                'skill',
                'auth',
                ['src/Auth'],
                null,
                'Wording 1',
                'Reason 1',
                'Boundary 1',
                [],
                'applied',
                patternKey: 'auth.required-context'
            ),
        ];
        $rejectedGuidance = [
            new RecallRejection(
                'r-1',
                'Exact duplicate of g-1.',
                ['src/Auth'],
                'ADD',
                'auth',
                patternKey: 'auth.required-context'
            ),
        ];

        $result = (new RecallDecisionEngine())->decide(
            new TaskBrief('ITPNG-123', 'Implement auth logic', ['src/Auth/OAuth.php']),
            $activeGuidance,
            $rejectedGuidance,
            [],
        );

        self::assertSame(['g-1'], array_map(static fn(RecallGuidance $guidance): string => $guidance->id, $result->selectedGuidance));
        self::assertSame(['r-1'], array_map(static fn(RecallRejection $rejection): string => $rejection->id, $result->selectedRejections));
    }

    public function testDecidesIgnoresRejectedGuidanceOutsideTaskScope(): void
    {
        $activeGuidance = [
            new RecallGuidance('g-1', 'ADD', 'file', 'MEMORY.md', ['src/Auth'], null, 'Use the auth convention.', 'Reason 1', 'Boundary 1', [], 'approved'),
        ];
        $rejectedGuidance = [
            new RecallRejection('r-1', 'Generic advice is not durable.', ['src/Revision'], 'ADD', 'MEMORY.md'),
        ];

        $result = (new RecallDecisionEngine())->decide(
            new TaskBrief('ITPNG-123', 'Implement auth logic', ['src/Auth/OAuth.php']),
            $activeGuidance,
            $rejectedGuidance,
            [],
        );

        self::assertSame(['g-1'], array_map(static fn(RecallGuidance $guidance): string => $guidance->id, $result->selectedGuidance));
        self::assertSame([], $result->selectedRejections);
    }

    public function testDecidesThrowsOnStaleSkill(): void
    {
        $activeGuidance = [
            new RecallGuidance('g-1', 'ADD', 'skill', 'auth', ['src/Auth'], null, 'Wording 1', 'Reason 1', 'Boundary 1', [], 'candidate'),
        ];

        $engine = new RecallDecisionEngine();
        $task = new TaskBrief('ITPNG-123', 'Implement auth logic', ['src/Auth/OAuth.php']);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("Conflict: guidance 'g-1' is not approved or applied");
        $engine->decide($task, $activeGuidance, [], []);
    }

    public function testDecidesThrowsOnConstraintWithoutValidation(): void
    {
        $activeGuidance = [
            new RecallGuidance('g-1', 'ADD', 'constraint', 'auth', ['src/Auth'], null, 'Wording 1', 'Reason 1', 'Boundary 1', [], 'approved'),
        ];

        $engine = new RecallDecisionEngine();
        $task = new TaskBrief('ITPNG-123', 'Implement auth logic', ['src/Auth/OAuth.php']);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("Conflict: constraint 'g-1' exists but validation plan omits it.");
        $engine->decide($task, $activeGuidance, [], []);
    }

    public function testLegacyFileTargetTypeIsProjectedAsMemoryGuidance(): void
    {
        $activeGuidance = [
            new RecallGuidance('proposal.2026-06-12.001', 'ADD', 'file', 'MEMORY.md', ['src/Auth'], null, 'Wording 1', 'Reason 1', 'Boundary 1', [], 'applied'),
        ];

        $result = (new RecallDecisionEngine())->decide(
            new TaskBrief('ITPNG-123', 'Implement auth logic', ['src/Auth/OAuth.php']),
            $activeGuidance,
            [],
            [],
        );

        self::assertCount(1, $result->evaluatedGuidance);
        self::assertSame('memory', $result->evaluatedGuidance[0]->guidanceType->value);
    }

    public function testLoadsAndSelectsConstraintManifestByScope(): void
    {
        file_put_contents($this->root . '/constraints/active/constraint.project.auth.no-direct-session-access.json', json_encode([
            'schema_version' => '1.0',
            'id' => 'constraint.project.auth.no-direct-session-access',
            'engine' => 'phpstan',
            'rule_identifier' => 'project.auth.no-direct-session-access',
            'scope' => ['src/Auth'],
            'validation_commands' => ['vendor/bin/phpstan analyse'],
            'source_proposal' => 'proposal.2026-06-13.001',
            'status' => 'active',
        ], JSON_THROW_ON_ERROR));

        $constraints = (new RecallRepository())->loadConstraintManifests($this->root);
        $result = (new RecallDecisionEngine())->decide(
            new TaskBrief('ITPNG-123', 'Touch auth', ['src/Auth/Login.php']),
            [],
            [],
            [],
            $constraints,
        );

        self::assertCount(1, $result->selectedConstraints);
        self::assertSame('constraint.project.auth.no-direct-session-access', $result->selectedConstraints[0]->id);

        $validationPlan = (new RecallPromptBuilder())->buildValidationPlan(new TaskBrief('ITPNG-123', '', ['src/Auth/Login.php']), $result);
        self::assertStringContainsString('### PHPStan', $validationPlan);
        self::assertStringContainsString('vendor/bin/phpstan analyse', $validationPlan);
        self::assertStringContainsString('`project.auth.no-direct-session-access`', $validationPlan);
        self::assertStringContainsString('`proposal.2026-06-13.001`', $validationPlan);

        $meta = json_decode((new RecallPromptBuilder())->buildMetaJson(new TaskBrief('ITPNG-123', '', ['src/Auth/Login.php']), $result), true);
        self::assertSame('constraint.project.auth.no-direct-session-access', $meta['selected_constraints'][0]['id']);

        $draft = json_decode((new RecallPromptBuilder())->buildRecallLogDraft(new TaskBrief('ITPNG-123', '', ['src/Auth/Login.php']), $result), true);
        self::assertSame(['constraint.project.auth.no-direct-session-access'], $draft['constraints_used']);
        self::assertSame(['proposal.2026-06-13.001'], $draft['applied_proposals']);
    }

    public function testLoadsPhpcsConstraintManifestAndBuildsPhpcsValidationPlan(): void
    {
        file_put_contents($this->root . '/constraints/active/constraint.project.no-redirect-in-unit-cest.json', json_encode([
            'schema_version' => '1.0',
            'id' => 'constraint.project.no-redirect-in-unit-cest',
            'engine' => 'phpcs',
            'rule_identifier' => 'Project.Classes.NoRedirectInUnitCest.RedirectCallInUnitCest',
            'scope' => ['modules/'],
            'validation_commands' => ['make php_codesniffer STATIC_ANALYSE_FILES="modules/Example_UnitCest.php"'],
            'source_proposal' => 'proposal.2026-07-01.001',
            'status' => 'active',
        ], JSON_THROW_ON_ERROR));

        $constraints = (new RecallRepository())->loadConstraintManifests($this->root);
        $result = (new RecallDecisionEngine())->decide(
            new TaskBrief('PROJECT-123', 'Touch a unit test', ['modules/Example_UnitCest.php']),
            [],
            [],
            [],
            $constraints,
        );

        self::assertCount(1, $result->selectedConstraints);
        self::assertSame('constraint.project.no-redirect-in-unit-cest', $result->selectedConstraints[0]->id);

        $validationPlan = (new RecallPromptBuilder())->buildValidationPlan(
            new TaskBrief('PROJECT-123', '', ['modules/Example_UnitCest.php']),
            $result,
        );
        self::assertStringContainsString('### PHPCS', $validationPlan);
        self::assertStringContainsString('make php_codesniffer', $validationPlan);
    }

    public function testLoadsConstraintManifestsFromConfiguredActiveDirectory(): void
    {
        mkdir($this->root . '/active-hard-constraints', 0777, true);
        file_put_contents($this->root . '/config.json', json_encode([
            'schema_version' => '1.0',
            'active_constraints_dir' => 'active-hard-constraints',
        ], JSON_THROW_ON_ERROR));
        file_put_contents($this->root . '/active-hard-constraints/constraint.project.auth.no-direct-session-access.json', json_encode([
            'schema_version' => '1.0',
            'id' => 'constraint.project.auth.no-direct-session-access',
            'engine' => 'phpstan',
            'rule_identifier' => 'project.auth.no-direct-session-access',
            'scope' => ['src/Auth'],
            'validation_commands' => ['vendor/bin/phpstan analyse'],
            'source_proposal' => 'proposal.2026-06-13.001',
            'status' => 'active',
        ], JSON_THROW_ON_ERROR));

        $constraints = (new RecallRepository())->loadConstraintManifests($this->root);

        self::assertCount(1, $constraints);
        self::assertSame('constraint.project.auth.no-direct-session-access', $constraints[0]->id);
    }

    public function testRejectsUnknownConstraintEngine(): void
    {
        file_put_contents($this->root . '/constraints/active/constraint.bad.json', json_encode([
            'schema_version' => '1.0',
            'id' => 'constraint.bad',
            'engine' => 'magic',
            'rule_identifier' => 'project.bad',
            'scope' => ['src/'],
            'validation_commands' => ['vendor/bin/phpstan analyse'],
            'source_proposal' => 'proposal.2026-06-13.001',
            'status' => 'active',
        ], JSON_THROW_ON_ERROR));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('constraint references an unknown engine: magic');
        (new RecallRepository())->loadConstraintManifests($this->root);
    }

    public function testDecidesWarnsOnceOnUnknownRuleIdInOutcomes(): void
    {
        // Reproduces a real regression: a consumer removed a hand-written constraint manifest
        // while 137 append-only outcome records still named it, and every compile blocked with
        // "unknown rule ID" although the ID could never be selected again.
        $outcomes = [
            [
                'task_id' => 'ITPNG-100',
                'guidance_used' => ['g-unknown'],
                'harmful' => [],
            ],
            [
                'task_id' => 'ITPNG-101',
                'guidance_id' => 'g-unknown',
                'outcome' => 'not_used',
            ],
        ];

        $engine = new RecallDecisionEngine();
        $task = new TaskBrief('ITPNG-123', 'Implement auth logic', ['src/Auth/OAuth.php']);

        $result = $engine->decide($task, [], [], $outcomes);

        self::assertSame([], $result->selectedGuidance);
        self::assertSame(
            ["Outcome history references unknown rule ID 'g-unknown' (2 record(s)); it is no longer active, removed or retired guidance and is ignored."],
            $result->warnings,
        );
    }

    public function testDecidesDoesNotBlockOnHistoricalOutcomeReferencingRetiredProposal(): void
    {
        // Reproduces a real regression: once a proposal is retired (voku/agent-learning 0.7.0
        // ProposalStatus::RETIRED), it disappears from activeGuidance, but a historical outcome
        // recorded while it was still applied legitimately still references its ID. Without
        // telling the engine about retired IDs, every later compile blocked with "unknown rule ID"
        // even though nothing about the task or the guidance itself was actually wrong.
        $outcomes = [
            [
                'task_id' => 'ITPNG-100',
                'guidance_used' => ['proposal.2026-06-13.002'],
                'applied_proposals' => ['proposal.2026-06-13.002'],
                'selected' => ['proposal.2026-06-13.002'],
                'helpful' => ['proposal.2026-06-13.002'],
                'harmful' => [],
            ],
        ];

        $engine = new RecallDecisionEngine();
        $task = new TaskBrief('ITPNG-123', 'Implement auth logic', ['src/Auth/OAuth.php']);
        $retiredProposals = [
            new RecallRetirement('proposal.2026-06-13.002', 'Fully captured in the target skill.', [], 'ADD', null),
        ];

        $result = $engine->decide($task, [], [], $outcomes, [], $retiredProposals);

        self::assertSame([], $result->selectedGuidance);
    }

    public function testDecidesBlocksOnGuidanceContradictingRetiredProposalTarget(): void
    {
        $activeGuidance = [
            new RecallGuidance('g-new', 'ADD', 'skill', 'itp-php-data-access', ['src/Auth'], null, 'Wording', 'Reason', 'Boundary', ['make test'], 'approved'),
        ];
        $retiredProposals = [
            new RecallRetirement('proposal.2026-06-13.002', 'Constraint stopped being true after the migration.', ['src/Auth'], 'REPLACE', 'itp-php-data-access'),
        ];

        $engine = new RecallDecisionEngine();
        $task = new TaskBrief('ITPNG-123', 'Implement auth logic', ['src/Auth/OAuth.php']);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("Conflict: Selected guidance 'g-new' targets 'itp-php-data-access', which contradicts retired proposal 'proposal.2026-06-13.002' (Retirement reason: Constraint stopped being true after the migration.).");
        $engine->decide($task, $activeGuidance, [], [], [], $retiredProposals);
    }

    public function testDifferentTaskFilesDoNotMakeSharedGuidanceTargetAConflict(): void
    {
        $guidance = [new RecallGuidance('active', 'ADD', 'memory', 'MEMORY.md', ['lib/systems/'], null, 'DTO guidance', 'Reason', 'Boundary', [], 'applied')];
        $retired = [new RecallRetirement('retired', 'Moved to skill.', ['smarty/templates/'], 'ADD', 'MEMORY.md')];
        $rejected = [new RecallRejection('rejected', 'Rejected.', ['smarty/templates/'], 'ADD', 'MEMORY.md')];
        $task = new TaskBrief('TASK-1', 'Change both layers', ['lib/systems/Type.php', 'smarty/templates/type.tpl']);

        $result = (new RecallDecisionEngine())->decide($task, $guidance, $rejected, [], [], $retired);

        self::assertSame(['active'], array_map(static fn (RecallGuidance $g): string => $g->id, $result->selectedGuidance));
        self::assertCount(1, $result->selectedRejections);
    }

    public function testDifferentTaskFilesDoNotMakeASharedSkillTargetAConflict(): void
    {
        // A skill is addressed by name, but it is one SKILL.md document holding unrelated guidance like MEMORY.md.
        $guidance = [new RecallGuidance('active', 'ADD', 'skill', 'unit-testing', ['src/Auth/'], null, 'Isolate static caches', 'Reason', 'Boundary', [], 'applied', patternKey: 'test.static.cache')];
        $rejected = [new RecallRejection('rejected', 'Superseded by another wording.', ['migrations/'], 'ADD', 'unit-testing', patternKey: 'test.temporary.table')];
        $retired = [new RecallRetirement('retired', 'Retired for cause.', ['migrations/'], 'ADD', 'unit-testing')];
        $task = new TaskBrief('TASK-1', 'Change auth and add a migration', ['src/Auth/User.php', 'migrations/20260101_add_column.php']);

        $result = (new RecallDecisionEngine())->decide($task, $guidance, $rejected, [], [], $retired);

        self::assertSame(['active'], array_map(static fn (RecallGuidance $g): string => $g->id, $result->selectedGuidance));
        self::assertCount(1, $result->selectedRejections);
    }

    public function testSharedSkillTargetStillBlocksOnTheSameTaskFile(): void
    {
        $guidance = [new RecallGuidance('active', 'ADD', 'skill', 'unit-testing', ['src/'], null, 'Guidance', 'Reason', 'Boundary', [], 'applied')];
        $rejected = [new RecallRejection('rejected', 'Rejected.', ['src/Auth/'], 'ADD', 'unit-testing')];
        $task = new TaskBrief('TASK-1', 'Change auth', ['src/Auth/User.php']);

        $this->expectExceptionMessage("contradicts rejected proposal 'rejected'");
        (new RecallDecisionEngine())->decide($task, $guidance, $rejected, [], []);
    }

    public function testSharedSkillTargetKeepsConflictWhenTagsOverlap(): void
    {
        $guidance = [new RecallGuidance('active', 'ADD', 'skill', 'unit-testing', ['src/'], null, 'Guidance', 'Reason', 'Boundary', [], 'applied', ['auth'])];
        $retired = [new RecallRetirement('retired', 'Retired for cause.', ['templates/'], 'ADD', 'unit-testing')];
        $task = new TaskBrief('TASK-1', 'Change auth', ['src/User.php', 'templates/user.tpl'], tags: ['auth']);

        $this->expectExceptionMessage("contradicts retired proposal 'retired'");
        (new RecallDecisionEngine())->decide($task, $guidance, [], [], [], $retired);
    }

    public function testSharedMarkdownTargetStillBlocksOnTheSameTaskFile(): void
    {
        $guidance = [new RecallGuidance('active', 'ADD', 'memory', 'MEMORY.md', ['src/'], null, 'Guidance', 'Reason', 'Boundary', [], 'applied')];
        $retired = [new RecallRetirement('retired', 'Retired for cause.', ['src/Auth/'], 'ADD', 'MEMORY.md')];
        $task = new TaskBrief('TASK-1', 'Change auth', ['src/Auth/User.php']);

        $this->expectExceptionMessage("contradicts retired proposal 'retired'");
        (new RecallDecisionEngine())->decide($task, $guidance, [], [], [], $retired);
    }

    public function testDistinctRetiredPatternOnTheSameTaskFileDoesNotBlockSharedDocument(): void
    {
        mkdir($this->root . '/proposals/retired');
        file_put_contents($this->root . '/proposals/retired/retired.json', json_encode([
            'id' => 'retired',
            'status' => 'retired',
            'action' => 'ADD',
            'target_type' => 'memory',
            'target' => 'MEMORY.md',
            'scope' => ['src/Forms/Submit.php'],
            'pattern_key' => 'form.check_only',
            'reason' => 'Already captured in the canonical document.',
        ], JSON_THROW_ON_ERROR));
        $retired = (new RecallRepository())->loadRetiredProposals($this->root);
        $guidance = [
            new RecallGuidance('active', 'ADD', 'memory', 'MEMORY.md', ['src/'], null, 'Use status ranges', 'Reason', 'Boundary', [], 'applied', patternKey: 'status.value_ranges'),
        ];
        $task = new TaskBrief('TASK-1', 'Change form validation', ['src/Forms/Submit.php']);

        $result = (new RecallDecisionEngine())->decide($task, $guidance, [], [], [], $retired);

        self::assertSame($guidance, $result->selectedGuidance);
    }

    public function testSameRetiredPatternOnTheSameTaskFileStillBlocksSharedDocument(): void
    {
        $guidance = [
            new RecallGuidance('active', 'ADD', 'memory', 'MEMORY.md', ['src/'], null, 'Current wording', 'Reason', 'Boundary', [], 'applied', patternKey: 'form.check_only'),
        ];
        $retired = [
            new RecallRetirement('retired', 'Retired for cause.', ['src/Forms/Submit.php'], 'ADD', 'MEMORY.md', patternKey: 'form.check_only'),
        ];
        $task = new TaskBrief('TASK-1', 'Change form validation', ['src/Forms/Submit.php']);

        $this->expectExceptionMessage("contradicts retired proposal 'retired'");
        (new RecallDecisionEngine())->decide($task, $guidance, [], [], [], $retired);
    }

    public function testSharedTagKeepsConflictEvenWhenTaskFilesDiffer(): void
    {
        $guidance = [new RecallGuidance('active', 'ADD', 'memory', 'MEMORY.md', ['src/'], null, 'Guidance', 'Reason', 'Boundary', [], 'applied', ['auth'])];
        $retired = [new RecallRetirement('retired', 'Retired for cause.', ['templates/'], 'ADD', 'MEMORY.md')];
        $task = new TaskBrief('TASK-1', 'Change auth', ['src/User.php', 'templates/user.tpl'], tags: ['auth']);

        $this->expectExceptionMessage("contradicts retired proposal 'retired'");
        (new RecallDecisionEngine())->decide($task, $guidance, [], [], [], $retired);
    }

    public function testDecidesSelectsGuidanceThatSupersedesARetiredProposalOnTheSameTarget(): void
    {
        // Replacing a memory row retires the old proposal with superseded_by pointing at its
        // successor. Treating that retirement as a contradiction blocked the successor forever.
        $activeGuidance = [
            new RecallGuidance('g-new', 'REPLACE', 'memory', 'memory.auth_rule', ['src/Auth'], 'Old wording', 'New wording', 'Reason', 'Boundary', ['make test'], 'applied'),
        ];
        $retiredProposals = [
            new RecallRetirement('g-old', 'Superseded by g-new.', ['src/Auth'], 'REPLACE', 'memory.auth_rule', [], 'g-new'),
            new RecallRetirement('g-older', 'Superseded by g-new.', ['src/Auth'], 'ADD', 'memory.auth_rule', [], 'g-new'),
        ];

        $engine = new RecallDecisionEngine();
        $task = new TaskBrief('ITPNG-123', 'Implement auth logic', ['src/Auth/OAuth.php']);

        $result = $engine->decide($task, $activeGuidance, [], [], [], $retiredProposals);

        self::assertSame(['g-new'], array_map(static fn (RecallGuidance $g): string => $g->id, $result->selectedGuidance));
    }

    public function testDecidesAllowsApprovedDeleteOfTargetWithRetiredReplace(): void
    {
        // A DELETE removes the target and asserts no guidance text, so a REPLACE of that
        // target that was retired earlier cannot be contradicted by it (agent-loop
        // REMOVE-INPROC-RULE: deleting a MEMORY.md row blocked every task touching MEMORY.md).
        $activeGuidance = [
            new RecallGuidance('g-delete', 'DELETE', 'memory', 'memory.auth_rule', ['src/Auth'], 'Old wording', null, 'Reason', 'Boundary', ['make test'], 'approved'),
        ];
        $retiredProposals = [
            new RecallRetirement('g-old', 'Superseded by a static constraint.', ['src/Auth'], 'REPLACE', 'memory.auth_rule', [], 'constraint-x'),
        ];

        $engine = new RecallDecisionEngine();
        $task = new TaskBrief('ITPNG-123', 'Implement auth logic', ['src/Auth/OAuth.php']);

        $result = $engine->decide($task, $activeGuidance, [], [], [], $retiredProposals);

        self::assertSame(['g-delete'], array_map(static fn (RecallGuidance $g): string => $g->id, $result->selectedGuidance));
    }

    public function testDecidesStillBlocksWhenTheRetirementNamesADifferentSuccessor(): void
    {
        $activeGuidance = [
            new RecallGuidance('g-new', 'REPLACE', 'memory', 'memory.auth_rule', ['src/Auth'], 'Old wording', 'New wording', 'Reason', 'Boundary', ['make test'], 'applied'),
        ];
        $retiredProposals = [
            new RecallRetirement('g-old', 'Superseded by g-other.', ['src/Auth'], 'REPLACE', 'memory.auth_rule', [], 'g-other'),
        ];

        $engine = new RecallDecisionEngine();
        $task = new TaskBrief('ITPNG-123', 'Implement auth logic', ['src/Auth/OAuth.php']);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("Conflict: Selected guidance 'g-new' targets 'memory.auth_rule', which contradicts retired proposal 'g-old'");
        $engine->decide($task, $activeGuidance, [], [], [], $retiredProposals);
    }

    public function testPromptBuilderFormatsOutputs(): void
    {
        $task = new TaskBrief('ITPNG-123', 'Task description', ['src/Auth/OAuth.php']);
        $memory = "Keep repository tidy.";
        
        $selectedGuidance = [
            new RecallGuidance('g-1', 'ADD', 'skill', 'auth', ['src/Auth'], null, 'Wording 1', 'Reason 1', 'Boundary 1', ['make test'], 'approved')
        ];
        $selectedRejections = [
            new RecallRejection('r-1', 'Contradictory', ['src/Auth'], 'ADD', 'auth')
        ];
        $warnings = ["Guidance g-1 was previously harmful."];
        
        $result = new \voku\AgentRecallCompiler\RecallResult($selectedGuidance, $selectedRejections, $warnings);
        $builder = new RecallPromptBuilder();

        $systemMd = $builder->buildSystemMd($task, $memory, $result);
        self::assertStringContainsString('# L2 Meta-Prompt Briefing for Task: ITPNG-123', $systemMd);
        self::assertStringContainsString('## Repository Global Memory (`MEMORY.md`)', $systemMd);
        self::assertStringContainsString('Keep repository tidy.', $systemMd);
        self::assertStringContainsString('### Guidance: g-1', $systemMd);
        self::assertStringContainsString('Wording 1', $systemMd);
        self::assertStringContainsString('## Past Rejected Proposals (Warnings)', $systemMd);
        self::assertStringContainsString('Reason for Rejection**: *Contradictory*', $systemMd);

        $metaJson = $builder->buildMetaJson($task, $result);
        $metaData = json_decode($metaJson, true);
        self::assertSame('ITPNG-123', $metaData['task_id']);
        self::assertSame(['g-1'], $metaData['selected_guidance']);

        $validationPlan = $builder->buildValidationPlan($task, $result);
        self::assertStringContainsString('## Guidance: g-1', $validationPlan);
        self::assertStringContainsString('- make test', $validationPlan);

        $recallLog = $builder->buildRecallLogDraft($task, $result);
        $logData = json_decode($recallLog, true);
        self::assertSame('ITPNG-123', $logData['task_id']);
        self::assertSame(['g-1'], $logData['applied_proposals']);
        self::assertSame([], $logData['helpful']);
        self::assertSame([], $logData['guidance_outcomes']);
        self::assertStringContainsString('unjudged selections are neutral', $logData['comment']);
    }

    public function testOutcomeStatsSeparateSelectionFromUsefulness(): void
    {
        $activeGuidance = [
            new RecallGuidance('g-1', 'ADD', 'skill', 'auth', ['src/Auth'], null, 'Wording 1', 'Reason 1', 'Boundary 1', ['make test'], 'approved'),
        ];
        $outcomes = [
            [
                'task_id' => 'ITPNG-100',
                'selected' => ['g-1'],
                'helpful' => [],
                'irrelevant' => ['g-1'],
                'harmful' => [],
                'result' => 'successful',
            ],
            [
                'task_id' => 'ITPNG-101',
                'selected' => ['g-1'],
                'helpful' => ['g-1'],
                'irrelevant' => [],
                'harmful' => [],
                'result' => 'violation_detected',
            ],
        ];

        $result = (new RecallDecisionEngine())->decide(
            new TaskBrief('ITPNG-123', 'Implement auth logic', ['src/Auth/OAuth.php']),
            $activeGuidance,
            [],
            $outcomes,
        );

        self::assertSame([
            'selected_count' => 2,
            'helpful_count' => 1,
            'irrelevant_count' => 1,
            'harmful_count' => 0,
            'violation_detected_count' => 1,
        ], $result->outcomeStats['g-1']);

        $systemMd = (new RecallPromptBuilder())->buildSystemMd(new TaskBrief('ITPNG-123', '', ['src/Auth/OAuth.php']), '', $result);
        self::assertStringContainsString('selected=2, helpful=1, irrelevant=1, harmful=0, violation_detected=1', $systemMd);
    }

    public function testIrrelevantOutcomeRemainsUsageDataWithoutCreatingTaskWarning(): void
    {
        $constraint = new ConstraintManifest(
            'constraint.project.noDirectGroupRename',
            'phpstan',
            'project.noDirectGroupRename',
            ['modules/'],
            ['make phpstan STATIC_ANALYSE_FILES="modules/m365/Example.php"'],
            'proposal.2026-07-01.001',
            'active',
        );
        $result = (new RecallDecisionEngine())->decide(
            new TaskBrief('PROJECT-123', 'Change an M365 module', ['modules/m365/Example.php']),
            [],
            [],
            [[
                'guidance_id' => 'constraint.project.noDirectGroupRename',
                'outcome' => 'irrelevant',
                'task_id' => 'm365-entra-app-request',
            ]],
            [$constraint],
        );

        self::assertSame([], $result->warnings);
        self::assertSame(1, $result->outcomeStats['constraint.project.noDirectGroupRename']['irrelevant_count']);

        $systemMd = (new RecallPromptBuilder())->buildSystemMd(
            new TaskBrief('PROJECT-123', '', ['modules/m365/Example.php']),
            '',
            $result,
        );
        self::assertStringNotContainsString('Outcome-Driven Warnings', $systemMd);
        self::assertStringContainsString('selected=1, helpful=0, irrelevant=1, harmful=0, violation_detected=0', $systemMd);
    }

    public function testPromptBuilderIncludesHardConstraintExecutionContract(): void
    {
        $task = new TaskBrief('ITPNG-123', 'Modify inline rendering', ['modules/admin/SystemSession/SystemSessionView.php']);
        $constraint = new ConstraintManifest(
            'constraint.project.inlineTemplate.renderData',
            'phpstan',
            'project.inlineTemplate.renderData',
            ['lib/application/view/', 'modules/'],
            ['make phpstan STATIC_ANALYSE_FILES="modules/admin/SystemSession/SystemSessionView.php"'],
            'proposal.2026-06-13.003',
            'active',
        );
        $result = new RecallResult([], [], [], [$constraint]);

        $systemMd = (new RecallPromptBuilder())->buildSystemMd($task, '', $result);

        self::assertStringContainsString('## Selected Hard Constraints', $systemMd);
        self::assertStringContainsString('Do not stop at prose, summaries, or recommendations', $systemMd);
        self::assertStringContainsString('### Constraint: constraint.project.inlineTemplate.renderData', $systemMd);
        self::assertStringContainsString('- **Engine**: PHPStan', $systemMd);
        self::assertStringContainsString('- **Rule identifier**: `project.inlineTemplate.renderData`', $systemMd);
        self::assertStringContainsString('make phpstan STATIC_ANALYSE_FILES="modules/admin/SystemSession/SystemSessionView.php"', $systemMd);
    }

    public function testOutcomeLoggerLogsOutcomeDraftSuccessfully(): void
    {
        // Setup proposals in directory
        $proposalData = [
            'id' => 'proposal.2026-06-08.001',
            'action' => 'ADD',
            'target_type' => 'skill',
            'target' => 'auth',
            'scope' => ['src/Auth'],
            'status' => 'approved'
        ];
        file_put_contents($this->root . '/proposals/approved/proposal.2026-06-08.001.json', json_encode($proposalData));

        $draftPath = $this->root . '/recall-log.draft.json';
        file_put_contents($draftPath, json_encode([
            'task_id' => 'ITPNG-123',
            'session' => 'session_123',
            'guidance_used' => ['proposal.2026-06-08.001'],
            'applied_proposals' => ['proposal.2026-06-08.001'],
            'helpful' => ['proposal.2026-06-08.001'],
            'irrelevant' => [],
            'harmful' => [],
            'comment' => 'It worked well'
        ]));

        $logger = new OutcomeLogger();
        $outcomeId = $logger->log($this->root, $draftPath, 'lars', 'commit_abc123');

        self::assertFileExists($this->root . '/history/outcomes.jsonl');
        $outcomesContent = file_get_contents($this->root . '/history/outcomes.jsonl');
        self::assertIsString($outcomesContent);
        
        $outcome = json_decode($outcomesContent, true);
        self::assertSame($outcomeId, $outcome['id']);
        self::assertSame('ITPNG-123', $outcome['task_id']);
        self::assertSame('lars', $outcome['actor']);
        self::assertSame('commit_abc123', $outcome['commit']);
        self::assertSame('It worked well', $outcome['comment']);
        self::assertSame('successful', $outcome['result']);
    }

    public function testOutcomeLoggerThrowsOnInvalidGuidanceReference(): void
    {
        $draftPath = $this->root . '/recall-log.draft.json';
        file_put_contents($draftPath, json_encode([
            'task_id' => 'ITPNG-123',
            'session' => 'session_123',
            'guidance_used' => ['non_existent_proposal'],
            'applied_proposals' => [],
            'helpful' => [],
            'irrelevant' => [],
            'harmful' => []
        ]));

        $logger = new OutcomeLogger();
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("referenced guidance 'non_existent_proposal' does not exist");
        $logger->log($this->root, $draftPath, 'lars', 'commit_abc123');
    }

    public function testOutcomeLoggerRequiresExplicitFeedbackForSelectedGuidance(): void
    {
        $proposalData = [
            'id' => 'proposal.2026-06-08.001',
            'action' => 'ADD',
            'target_type' => 'skill',
            'target' => 'auth',
            'scope' => ['src/Auth'],
            'status' => 'approved'
        ];
        file_put_contents($this->root . '/proposals/approved/proposal.2026-06-08.001.json', json_encode($proposalData));

        $draftPath = $this->root . '/recall-log.draft.json';
        file_put_contents($draftPath, json_encode([
            'task_id' => 'ITPNG-123',
            'session' => 'session_123',
            'guidance_used' => ['proposal.2026-06-08.001'],
            'selected' => ['proposal.2026-06-08.001'],
            'applied_proposals' => ['proposal.2026-06-08.001'],
            'helpful' => [],
            'irrelevant' => [],
            'harmful' => [],
        ]));

        $logger = new OutcomeLogger();
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("selected guidance 'proposal.2026-06-08.001' must be marked helpful, irrelevant, or harmful");
        $logger->log($this->root, $draftPath, 'lars', 'commit_abc123');
    }

    public function testOutcomeLoggerThrowsOnInvalidResult(): void
    {
        $draftPath = $this->root . '/recall-log.draft.json';
        file_put_contents($draftPath, json_encode([
            'task_id' => 'ITPNG-123',
            'session' => 'session_123',
            'guidance_used' => [],
            'applied_proposals' => [],
            'helpful' => [],
            'irrelevant' => [],
            'harmful' => [],
            'result' => 'incredible'
        ]));

        $logger = new OutcomeLogger();
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("unsupported outcome result value in draft");
        $logger->log($this->root, $draftPath, 'lars', 'commit_abc123');
    }


    public function testCompileAllowsEmptyGuidanceSelection(): void
    {
        $fixtureRoot = $this->emptyGuidanceFixtureRoot();
        $outputDir = $this->root . '/empty-guidance-out';

        $exitCode = (new \voku\AgentRecallCompiler\Cli())->run([
            'agent-recall-compiler',
            'compile',
            '--root',
            $this->root,
            '--task-brief',
            $fixtureRoot . '/task-brief.json',
            '--output-dir',
            $outputDir,
            '--compilation-id',
            'compilation.dogfood-empty-guidance.2026-06-18.001',
        ]);

        self::assertSame(0, $exitCode);

        $meta = json_decode((string)file_get_contents($outputDir . '/meta.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('1.0', $meta['schema_version']);
        self::assertSame('compilation.dogfood-empty-guidance.2026-06-18.001', $meta['compilation_id']);
        self::assertSame('dogfood-empty-guidance', $meta['task_id']);
        self::assertSame(['README.md', 'src/NoMatchingScope.php'], $meta['task_files']);
        self::assertSame([], $meta['selected_guidance']);
        self::assertSame([], $meta['evaluated_guidance']);
        self::assertSame([], $meta['selected_constraints']);
        self::assertSame([], $meta['selected_rejections']);
        self::assertSame([], $meta['outcome_stats']);
        self::assertSame([], $meta['warnings']);

        $systemMd = (string)file_get_contents($outputDir . '/system.md');
        self::assertStringContainsString("No active task-specific guidance matched this task's scope.", $systemMd);
        self::assertStringNotContainsString('guidance_id = "none"', $systemMd);

        $validationPlan = (string)file_get_contents($outputDir . '/validation-plan.md');
        self::assertStringContainsString('No task-specific validation commands were registered for the matching guidance.', $validationPlan);
        self::assertStringNotContainsString('phpunit', $validationPlan);
        self::assertStringNotContainsString('phpstan', $validationPlan);
    }

    public function testOutcomeDraftAllowsEmptyGuidanceSelection(): void
    {
        $outputDir = $this->compileEmptyGuidanceFixture();

        $draft = json_decode((string)file_get_contents($outputDir . '/recall-log.draft.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('1.0', $draft['schema_version']);
        self::assertSame('compilation.dogfood-empty-guidance.2026-06-18.001', $draft['compilation_id']);
        self::assertSame('dogfood-empty-guidance', $draft['task_id']);
        self::assertSame([], $draft['evaluated_guidance']);
        self::assertSame([], $draft['guidance_outcomes']);
        // The event path never reads the legacy outcome-record fields.
        foreach (['id', 'session', 'guidance_used', 'constraints_used', 'applied_proposals', 'selected', 'applied', 'helpful', 'irrelevant', 'harmful', 'result'] as $legacyField) {
            self::assertArrayNotHasKey($legacyField, $draft);
        }

        // The comment lists the allowed outcome values; no field may use one.
        unset($draft['comment']);
        self::assertStringNotContainsString('none', json_encode($draft, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('not_used', json_encode($draft, JSON_THROW_ON_ERROR));
    }

    public function testCompilePrintsTheLogOutcomeCommandThatCompletesTheDraft(): void
    {
        $outputDir = $this->root . '/handoff out';
        $process = proc_open(
            [
                PHP_BINARY,
                dirname(__DIR__) . '/bin/agent-recall-compiler',
                'compile',
                '--root',
                $this->root,
                '--task-brief',
                $this->emptyGuidanceFixtureRoot() . '/task-brief.json',
                '--output-dir',
                $outputDir,
                '--operating-prompt-source',
                'bundled',
                '--operating-prompt',
                '{"id":"discovery-first","arguments":{}}',
            ],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        $stdout = (string)stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process));

        self::assertStringContainsString(
            "- recall-log.draft.json\n"
            . "After implementation and validation, complete the draft and log it:\n"
            . '  vendor/bin/agent-recall-compiler log-outcome --root=' . $this->root
            . ' --draft=' . escapeshellarg($outputDir . '/recall-log.draft.json') . " --by <actor> --commit <sha>\n"
            . "  <actor>: who did the work (agent or human name)\n"
            . "  <sha>: the commit the outcome describes, or working-tree\n",
            $stdout,
        );
    }

    public function testLogOutcomeDoesNotCreateGuidanceEventsForEmptySelection(): void
    {
        $outputDir = $this->compileEmptyGuidanceFixture();
        $draftPath = $outputDir . '/recall-log.draft.json';

        $result = (new OutcomeLogger())->log($this->root, $draftPath, 'dogfood-agent', 'commit_empty_guidance');

        self::assertSame('compilation.dogfood-empty-guidance.2026-06-18.001', $result);
        self::assertFileDoesNotExist($this->root . '/history/recall-selections.jsonl');
        self::assertFileDoesNotExist($this->root . '/history/outcomes.jsonl');
    }

    public function testDuplicateEmptyGuidanceCloseOutDoesNotAppendDuplicateEvents(): void
    {
        $outputDir = $this->compileEmptyGuidanceFixture();
        $draftPath = $outputDir . '/recall-log.draft.json';
        $logger = new OutcomeLogger();

        self::assertSame('compilation.dogfood-empty-guidance.2026-06-18.001', $logger->log($this->root, $draftPath, 'dogfood-agent', 'commit_empty_guidance'));
        $logger->log($this->root, $draftPath, 'dogfood-agent', 'commit_empty_guidance');

        self::assertFileDoesNotExist($this->root . '/history/recall-selections.jsonl');
        self::assertFileDoesNotExist($this->root . '/history/outcomes.jsonl');
    }

    public function testCompileCommandUsesCallerSuppliedCompilationId(): void
    {
        $this->writeProposal('proposal.2026-06-18.001', 'skill', ['src/Auth']);
        $this->prepareLearningLineageFixture();
        $outputDir = $this->root . '/out';

        $exitCode = (new \voku\AgentRecallCompiler\Cli())->run([
            'agent-recall-compiler',
            'compile',
            '--root',
            $this->root,
            '--task',
            'PROJECT-123',
            '--description',
            'Touch auth',
            '--file',
            'src/Auth/UserService.php',
            '--output-dir',
            $outputDir,
            '--compilation-id',
            'compilation.PROJECT-123.2026-06-18.001',
        ]);

        self::assertSame(0, $exitCode);
        $meta = json_decode((string)file_get_contents($outputDir . '/meta.json'), true);
        self::assertSame('compilation.PROJECT-123.2026-06-18.001', $meta['compilation_id']);
        self::assertSame(['src/Auth/UserService.php'], $meta['task_files']);
        self::assertArrayHasKey('system.md', $meta['output_hashes']);

        $draft = json_decode((string)file_get_contents($outputDir . '/recall-log.draft.json'), true);
        self::assertSame('compilation.PROJECT-123.2026-06-18.001', $draft['compilation_id']);
        // Selections are listed for the session; judgements start empty.
        self::assertContains('proposal.2026-06-18.001', array_column($draft['evaluated_guidance'], 'guidance_id'));
        self::assertSame([], $draft['guidance_outcomes']);
    }

    public function testCompileCommandGeneratesCompilationIdWhenOmitted(): void
    {
        $this->writeProposal('proposal.2026-06-18.001', 'skill', ['src/Auth']);
        $this->prepareLearningLineageFixture();
        $outputDir = $this->root . '/out-generated';

        $exitCode = (new \voku\AgentRecallCompiler\Cli())->run([
            'agent-recall-compiler',
            'compile',
            '--root',
            $this->root,
            '--task',
            'PROJECT-123',
            '--file',
            'src/Auth/UserService.php',
            '--output-dir',
            $outputDir,
        ]);

        self::assertSame(0, $exitCode);
        $meta = json_decode((string)file_get_contents($outputDir . '/meta.json'), true);
        self::assertIsString($meta['compilation_id']);
        self::assertStringStartsWith('compilation.PROJECT-123.', $meta['compilation_id']);
    }

    public function testDecisionRecordsEvaluatedGuidanceDeterministicallyWithReasons(): void
    {
        $activeGuidance = [
            new RecallGuidance('skill.z', 'ADD', 'skill', 'z', ['src/Z'], null, 'Z', 'Reason', 'Boundary', [], 'approved'),
            new RecallGuidance('skill.a', 'ADD', 'skill', 'a', ['src/Auth'], null, 'A', 'Reason', 'Boundary', [], 'approved'),
            new RecallGuidance('skill.global', 'ADD', 'skill', 'global', ['/'], null, 'G', 'Reason', 'Boundary', [], 'approved'),
        ];

        $result = (new RecallDecisionEngine())->decide(
            new TaskBrief('PROJECT-123', 'Touch auth', ['src/Auth/UserService.php']),
            $activeGuidance,
            [],
            [],
        );

        self::assertSame(['skill.a', 'skill.global', 'skill.z'], array_map(static fn($g) => $g->guidanceId, $result->evaluatedGuidance));
        self::assertTrue($result->evaluatedGuidance[0]->selected);
        self::assertSame('scope_overlap', $result->evaluatedGuidance[0]->selectionReason?->value);
        self::assertSame('global', $result->evaluatedGuidance[1]->selectionReason?->value);
        self::assertFalse($result->evaluatedGuidance[2]->selected);
        self::assertSame('no_scope_overlap', $result->evaluatedGuidance[2]->exclusionReason?->value);
    }

    public function testOutcomeLoggerAppendsSelectionAndOutcomeEvents(): void
    {
        $this->writeProposal('proposal.2026-06-18.001', 'skill', ['src/Auth']);
        $draftPath = $this->buildEventDraft('compilation.PROJECT-123.2026-06-18.001');
        $draft = json_decode((string)file_get_contents($draftPath), true);
        $draft['guidance_outcomes'][0]['applied'] = true;
        $draft['guidance_outcomes'][0]['outcome'] = 'helpful';
        $draft['guidance_outcomes'][0]['comment'] = 'Prevented direct session access.';
        $draft['guidance_outcomes'][0]['attribution'] = ['seen_before_decision' => true, 'also_prescribed_by' => ['skill']];
        file_put_contents($draftPath, json_encode($draft, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

        $result = (new OutcomeLogger())->log($this->root, $draftPath, 'Lars Moelleken', 'abc1234');

        self::assertSame('compilation.PROJECT-123.2026-06-18.001', $result);
        $selectionEvents = $this->selectionEvents();
        $outcomeEvents = $this->jsonlRecords($this->root . '/history/outcomes.jsonl');

        self::assertCount(1, $selectionEvents);
        self::assertSame('proposal.2026-06-18.001', $selectionEvents[0]['guidance_id']);
        self::assertSame('scope_overlap', $selectionEvents[0]['selection_reason']);

        self::assertCount(1, $outcomeEvents);
        self::assertStringStartsWith('guidance-outcome.', $outcomeEvents[0]['id']);
        self::assertSame('helpful', $outcomeEvents[0]['outcome']);
        self::assertTrue($outcomeEvents[0]['applied']);
        self::assertSame('abc1234', $outcomeEvents[0]['commit']);
        self::assertSame(['seen_before_decision' => true, 'also_prescribed_by' => ['skill']], $outcomeEvents[0]['attribution']);
    }

    public function testHelpfulGuidanceOutcomeRequiresDecisionTimeAttribution(): void
    {
        $this->writeProposal('proposal.2026-06-18.001', 'skill', ['src/Auth']);
        $draftPath = $this->buildEventDraft('compilation.PROJECT-123.2026-06-18.021');
        $draft = json_decode((string)file_get_contents($draftPath), true);
        self::assertStringContainsString('and without attribution when outcome is helpful', $draft['comment']);
        $draft['guidance_outcomes'][0]['applied'] = true;
        $draft['guidance_outcomes'][0]['outcome'] = 'helpful';
        $draft['guidance_outcomes'][0]['comment'] = 'Matched what I did.';
        file_put_contents($draftPath, json_encode($draft, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

        try {
            (new OutcomeLogger())->log($this->root, $draftPath, 'lars', 'commit_1');
            self::fail('helpful without attribution must be refused');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString("guidance outcome 'proposal.2026-06-18.001' is helpful but has no attribution", $e->getMessage());
        }
        self::assertFileDoesNotExist($this->root . '/history/outcomes.jsonl');
    }

    public function testDraftListsTheOutcomeValuesAndRulesTheLoggerEnforces(): void
    {
        $this->writeProposal('proposal.2026-06-18.001', 'skill', ['src/Auth']);
        $comment = json_decode((string)file_get_contents($this->buildEventDraft('compilation.PROJECT-123.2026-06-18.030', false)), true)['comment'];
        $listed = static function (string $prefix) use ($comment): array {
            if (preg_match('~' . preg_quote($prefix, '~') . '([a-z_, ]+)~', $comment, $match) !== 1) {
                self::fail('draft comment does not list: ' . $prefix);
            }

            return explode(', ', trim($match[1]));
        };

        self::assertSame(array_column(OutcomeValue::cases(), 'value'), $listed('Allowed outcome values: '));

        // Pin each listed rule to what log-outcome actually rejects, not to a copy.
        $rules = [
            'without a non-empty comment when outcome is ' => ['comment' => null, 'applied' => true, 'attribution' => ['seen_before_decision' => true, 'also_prescribed_by' => []]],
            'with applied=false when outcome is ' => ['comment' => 'Evidence.', 'applied' => false, 'attribution' => ['seen_before_decision' => true, 'also_prescribed_by' => []]],
            'without attribution when outcome is ' => ['comment' => 'Evidence.', 'applied' => true, 'attribution' => null],
        ];
        foreach ($rules as $prefix => $row) {
            $rejected = [];
            foreach (OutcomeValue::cases() as $index => $outcome) {
                $root = $this->root;
                $this->root = $root . '/rule-' . md5($prefix) . '-' . $index;
                mkdir($this->root . '/proposals/approved', 0777, true);
                mkdir($this->root . '/history', 0777, true);
                $this->writeProposal('proposal.2026-06-18.001', 'skill', ['src/Auth']);
                $draftPath = $this->buildEventDraft('compilation.PROJECT-123.2026-06-18.031', false);
                $draft = json_decode((string)file_get_contents($draftPath), true);
                $draft['guidance_outcomes'][] = [
                    'guidance_id' => 'proposal.2026-06-18.001',
                    'guidance_type' => $draft['evaluated_guidance'][0]['guidance_type'],
                    'selected' => true,
                    'outcome' => $outcome->value,
                ] + array_filter($row, static fn(mixed $value): bool => $value !== null);
                file_put_contents($draftPath, json_encode($draft, JSON_THROW_ON_ERROR));
                try {
                    (new OutcomeLogger())->log($this->root, $draftPath, 'lars', 'commit_1');
                } catch (\RuntimeException) {
                    $rejected[] = $outcome->value;
                } finally {
                    $this->root = $root;
                }
            }
            self::assertSame($rejected, $listed($prefix), $prefix);
        }
    }

    public function testWrittenAttributionIsTheShapeLearningOwnsAndAudits(): void
    {
        $this->writeProposal('proposal.2026-06-18.001', 'skill', ['src/Auth']);
        $draftPath = $this->buildEventDraft('compilation.PROJECT-123.2026-06-18.024');
        $draft = json_decode((string)file_get_contents($draftPath), true);
        $draft['guidance_outcomes'][0]['applied'] = true;
        $draft['guidance_outcomes'][0]['outcome'] = 'helpful';
        $draft['guidance_outcomes'][0]['comment'] = 'Read before choosing the guard placement; nothing else prescribed it.';
        $draft['guidance_outcomes'][0]['attribution'] = ['seen_before_decision' => true, 'also_prescribed_by' => []];
        file_put_contents($draftPath, json_encode($draft, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

        (new OutcomeLogger())->log($this->root, $draftPath, 'lars', 'commit_1');

        // Learning owns the meaning; Recall must write exactly what Learning parses.
        $summaries = (new \voku\AgentLearning\GuidanceUsageProjector())->project(
            (new \voku\AgentLearning\RecallSelectionEventRepository())->load($this->root),
            (new \voku\AgentLearning\GuidanceOutcomeEventRepository())->load($this->root),
        );
        $outcomeId = $this->jsonlRecords($this->root . '/history/outcomes.jsonl')[0]['id'];
        self::assertSame([$outcomeId], $summaries['proposal.2026-06-18.001']->attributableHelpfulEventIds);
    }

    public function testNonHelpfulGuidanceOutcomeDoesNotRequireAttribution(): void
    {
        $this->writeProposal('proposal.2026-06-18.001', 'skill', ['src/Auth']);
        $draftPath = $this->buildEventDraft('compilation.PROJECT-123.2026-06-18.022');
        $draft = json_decode((string)file_get_contents($draftPath), true);
        $draft['guidance_outcomes'][0]['outcome'] = 'irrelevant';
        $draft['guidance_outcomes'][0]['comment'] = 'Different subsystem.';
        file_put_contents($draftPath, json_encode($draft, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

        (new OutcomeLogger())->log($this->root, $draftPath, 'lars', 'commit_1');

        $outcomeEvents = $this->jsonlRecords($this->root . '/history/outcomes.jsonl');
        self::assertArrayNotHasKey('attribution', $outcomeEvents[0]);
    }

    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function malformedAttributions(): iterable
    {
        yield 'list' => [[true], 'attribution must be an object'];
        yield 'unknown field' => [['seen_before_decision' => true, 'also_prescribed_by' => [], 'confidence' => 1], 'unknown attribution field: confidence'];
        yield 'string flag' => [['seen_before_decision' => 'yes', 'also_prescribed_by' => []], 'attribution.seen_before_decision must be boolean'];
        yield 'sources not list' => [['seen_before_decision' => true, 'also_prescribed_by' => 'skill'], 'attribution.also_prescribed_by must be a list'];
        yield 'unknown source' => [['seen_before_decision' => true, 'also_prescribed_by' => ['memory']], 'unknown attribution source: memory'];
        yield 'duplicate source' => [['seen_before_decision' => true, 'also_prescribed_by' => ['skill', 'skill']], 'duplicate attribution source: skill'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('malformedAttributions')]
    public function testMalformedAttributionIsRefused(mixed $attribution, string $message): void
    {
        $this->writeProposal('proposal.2026-06-18.001', 'skill', ['src/Auth']);
        $draftPath = $this->buildEventDraft('compilation.PROJECT-123.2026-06-18.023');
        $draft = json_decode((string)file_get_contents($draftPath), true);
        $draft['guidance_outcomes'][0]['applied'] = true;
        $draft['guidance_outcomes'][0]['outcome'] = 'helpful';
        $draft['guidance_outcomes'][0]['comment'] = 'Changed the guard placement.';
        $draft['guidance_outcomes'][0]['attribution'] = $attribution;
        file_put_contents($draftPath, json_encode($draft, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage($message);
        (new OutcomeLogger())->log($this->root, $draftPath, 'lars', 'commit_1');
    }

    public function testOutcomeLoggerToleratesUnselectedLegacyFileTargetTypeInEvaluatedGuidance(): void
    {
        // Reproduces a real session: an unrelated MEMORY.md-style "file" proposal
        // is evaluated (and excluded for no scope overlap) alongside a selected
        // skill proposal. Compile-time and log-outcome-time guidance-type
        // derivation must agree, or this throws a spurious type mismatch.
        $this->writeProposal('proposal.2026-06-12.001', 'file', ['unrelated/Scope.php']);
        $this->writeProposal('proposal.2026-06-18.001', 'skill', ['src/Auth']);
        $draftPath = $this->buildEventDraft('compilation.PROJECT-123.2026-06-18.003');

        $draft = json_decode((string)file_get_contents($draftPath), true);
        $evaluatedTypesById = array_column($draft['evaluated_guidance'], 'guidance_type', 'guidance_id');
        self::assertSame('memory', $evaluatedTypesById['proposal.2026-06-12.001']);

        $draft['guidance_outcomes'][0]['outcome'] = 'helpful';
        $draft['guidance_outcomes'][0]['applied'] = true;
        $draft['guidance_outcomes'][0]['comment'] = 'Named the session boundary this change had to respect.';
        $draft['guidance_outcomes'][0]['attribution'] = ['seen_before_decision' => true, 'also_prescribed_by' => []];
        file_put_contents($draftPath, json_encode($draft, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

        $result = (new OutcomeLogger())->log($this->root, $draftPath, 'lars', 'commit_1');

        self::assertSame('compilation.PROJECT-123.2026-06-18.003', $result);
        $selectionEvents = $this->selectionEvents();
        $eventsById = array_column($selectionEvents, null, 'guidance_id');

        self::assertCount(2, $eventsById);
        self::assertFalse($eventsById['proposal.2026-06-12.001']['selected']);
        self::assertSame('memory', $eventsById['proposal.2026-06-12.001']['guidance_type']);
        self::assertTrue($eventsById['proposal.2026-06-18.001']['selected']);
        self::assertSame('skill', $eventsById['proposal.2026-06-18.001']['guidance_type']);
    }

    public function testDuplicateLogOutcomeFailsWithoutPartialWrites(): void
    {
        $this->writeProposal('proposal.2026-06-18.001', 'skill', ['src/Auth']);
        $draftPath = $this->buildEventDraft('compilation.PROJECT-123.2026-06-18.001');
        $draft = json_decode((string)file_get_contents($draftPath), true);
        $draft['guidance_outcomes'][0]['outcome'] = 'not_used';
        file_put_contents($draftPath, json_encode($draft, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

        $logger = new OutcomeLogger();
        $logger->log($this->root, $draftPath, 'lars', 'commit_1');
        $selectionBefore = (string)file_get_contents($this->root . '/history/recall-selections.jsonl');
        $outcomesBefore = (string)file_get_contents($this->root . '/history/outcomes.jsonl');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('duplicate selection event for compilation compilation.PROJECT-123.2026-06-18.001');
        try {
            $logger->log($this->root, $draftPath, 'lars', 'commit_1');
        } finally {
            self::assertSame($selectionBefore, (string)file_get_contents($this->root . '/history/recall-selections.jsonl'));
            self::assertSame($outcomesBefore, (string)file_get_contents($this->root . '/history/outcomes.jsonl'));
        }
    }

    public function testOutcomeLoggerRejectsNonSelectedAppliedGuidance(): void
    {
        $this->writeProposal('proposal.2026-06-18.001', 'skill', ['src/Auth']);
        $this->writeProposal('proposal.2026-06-18.002', 'skill', ['src/Other']);
        $draftPath = $this->buildEventDraft('compilation.PROJECT-123.2026-06-18.001');
        $draft = json_decode((string)file_get_contents($draftPath), true);
        $draft['guidance_outcomes'][0]['outcome'] = 'not_used';
        $draft['guidance_outcomes'][] = [
            'guidance_id' => 'proposal.2026-06-18.002',
            'guidance_type' => 'skill',
            'selected' => true,
            'applied' => true,
            'outcome' => 'helpful',
            'comment' => 'Bad row',
            'attribution' => ['seen_before_decision' => true, 'also_prescribed_by' => []],
        ];
        file_put_contents($draftPath, json_encode($draft, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("outcome guidance 'proposal.2026-06-18.002' was not selected");
        (new OutcomeLogger())->log($this->root, $draftPath, 'lars', 'commit_1');
        self::assertFileDoesNotExist($this->root . '/history/recall-selections.jsonl');
    }

    public function testUneditedCompiledDraftRecordsSelectionsWithoutInventingJudgements(): void
    {
        // Judgements are sparse. The compiled draft starts with no outcome rows,
        // and logging it untouched records every selection as a fact while
        // writing no usefulness signal at all: nothing is invented, and the
        // session writes no prose to say that nothing notable happened.
        $this->writeProposal('proposal.2026-06-18.001', 'skill', ['src/Auth']);
        $draftPath = $this->buildEventDraft('compilation.PROJECT-123.2026-06-18.010', withSessionRows: false);
        $draft = json_decode((string)file_get_contents($draftPath), true);
        self::assertSame([], $draft['guidance_outcomes']);

        (new OutcomeLogger())->log($this->root, $draftPath, 'lars', 'commit_1');

        $selectionEvents = $this->selectionEvents();
        self::assertCount(1, $selectionEvents);
        self::assertTrue($selectionEvents[0]['selected']);
        self::assertArrayNotHasKey('outcome_withheld_reason', array_filter($selectionEvents[0], static fn ($v) => $v !== null));
        self::assertFileDoesNotExist($this->root . '/history/outcomes.jsonl');
    }

    public function testSelectedGuidanceMayBeLeftUnjudgedWhenTheAbsenceIsDeclared(): void
    {
        // Selection is a fact about the compiler; usefulness is a fact about the
        // session. A caller that never read the guidance has nothing truthful to
        // say, and every available bucket lies: `not_used` and `irrelevant` both
        // count towards retirement in agent-learning's staleness policies. So the
        // selection is recorded and the judgement is withheld on the record.
        $this->writeProposal('proposal.2026-06-18.001', 'skill', ['src/Auth']);
        $draftPath = $this->buildEventDraft('compilation.PROJECT-123.2026-06-18.011');
        $draft = json_decode((string)file_get_contents($draftPath), true);
        $draft['guidance_outcomes'] = [];
        $draft['guidance_outcomes_withheld_reason'] = 'This harness compiles Recall but never reads system.md.';
        file_put_contents($draftPath, json_encode($draft, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

        $result = (new OutcomeLogger())->log($this->root, $draftPath, 'lars', 'commit_1');

        self::assertSame('compilation.PROJECT-123.2026-06-18.011', $result);
        $selectionEvents = $this->selectionEvents();
        self::assertCount(1, $selectionEvents);
        self::assertTrue($selectionEvents[0]['selected']);
        // The reason is durable: a downstream gate has to be able to tell a
        // declared absence from a dropped one long after the draft is pruned.
        self::assertSame(
            'This harness compiles Recall but never reads system.md.',
            $selectionEvents[0]['outcome_withheld_reason'],
        );
        // Nothing is written where nothing was judged: outcome completeness is
        // what makes that visible, so it must not be papered over here.
        self::assertFileDoesNotExist($this->root . '/history/outcomes.jsonl');
    }

    public function testAddedRowWithoutAJudgementIsStillRefused(): void
    {
        // Omitting a row is neutral; adding one is a claim. A row left at
        // `unknown` with no comment says nothing and must not become evidence.
        $this->writeProposal('proposal.2026-06-18.001', 'skill', ['src/Auth']);
        $draftPath = $this->buildEventDraft('compilation.PROJECT-123.2026-06-18.012');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("guidance outcome 'proposal.2026-06-18.001' has no judgement");
        try {
            (new OutcomeLogger())->log($this->root, $draftPath, 'lars', 'commit_1');
        } finally {
            self::assertFileDoesNotExist($this->root . '/history/outcomes.jsonl');
        }
    }

    public function testHelpfulGuidanceOutcomeCannotContradictItsOwnAppliedFlag(): void
    {
        $this->writeProposal('proposal.2026-06-18.001', 'skill', ['src/Auth']);
        $draftPath = $this->buildEventDraft('compilation.PROJECT-123.2026-06-18.013');
        $draft = json_decode((string)file_get_contents($draftPath), true);
        $draft['guidance_outcomes'][0]['outcome'] = 'helpful';
        $draft['guidance_outcomes'][0]['comment'] = 'Told me where the decision belonged.';
        $draft['guidance_outcomes'][0]['applied'] = false;
        file_put_contents($draftPath, json_encode($draft, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("guidance outcome 'proposal.2026-06-18.001' cannot be helpful when applied=false");
        (new OutcomeLogger())->log($this->root, $draftPath, 'lars', 'commit_1');
    }

    public function testOutcomeLoggerRejectsUnknownSchemaWithoutWritingEvents(): void
    {
        $draftPath = $this->root . '/bad-recall-log.draft.json';
        file_put_contents($draftPath, json_encode([
            'schema_version' => '2.0',
            'task_id' => 'PROJECT-123',
        ], JSON_THROW_ON_ERROR));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('unsupported outcome draft schema version: 2.0');
        (new OutcomeLogger())->log($this->root, $draftPath, 'lars', 'commit_1');
        self::assertFileDoesNotExist($this->root . '/history/recall-selections.jsonl');
        self::assertFileDoesNotExist($this->root . '/history/outcomes.jsonl');
    }

    public function testOutcomeLoggerRedactsSecretLikeOutcomeValues(): void
    {
        $this->writeProposal('proposal.2026-06-18.001', 'skill', ['src/Auth']);
        $draftPath = $this->buildEventDraft('compilation.PROJECT-123.2026-06-18.001');
        $draft = json_decode((string)file_get_contents($draftPath), true);
        $draft['guidance_outcomes'][0]['comment'] = 'token: super-secret';
        file_put_contents($draftPath, json_encode($draft, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('sensitive-data match');
        (new OutcomeLogger())->log($this->root, $draftPath, 'lars', 'commit_1');
        self::assertFileDoesNotExist($this->root . '/history/recall-selections.jsonl');
    }

    public function testInlineTaskInputResolvesToTaskBriefWithScopes(): void
    {
        $brief = (new \voku\AgentRecallCompiler\InlineTaskBriefResolver())->resolve(
            ' PROJECT-123 ',
            'Touch auth',
            ['src/Auth/User.php', '', 'src/Auth/User.php'],
            ['src/Auth', ' '],
        );

        self::assertSame('PROJECT-123', $brief->id);
        self::assertSame('Touch auth', $brief->description);
        self::assertSame(['src/Auth/User.php'], $brief->files);
        self::assertSame(['src/Auth'], $brief->scopes);
    }

    public function testJsonTaskBriefResolverPreservesLegacyAndNewTaskBriefFields(): void
    {
        $briefPath = $this->root . '/task-brief-with-scopes.json';
        file_put_contents($briefPath, json_encode([
            'schema_version' => '1.0',
            'task_id' => 'PROJECT-123',
            'description' => 'Touch auth',
            'files' => ['src/Auth/User.php'],
            'scopes' => ['src/Auth'],
        ], JSON_THROW_ON_ERROR));

        $brief = (new \voku\AgentRecallCompiler\JsonTaskBriefResolver())->resolveFile($briefPath);

        self::assertSame('PROJECT-123', $brief->id);
        self::assertSame(['src/Auth/User.php'], $brief->files);
        self::assertSame(['src/Auth'], $brief->scopes);
    }

    public function testRecallRootResolverExposesTypedConfigForConfiguredConstraintDirectory(): void
    {
        file_put_contents($this->root . '/config.json', json_encode([
            'schema_version' => '1.0',
            'active_constraints_dir' => 'active-hard-constraints',
        ], JSON_THROW_ON_ERROR));

        $config = (new \voku\AgentRecallCompiler\RecallRootResolver())->resolve($this->root);

        self::assertSame($this->root, $config->root);
        self::assertSame('active-hard-constraints', $config->activeConstraintsDir);
    }

    public function testSelectionResultAdaptsHistoricalRecallResultWithoutChangingOutput(): void
    {
        $result = (new RecallDecisionEngine())->decide(
            new TaskBrief('PROJECT-123', 'Touch auth', ['src/Auth/UserService.php']),
            [new RecallGuidance('proposal.2026-06-18.001', 'ADD', 'skill', 'auth', ['src/Auth'], null, 'Use auth context.', 'Reason', null, [], 'approved')],
            [],
            [],
        );

        $selectionResult = \voku\AgentRecallCompiler\SelectionResult::fromRecallResult($result);

        self::assertSame('proposal.2026-06-18.001', $selectionResult->guidanceSelections[0]->guidanceId);
        self::assertSame(
            (new RecallPromptBuilder())->buildValidationPlan(new TaskBrief('PROJECT-123', 'Touch auth', ['src/Auth/UserService.php']), $result),
            (new \voku\AgentRecallCompiler\ValidationPlanRenderer())->render(new TaskBrief('PROJECT-123', 'Touch auth', ['src/Auth/UserService.php']), $selectionResult),
        );
    }

    public function testLoadActiveGuidanceNeverReturnsRetiredProposals(): void
    {
        // voku/agent-learning 0.7.0 added ProposalStatus::RETIRED for proposals whose durable
        // change is already fully captured in its target skill/doc/memory home, reachable only
        // from 'applied'. loadActiveGuidance() must keep excluding proposals/retired/ by omission
        // (it only ever scans 'approved' and 'applied'), so a retired proposal is never read into
        // the active recall guidance pool again instead of accumulating there forever.
        mkdir($this->root . '/proposals/retired', 0777, true);
        $this->writeProposal('proposal.2026-06-23.999', 'skill', ['src/Auth']);
        rename(
            $this->root . '/proposals/approved/proposal.2026-06-23.999.json',
            $this->root . '/proposals/retired/proposal.2026-06-23.999.json'
        );
        $retired = json_decode((string)file_get_contents($this->root . '/proposals/retired/proposal.2026-06-23.999.json'), true);
        $retired['status'] = 'retired';
        $retired['retired_by'] = 'lars';
        $retired['retired_at'] = '2026-06-23T12:00:00+00:00';
        $retired['reason'] = 'Fully captured in the target skill.';
        file_put_contents($this->root . '/proposals/retired/proposal.2026-06-23.999.json', json_encode($retired, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

        // A still-active proposal in the same root proves loadActiveGuidance() keeps working
        // normally and is not just returning an empty list for an unrelated reason.
        $this->writeProposal('proposal.2026-06-23.998', 'skill', ['src/Auth']);

        $activeGuidance = (new RecallRepository())->loadActiveGuidance($this->root);
        $activeIds = array_map(static fn(RecallGuidance $g) => $g->id, $activeGuidance);

        self::assertNotContains('proposal.2026-06-23.999', $activeIds);
        self::assertContains('proposal.2026-06-23.998', $activeIds);
    }

    public function testLoadRetiredProposalIdsReturnsOnlyRetiredDirectoryIds(): void
    {
        mkdir($this->root . '/proposals/retired', 0777, true);
        file_put_contents(
            $this->root . '/proposals/retired/proposal.2026-06-13.002.json',
            json_encode(['id' => 'proposal.2026-06-13.002', 'status' => 'retired'], JSON_THROW_ON_ERROR)
        );
        $this->writeProposal('proposal.2026-06-23.997', 'skill', ['src/Auth']);

        $retiredIds = (new RecallRepository())->loadRetiredProposalIds($this->root);

        self::assertSame(['proposal.2026-06-13.002'], $retiredIds);
    }

    public function testLoadRetiredProposalIdsReturnsEmptyListWithoutRetiredDirectory(): void
    {
        self::assertSame([], (new RecallRepository())->loadRetiredProposalIds($this->root));
    }

    public function testLoadRetiredProposalsReturnsTargetAndReason(): void
    {
        mkdir($this->root . '/proposals/retired', 0777, true);
        file_put_contents(
            $this->root . '/proposals/retired/proposal.2026-06-13.002.json',
            json_encode([
                'id' => 'proposal.2026-06-13.002',
                'status' => 'retired',
                'action' => 'REPLACE',
                'target' => 'itp-php-data-access',
                'scope' => ['src/Auth'],
                'reason' => 'Constraint stopped being true after the migration.',
            ], JSON_THROW_ON_ERROR)
        );

        $retirements = (new RecallRepository())->loadRetiredProposals($this->root);

        self::assertCount(1, $retirements);
        self::assertSame('proposal.2026-06-13.002', $retirements[0]->id);
        self::assertSame('itp-php-data-access', $retirements[0]->target);
        self::assertSame('Constraint stopped being true after the migration.', $retirements[0]->reason);
        self::assertSame(['src/Auth'], $retirements[0]->scope);
        self::assertSame('REPLACE', $retirements[0]->action);
    }

    private function emptyGuidanceFixtureRoot(): string
    {
        return dirname(__DIR__) . '/tests/fixtures/empty-guidance-session';
    }

    private function compileEmptyGuidanceFixture(): string
    {
        $outputDir = $this->root . '/empty-guidance-out';
        $exitCode = (new \voku\AgentRecallCompiler\Cli())->run([
            'agent-recall-compiler',
            'compile',
            '--root',
            $this->root,
            '--task-brief',
            $this->emptyGuidanceFixtureRoot() . '/task-brief.json',
            '--output-dir',
            $outputDir,
            '--compilation-id',
            'compilation.dogfood-empty-guidance.2026-06-18.001',
        ]);
        self::assertSame(0, $exitCode);

        return $outputDir;
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $files = array_diff(scandir($dir), ['.', '..']);
        foreach ($files as $file) {
            $path = $dir . '/' . $file;
            is_dir($path) ? $this->removeDirectory($path) : unlink($path);
        }
        rmdir($dir);
    }

    /**
     * @param list<string> $scope
     */
    private function writeProposal(string $id, string $targetType, array $scope): void
    {
        file_put_contents($this->root . '/proposals/approved/' . $id . '.json', json_encode([
            'schema_version' => '1.0',
            'id' => $id,
            'created_at' => '2026-06-18T10:00:00+00:00',
            'action' => 'ADD',
            'target_type' => $targetType,
            'target' => $id,
            'scope' => $scope,
            'source_findings' => ['finding.2026-06-18.001'],
            'new' => 'Use the repository auth context for service-layer authentication.',
            'reason' => 'Repeated auth tasks need the same procedure.',
            'boundary' => 'Only service-layer auth code.',
            'validation' => ['vendor/bin/phpunit'],
            'status' => 'approved',
            'proposed_by' => 'test',
            'approved_by' => 'test',
            'approved_at' => '2026-06-18T10:10:00+00:00',
        ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

    }

    private function prepareLearningLineageFixture(): void
    {
        $findingDirectory = $this->root . '/findings/validated';
        if (!is_dir($findingDirectory) && !mkdir($findingDirectory, 0777, true) && !is_dir($findingDirectory)) {
            self::fail('Unable to create Learning finding fixture directory.');
        }
        file_put_contents($findingDirectory . '/finding.2026-06-18.001.json', json_encode([
            'id' => 'finding.2026-06-18.001',
            'task_id' => 'PROJECT-123',
            'session' => 'session_recall_fixture',
            'created_at' => '2026-06-18T09:00:00+00:00',
            'created_by' => 'test',
            'scope' => ['src/Auth'],
            'observation' => 'The Recall fixture carries one approved auth guidance proposal.',
            'evidence' => [[
                'type' => 'file_reference',
                'path' => 'src/Auth/UserService.php',
                'line' => 1,
            ]],
            'hypothesis' => 'The approved proposal should remain eligible for the matching auth task.',
            'validated_conclusion' => 'The fixture represents one validated Learning source for the approved proposal.',
            'confidence' => 'high',
            'validation_status' => 'validated',
            'status' => 'validated',
            'sensitivity' => 'public',
        ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

        (new LearningLineageService())->rebuild($this->root, $this->root);
    }
    /**
     * With $withSessionRows the helper also adds one unjudged row per selected
     * guidance item, the way a session does when it has something to report;
     * the compiled draft itself starts with no outcome rows.
     */
    private function buildEventDraft(string $compilationId, bool $withSessionRows = true): string
    {
        $result = (new RecallDecisionEngine())->decide(
            new TaskBrief('PROJECT-123', 'Touch auth', ['src/Auth/UserService.php']),
            (new RecallRepository())->loadActiveGuidance($this->root),
            [],
            [],
        );
        $draftPath = $this->root . '/recall-log.draft.json';
        file_put_contents($draftPath, (new RecallPromptBuilder())->buildRecallLogDraft(
            new TaskBrief('PROJECT-123', 'Touch auth', ['src/Auth/UserService.php']),
            $result,
            $compilationId,
        ));
        if ($withSessionRows) {
            $draft = json_decode((string) file_get_contents($draftPath), true, 512, JSON_THROW_ON_ERROR);
            foreach ($draft['evaluated_guidance'] as $guidance) {
                if (($guidance['selected'] ?? false) !== true) {
                    continue;
                }
                $draft['guidance_outcomes'][] = [
                    'guidance_id' => $guidance['guidance_id'],
                    'guidance_type' => $guidance['guidance_type'],
                    'selected' => true,
                    'applied' => false,
                    'outcome' => 'unknown',
                    'comment' => null,
                ];
            }
            file_put_contents($draftPath, json_encode($draft, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        }

        return $draftPath;
    }

    /**
     * The selection events the history stands for: each line holds one compilation record.
     *
     * @return list<array<string, mixed>>
     */
    private function selectionEvents(): array
    {
        $path = $this->root . '/history/recall-selections.jsonl';
        $events = [];
        foreach ($this->jsonlRecords($path) as $index => $record) {
            self::assertTrue(RecallCompilationRecord::isCompilation($record), 'The writer stores one record per compilation.');
            array_push($events, ...RecallCompilationRecord::expand($record, $path, $index + 1));
        }

        return $events;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function jsonlRecords(string $path): array
    {
        $records = [];
        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $decoded = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($decoded);
            /** @var array<string, mixed> $decoded */
            $records[] = $decoded;
        }

        return $records;
    }
}
