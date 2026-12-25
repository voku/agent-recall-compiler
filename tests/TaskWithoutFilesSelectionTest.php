<?php

declare(strict_types=1);

namespace voku\AgentRecallCompiler\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use voku\AgentRecallCompiler\CompileRequest;
use voku\AgentRecallCompiler\ConstraintManifest;
use voku\AgentRecallCompiler\EvaluatedGuidance;
use voku\AgentRecallCompiler\ExclusionReason;
use voku\AgentRecallCompiler\InlineCompileTask;
use voku\AgentRecallCompiler\RecallCompilationBlockedException;
use voku\AgentRecallCompiler\RecallCompiler;
use voku\AgentRecallCompiler\RecallDecisionEngine;
use voku\AgentRecallCompiler\RecallGuidance;
use voku\AgentRecallCompiler\RecallRejection;
use voku\AgentRecallCompiler\RecallResult;
use voku\AgentRecallCompiler\RecallRetirement;
use voku\AgentRecallCompiler\SelectionReason;
use voku\AgentRecallCompiler\TaskBrief;

/**
 * A task that names no file, for example a handoff, still gets the rules of the whole project.
 */
final class TaskWithoutFilesSelectionTest extends TestCase
{
    private ?string $directory = null;

    protected function tearDown(): void
    {
        if ($this->directory !== null) {
            $this->removeDirectory($this->directory);
        }
    }

    /** @return iterable<string, array{list<string>}> */
    public static function globalScopes(): iterable
    {
        yield 'star' => [['*']];
        yield 'slash' => [['/']];
        yield 'no scope' => [[]];
        yield 'global next to a directory' => [['src/', '*']];
    }

    /** @param list<string> $scope */
    #[DataProvider('globalScopes')]
    public function testGlobalGuidanceIsSelected(array $scope): void
    {
        $result = $this->decide(guidance: [$this->guidance('g-global', $scope)]);

        self::assertSame(['g-global'], $this->guidanceIds($result));
        self::assertSame(SelectionReason::GLOBAL, $this->evaluated($result, 'g-global')->selectionReason);
        self::assertSame([], $this->evaluated($result, 'g-global')->taskFiles);
    }

    public function testAGlobalConstraintIsSelected(): void
    {
        $result = $this->decide(constraints: [$this->constraint('c-global', ['*'])]);

        self::assertSame(['c-global'], $this->constraintIds($result));
        self::assertSame(SelectionReason::CONSTRAINT_SCOPE, $this->evaluated($result, 'c-global')->selectionReason);
    }

    public function testAGlobalConstraintStaysSelectedWhenItsSubjectCannotBeChecked(): void
    {
        $result = $this->decide(constraints: [$this->constraint('c-subject', ['*'], ['legacyQuery('])]);

        self::assertSame(['c-subject'], $this->constraintIds($result));
    }

    /** @param list<string> $scope */
    #[DataProvider('globalScopes')]
    public function testGlobalGuidanceStillNamesTheFilesOfATaskThatHasSome(array $scope): void
    {
        $result = $this->decide(['src/A.php'], [$this->guidance('g-global', $scope)]);

        self::assertSame(SelectionReason::GLOBAL, $this->evaluated($result, 'g-global')->selectionReason);
        self::assertSame(['src/A.php'], $this->evaluated($result, 'g-global')->taskFiles);
    }

    public function testRulesForOtherPathsStayOut(): void
    {
        $result = $this->decide(
            guidance: [$this->guidance('g-src', ['src/'])],
            constraints: [$this->constraint('c-src', ['src/'])],
        );

        self::assertSame([], $this->guidanceIds($result));
        self::assertSame([], $this->constraintIds($result));
        self::assertSame(ExclusionReason::NO_SCOPE_OVERLAP, $this->evaluated($result, 'g-src')->exclusionReason);
        self::assertSame(ExclusionReason::NO_SCOPE_OVERLAP, $this->evaluated($result, 'c-src')->exclusionReason);
    }

    /**
     * Without task files every rejection and retirement counts as a match. That one of another path shares a document
     * with a global rule does not block a task with files, so it must not block a task without files either.
     */
    #[DataProvider('targets')]
    public function testHistoryOfAnotherPathDoesNotBlockAGlobalRule(string $target): void
    {
        $guidance = [$this->guidance('g-global', ['*'], $target)];
        $rejection = $this->rejection(['docs/'], $target);
        $retirement = $this->retirement(['docs/'], $target);

        $withFile = $this->decide(['src/A.php'], $guidance, rejections: [$rejection], retirements: [$retirement]);
        $withoutFiles = $this->decide([], $guidance, rejections: [$rejection], retirements: [$retirement]);

        self::assertSame(['g-global'], $this->guidanceIds($withFile));
        self::assertSame(['g-global'], $this->guidanceIds($withoutFiles));
        self::assertSame([$rejection], $withoutFiles->selectedRejections);
    }

    /** @return iterable<string, array{string}> */
    public static function targets(): iterable
    {
        yield 'shared document' => ['MEMORY.md'];
        yield 'single target' => ['auth'];
    }

    public function testAGlobalRejectionStillBlocksAGlobalRule(): void
    {
        $this->expectException(RecallCompilationBlockedException::class);
        $this->expectExceptionMessage("contradicts rejected proposal 'rejected'");

        $this->decide(guidance: [$this->guidance('g-global', ['*'])], rejections: [$this->rejection(['*'])]);
    }

    public function testAGlobalRetirementStillBlocksAGlobalRule(): void
    {
        $this->expectException(RecallCompilationBlockedException::class);
        $this->expectExceptionMessage("contradicts retired proposal 'retired'");

        $this->decide(guidance: [$this->guidance('g-global', ['*'])], retirements: [$this->retirement(['*'])]);
    }

    public function testARejectionThatSharesATaskTagStillBlocksAGlobalRule(): void
    {
        $this->expectException(RecallCompilationBlockedException::class);
        $this->expectExceptionMessage("contradicts rejected proposal 'rejected'");

        $this->decide(
            guidance: [$this->guidance('g-global', ['*'])],
            rejections: [$this->rejection(['docs/'], tags: ['release'])],
            tags: ['release'],
        );
    }

    public function testARuleSelectedByItsTagIsStillBlockedByARejection(): void
    {
        $this->expectException(RecallCompilationBlockedException::class);
        $this->expectExceptionMessage("contradicts rejected proposal 'rejected'");

        $this->decide(
            guidance: [$this->guidance('g-tag', ['src/'], tags: ['release'])],
            rejections: [$this->rejection(['docs/'])],
            tags: ['release'],
        );
    }

    public function testARetirementThatSharesATaskTagStillBlocksAGlobalRule(): void
    {
        $this->expectException(RecallCompilationBlockedException::class);
        $this->expectExceptionMessage("contradicts retired proposal 'retired'");

        $this->decide(
            guidance: [$this->guidance('g-global', ['*'])],
            retirements: [$this->retirement(['docs/'], tags: ['release'])],
            tags: ['release'],
        );
    }

    public function testARuleSelectedByItsTagIsStillBlockedByARetirement(): void
    {
        $this->expectException(RecallCompilationBlockedException::class);
        $this->expectExceptionMessage("contradicts retired proposal 'retired'");

        $this->decide(
            guidance: [$this->guidance('g-tag', ['src/'], tags: ['release'])],
            retirements: [$this->retirement(['docs/'])],
            tags: ['release'],
        );
    }

    public function testAGlobalRejectionBlocksAlsoAfterOneOfAnotherPath(): void
    {
        $this->expectException(RecallCompilationBlockedException::class);
        $this->expectExceptionMessage("contradicts rejected proposal 'rejected'");

        $this->decide(
            guidance: [$this->guidance('g-global', ['*'])],
            rejections: [$this->rejection(['docs/']), $this->rejection(['*'])],
        );
    }

    public function testAGlobalRetirementBlocksAlsoAfterOneOfAnotherPath(): void
    {
        $this->expectException(RecallCompilationBlockedException::class);
        $this->expectExceptionMessage("contradicts retired proposal 'retired'");

        $this->decide(
            guidance: [$this->guidance('g-global', ['*'])],
            retirements: [$this->retirement(['docs/']), $this->retirement(['*'])],
        );
    }

    public function testTheBriefingOfATaskWithoutFilesContainsTheGlobalConstraint(): void
    {
        $this->directory = sys_get_temp_dir() . '/recall-without-files-' . bin2hex(random_bytes(6));
        $root = $this->directory . '/learning';
        mkdir($root . '/constraints/active', 0777, true);
        foreach (['global' => ['*'], 'scoped' => ['src/']] as $name => $scope) {
            file_put_contents($root . '/constraints/active/constraint.' . $name . '.json', json_encode([
                'schema_version' => '1.0',
                'id' => 'constraint.' . $name,
                'engine' => 'phpstan',
                'rule_identifier' => 'project.' . $name,
                'scope' => $scope,
                'validation_commands' => ['vendor/bin/phpstan analyse ' . $name],
                'source_proposal' => 'proposal.' . $name,
                'status' => 'active',
            ], JSON_THROW_ON_ERROR));
        }

        ob_start();
        try {
            $result = (new RecallCompiler())->compile(new CompileRequest(
                learningRoot: $root,
                taskBrief: null,
                outputDirectory: $this->directory . '/output',
                compilationId: 'compilation.WITHOUT-FILES.test',
                inlineTask: new InlineCompileTask('WITHOUT-FILES', 'Prepare a handoff.', []),
            ));
        } finally {
            ob_end_clean();
        }

        self::assertStringContainsString('constraint.global', (string) file_get_contents($result->systemPath()));
        $validationPlan = (string) file_get_contents($result->validationPlanPath());
        self::assertStringContainsString('vendor/bin/phpstan analyse global', $validationPlan);
        self::assertStringNotContainsString('vendor/bin/phpstan analyse scoped', $validationPlan);
    }

    /**
     * @param list<string>             $files
     * @param list<RecallGuidance>     $guidance
     * @param list<ConstraintManifest> $constraints
     * @param list<RecallRejection>    $rejections
     * @param list<RecallRetirement>   $retirements
     * @param list<string>             $tags
     */
    private function decide(
        array $files = [],
        array $guidance = [],
        array $constraints = [],
        array $rejections = [],
        array $retirements = [],
        array $tags = [],
    ): RecallResult {
        return (new RecallDecisionEngine())->decide(
            new TaskBrief('T-1', '', $files, tags: $tags),
            $guidance,
            $rejections,
            [],
            $constraints,
            $retirements,
        );
    }

    /**
     * @param list<string> $scope
     * @param list<string> $tags
     */
    private function guidance(string $id, array $scope, string $target = 'MEMORY.md', array $tags = []): RecallGuidance
    {
        return new RecallGuidance($id, 'ADD', 'memory', $target, $scope, null, 'Rule ' . $id, 'Reason', null, [], 'approved', $tags);
    }

    /**
     * @param list<string> $scope
     * @param list<string> $subjectPatterns
     */
    private function constraint(string $id, array $scope, array $subjectPatterns = []): ConstraintManifest
    {
        return new ConstraintManifest($id, 'phpstan', 'rule.' . $id, $scope, ['vendor/bin/phpstan'], 'proposal.' . $id, 'active', subjectPatterns: $subjectPatterns);
    }

    /**
     * @param list<string> $scope
     * @param list<string> $tags
     */
    private function rejection(array $scope, string $target = 'MEMORY.md', array $tags = []): RecallRejection
    {
        return new RecallRejection('rejected', 'Not wanted.', $scope, 'ADD', $target, $tags);
    }

    /**
     * @param list<string> $scope
     * @param list<string> $tags
     */
    private function retirement(array $scope, string $target = 'MEMORY.md', array $tags = []): RecallRetirement
    {
        return new RecallRetirement('retired', 'No longer true.', $scope, 'ADD', $target, tags: $tags);
    }

    /** @return list<string> */
    private function guidanceIds(RecallResult $result): array
    {
        return array_map(static fn (RecallGuidance $guidance): string => $guidance->id, $result->selectedGuidance);
    }

    /** @return list<string> */
    private function constraintIds(RecallResult $result): array
    {
        return array_map(static fn (ConstraintManifest $constraint): string => $constraint->id, $result->selectedConstraints);
    }

    private function evaluated(RecallResult $result, string $id): EvaluatedGuidance
    {
        foreach ($result->evaluatedGuidance as $evaluated) {
            if ($evaluated->guidanceId === $id) {
                return $evaluated;
            }
        }

        self::fail('No evaluation for ' . $id);
    }

    private function removeDirectory(string $directory): void
    {
        foreach (array_diff(scandir($directory) ?: [], ['.', '..']) as $entry) {
            $path = $directory . '/' . $entry;
            is_dir($path) && !is_link($path) ? $this->removeDirectory($path) : unlink($path);
        }
        rmdir($directory);
    }
}
