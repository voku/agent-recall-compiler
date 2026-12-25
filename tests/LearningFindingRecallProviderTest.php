<?php

declare(strict_types=1);

namespace voku\AgentRecallCompiler\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use voku\AgentRecallCompiler\Compilation\RecallCompilationService;
use voku\AgentRecallCompiler\Provider\LearningFindingProjection;
use voku\AgentRecallCompiler\Provider\LearningFindingProjectionSource;
use voku\AgentRecallCompiler\Provider\LearningFindingRecallProvider;
use voku\AgentRecallCompiler\Provider\RecallFact;
use voku\AgentRecallCompiler\Provider\TaskContextRecallProvider;
use voku\AgentRecallCompiler\RecallRootConfig;
use voku\AgentRecallCompiler\Rendering\CompiledBriefingRenderer;
use voku\AgentRecallCompiler\TaskBrief;

final class LearningFindingRecallProviderTest extends TestCase
{
    /**
     * @param list<string> $files
     * @param list<string> $scope
     */
    #[DataProvider('scopes')]
    public function testThePathDecidesWhetherAFindingIsOffered(array $files, array $scope, bool $offered): void
    {
        $facts = $this->collect([$this->finding('finding.a', $scope)], $files, 'Unrelated goal');

        self::assertCount($offered ? 1 : 0, $facts);
    }

    /** @return iterable<string, array{list<string>, list<string>, bool}> */
    public static function scopes(): iterable
    {
        yield 'same file' => [['src/Workflow/Gate.php'], ['src/Workflow/Gate.php'], true];
        yield 'finding on a directory above the file' => [['src/Workflow/Gate.php'], ['src/'], true];
        yield 'task on a directory above the finding' => [['src/Workflow'], ['src/Workflow/Gate.php'], true];
        yield 'one of several paths' => [['src/A.php', 'src/B.php'], ['docs/', 'src/B.php'], true];
        yield 'sibling file' => [['src/Workflow/Gate.php'], ['src/Workflow/Stage.php'], false];
        yield 'directory name that only starts the same' => [['src/Work'], ['src/Workflow/Gate.php'], false];
        yield 'finding without a scope' => [['src/Workflow/Gate.php'], [], false];
        yield 'project-wide finding' => [['src/Workflow/Gate.php'], ['*', '/'], false];
        yield 'project-wide finding and task' => [['*', '/'], ['*', '/'], false];
        yield 'only the changelog is shared' => [['src/A.php', 'CHANGELOG.md'], ['src/B.php', 'CHANGELOG.md'], false];
        yield 'only the root lock file is shared' => [['src/A.php', './composer.lock'], ['composer.lock'], false];
        yield 'a lock file in a subdirectory' => [['docker/ui/composer.lock'], ['docker/ui/composer.lock'], true];
        yield 'the changelog next to another shared path' => [['src/A.php', 'CHANGELOG.md'], ['src/A.php', 'CHANGELOG.md'], true];
        yield 'task without files' => [[], ['src/A.php'], false];
    }

    public function testWordsAloneNeverOfferAFinding(): void
    {
        $facts = $this->collect(
            [$this->finding('finding.a', ['docs/'], 'The workflow gate rejects expired approvals.')],
            ['src/Workflow/Gate.php'],
            'The workflow gate rejects expired approvals',
        );

        self::assertSame([], $facts);
    }

    public function testAtMostThreeAreRenderedInTheOrderOfSharedWordsThenPathThenId(): void
    {
        // The IDs run against the expected order wherever words or path decide.
        $facts = $this->collect([
            $this->finding('finding.a-none', ['src/Workflow/Gate.php'], 'Nothing in common.'),
            $this->finding('finding.b-one-wide', ['src/'], 'Something about approvals.'),
            $this->finding('finding.c-one-near', ['src/Workflow/Gate.php'], 'Something about approvals.'),
            $this->finding('finding.d-one-near', ['src/Workflow/Gate.php'], 'Something about approvals.'),
            $this->finding('finding.e-two', ['src/'], 'Approvals can be expired.'),
        ], ['src/Workflow/Gate.php'], 'Reject expired approvals');

        $byRank = [];
        foreach ($facts as $fact) {
            $byRank[$fact->payload['rank']] = [$fact->payload['finding_id'], $fact->payload['shared_words'], $fact->payload['render'], $fact->payload['omission_reason'], $fact->payload['conclusion'] !== '', $fact->payload['observation'] !== ''];
        }
        self::assertSame([
            1 => ['finding.e-two', ['approvals', 'expired'], true, null, true, true],
            2 => ['finding.c-one-near', ['approvals'], true, null, true, true],
            3 => ['finding.d-one-near', ['approvals'], true, null, true, true],
            4 => ['finding.b-one-wide', ['approvals'], false, 'context_budget', false, false],
            5 => ['finding.a-none', [], false, 'context_budget', false, false],
        ], $byRank);
    }

    public function testFactsCarryTheReasonAndTheOriginOfAFinding(): void
    {
        $facts = $this->collect([$this->finding('finding.a', ['src/Workflow/', 'docs/'], 'The gate waits.')], ['src/Workflow/Gate.php', 'src/Other.php'], 'Open it');

        self::assertCount(1, $facts);
        self::assertSame('learning_finding', $facts[0]->type);
        self::assertSame('learning_finding', $facts[0]->authority);
        self::assertSame('agent-learning:finding.a', $facts[0]->sourceRef);
        self::assertSame('historical', $facts[0]->lifecycle);
        self::assertSame([
            'finding_id' => 'finding.a',
            'task_id' => 'TASK-1',
            'confirmed_at' => '2026-11-29T21:11:47+00:00',
            'confidence' => 'medium',
            'conclusion' => 'The gate waits.',
            'observation' => 'It was seen then.',
            'matching_task_files' => ['src/Workflow/Gate.php'],
            'matching_finding_scope' => ['src/Workflow/'],
            // From the file name: the goal has no word of at least four letters in common.
            'shared_words' => ['gate'],
            'scope_specificity' => 12,
            'rank' => 1,
            'render' => true,
            'omission_reason' => null,
        ], $facts[0]->payload);
    }

    public function testTheClosestPathAndTheWordsOfTheObservationCount(): void
    {
        $facts = $this->collect(
            [$this->finding('finding.a', ['src/Workflow/Gate.php', 'src/'], 'It waits.', 'Seen with an expired approval.')],
            ['src/Workflow/Gate.php'],
            'Refuse an expired approval',
        );

        self::assertSame(['approval', 'expired'], $facts[0]->payload['shared_words']);
        self::assertSame(['src/', 'src/Workflow/Gate.php'], $facts[0]->payload['matching_finding_scope']);
        self::assertSame(10021, $facts[0]->payload['scope_specificity']);
    }

    public function testNamesInCamelCaseAndWordsWithUmlautsCount(): void
    {
        $facts = $this->collect(
            [$this->finding('finding.a', ['src/'], 'LearningCatalog::openFindings() prüft die Übergabe, not the API2.')],
            ['src/A.php'],
            'Catalog: Übergabe prüft API2 and not more',
        );

        self::assertSame(['api2', 'catalog', 'prüft', 'übergabe'], $facts[0]->payload['shared_words']);
    }

    public function testTheTextOfAFindingIsBounded(): void
    {
        $facts = $this->collect([$this->finding('finding.a', ['src/'], 'Short.', str_repeat('ä', 1900))], ['src/A.php']);

        self::assertSame('Short.', $facts[0]->payload['conclusion']);
        self::assertSame(str_repeat('ä', 1800) . ' [truncated by Learning Finding provider]', $facts[0]->payload['observation']);
    }

    public function testTheDigestOnlyDependsOnMatchingFindings(): void
    {
        $task = new TaskBrief('TASK-9', 'Goal', ['src/A.php']);
        $root = new RecallRootConfig('/tmp/learning', 'constraints/active');
        $one = $this->provider([$this->finding('finding.a', ['src/'])])->collect($task, $root);
        $unrelated = $this->provider([$this->finding('finding.a', ['src/']), $this->finding('finding.b', ['docs/'])])->collect($task, $root);
        $changed = $this->provider([$this->finding('finding.a', ['src/'], 'Another conclusion.')])->collect($task, $root);

        self::assertSame($one->sourceDigest, $unrelated->sourceDigest);
        self::assertNotSame($one->sourceDigest, $changed->sourceDigest);
    }

    public function testAFailureOfTheOwnerIsReportedAndDoesNotStopTheCompilation(): void
    {
        $facts = $this->failing('/work/project/learning/notes/retired/note.json: record note: damaged, see /work/project/MEMORY.md')->collect(
            new TaskBrief('TASK-9', 'Goal', ['src/A.php']),
            new RecallRootConfig('/work/project/learning', 'constraints/active', '/work/project'),
        )->facts;

        self::assertCount(1, $facts);
        self::assertSame('learning_finding_status', $facts[0]->type);
        self::assertSame('learning_finding', $facts[0]->authority);
        self::assertSame(['status' => 'unavailable', 'reason' => 'notes/retired/note.json: record note: damaged, see MEMORY.md'], $facts[0]->payload);
    }

    public function testAReasonThatIsNotValidUtf8DoesNotStopTheCompilation(): void
    {
        $facts = $this->failing("notes/retired/alt-\xfc.json: malformed JSON")->collect(new TaskBrief('TASK-9', 'Goal', ['src/A.php']), new RecallRootConfig('/work', 'constraints/active'))->facts;

        self::assertSame('notes/retired/alt-?.json: malformed JSON', $facts[0]->payload['reason']);
    }

    public function testATaskWithoutUsablePathsDoesNotAskTheOwner(): void
    {
        $root = new RecallRootConfig('/work/project/learning', 'constraints/active');

        self::assertSame([], $this->failing('must not be read')->collect(new TaskBrief('TASK-9', 'Goal', []), $root)->facts);
        self::assertSame([], $this->failing('must not be read')->collect(new TaskBrief('TASK-9', 'Goal', ['CHANGELOG.md']), $root)->facts);
    }

    public function testBuilderAndReviewerBriefingShowTheSameFindings(): void
    {
        $task = new TaskBrief('TASK-9', 'Reject expired approvals', ['src/A.php']);
        $compilation = (new RecallCompilationService([
            new TaskContextRecallProvider(),
            $this->provider([$this->finding('finding.a', ['src/A.php'], 'Approvals expire.')]),
        ]))->compile($task, new RecallRootConfig(__DIR__, 'constraints/active'));
        $renderer = new CompiledBriefingRenderer();
        $arguments = [$task, '', $compilation->result, null, $compilation->facts, null, []];

        $advice = [
            ' has not been checked since. Check the current source first;' => $renderer->renderBuilder(...$arguments),
            ' has not been checked since. Where the reviewed source differs' => $renderer->renderReviewer(...$arguments),
        ];
        foreach ($advice as $sentence => $briefing) {
            self::assertStringContainsString("## Validated Findings on These Paths\n", $briefing);
            self::assertStringContainsString($sentence, $briefing);
            self::assertStringContainsString("\n  - **Conclusion then**: Approvals expire.\n", $briefing);
        }
    }

    private function failing(string $message): LearningFindingRecallProvider
    {
        return new LearningFindingRecallProvider(new class($message) implements LearningFindingProjectionSource {
            public function __construct(private readonly string $message)
            {
            }

            public function isAvailable(): bool
            {
                return true;
            }

            public function openFindings(string $learningRoot): array
            {
                throw new RuntimeException($this->message);
            }
        });
    }

    /**
     * @param list<LearningFindingProjection> $findings
     * @param list<string> $files
     * @return list<RecallFact>
     */
    private function collect(array $findings, array $files, string $goal = 'Goal'): array
    {
        return $this->provider($findings)->collect(new TaskBrief('TASK-9', $goal, $files), new RecallRootConfig('/tmp/learning', 'constraints/active'))->facts;
    }

    /** @param list<LearningFindingProjection> $findings */
    private function provider(array $findings): LearningFindingRecallProvider
    {
        return new LearningFindingRecallProvider(new class($findings) implements LearningFindingProjectionSource {
            /** @param list<LearningFindingProjection> $findings */
            public function __construct(private readonly array $findings)
            {
            }

            public function isAvailable(): bool
            {
                return true;
            }

            public function openFindings(string $learningRoot): array
            {
                return $this->findings;
            }
        });
    }

    /** @param list<string> $scope */
    private function finding(string $id, array $scope, string $conclusion = 'A conclusion.', string $observation = 'It was seen then.'): LearningFindingProjection
    {
        return new LearningFindingProjection($id, 'TASK-1', '2026-11-29T21:11:47+00:00', $conclusion, $observation, 'medium', $scope);
    }
}
