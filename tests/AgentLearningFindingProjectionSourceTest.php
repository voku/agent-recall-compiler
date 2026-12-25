<?php

declare(strict_types=1);

namespace voku\AgentRecallCompiler\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use voku\AgentRecallCompiler\Provider\AgentLearningFindingProjectionSource;
use voku\AgentRecallCompiler\Provider\LearningFindingProjection;
use voku\AgentRecallCompiler\Provider\LearningFindingRecallProvider;
use voku\AgentRecallCompiler\RecallRootConfig;

final class AgentLearningFindingProjectionSourceTest extends TestCase
{
    public function testMapsTheOwnerProjection(): void
    {
        $source = new AgentLearningFindingProjectionSource(FakeLearningCatalog::class);
        FakeLearningCatalog::$findings = [new FakeFindingProjection()];

        self::assertTrue($source->isAvailable());
        $findings = $source->openFindings('/learning/root');

        self::assertSame('/learning/root', FakeLearningCatalog::$requestedRoot);
        self::assertEquals([new LearningFindingProjection(
            'finding.a',
            'TASK-1',
            '2026-11-29T21:11:47+00:00',
            'Conclusion.',
            'Observation.',
            'high',
            ['src/'],
        )], $findings);
    }

    public function testALearningVersionWithoutThisReadContributesNothing(): void
    {
        foreach ([stdClass::class, 'voku\\AgentLearning\\NoSuchCatalog'] as $class) {
            $source = new AgentLearningFindingProjectionSource($class);

            self::assertFalse($source->isAvailable());
            self::assertFalse((new LearningFindingRecallProvider($source))->isAvailable(new RecallRootConfig(__DIR__, 'constraints/active')));
        }

        $this->expectException(RuntimeException::class);
        (new AgentLearningFindingProjectionSource(stdClass::class))->openFindings('/learning/root');
    }

    #[DataProvider('unusableProjections')]
    public function testAnUnusableOwnerProjectionIsAnErrorThatNamesTheFinding(mixed $findings, string $message): void
    {
        FakeLearningCatalog::$findings = $findings;

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($message);
        (new AgentLearningFindingProjectionSource(FakeLearningCatalog::class))->openFindings('/learning/root');
    }

    /** @return iterable<string, array{mixed, string}> */
    public static function unusableProjections(): iterable
    {
        yield 'no list' => ['findings', 'must return a list'];
        yield 'untyped entry' => [[['id' => 'finding.a']], 'must return typed projections'];
        yield 'not validated' => [[new FakeFindingProjection(['status' => 'candidate'])], 'finding.a, which is not validated'];
        yield 'no conclusion' => [[new FakeFindingProjection(['validated_conclusion' => null])], 'finding.a requires non-empty validated_conclusion'];
        yield 'no confirmation time' => [[new FakeFindingProjection(['validated_at' => null])], 'finding.a requires non-empty validated_at'];
        yield 'empty id' => [[new FakeFindingProjection(['id' => ' '])], 'requires non-empty id'];
        yield 'scope is no list' => [[new FakeFindingProjection(['scope' => 'src/'])], 'finding.a requires array scope'];
        yield 'scope entry is no string' => [[new FakeFindingProjection(['scope' => [1]])], 'finding.a requires strings in scope'];
    }

    public function testAConfirmationTimeWithoutADateNamesTheFinding(): void
    {
        FakeLearningCatalog::$findings = [new FakeFindingProjection(['validated_at' => 'yesterday'])];

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Finding "finding.a" requires a confirmation time that starts with a date');
        (new AgentLearningFindingProjectionSource(FakeLearningCatalog::class))->openFindings('/learning/root');
    }

    public function testValuesThatTheOwnerAcceptsAreNoError(): void
    {
        FakeLearningCatalog::$findings = [new FakeFindingProjection(['scope' => ['docs/', ' ', 'docs/'], 'validated_at' => '2026-9-9T03:00:00+00:00'])];
        $findings = (new AgentLearningFindingProjectionSource(FakeLearningCatalog::class))->openFindings('/learning/root');

        self::assertSame(['docs/'], $findings[0]->scope);
        self::assertSame('2026-9-9T03:00:00+00:00', $findings[0]->confirmedAt);
    }

    #[DataProvider('unusableValues')]
    public function testDirectConstructionIsAsStrict(
        string $id = 'finding.a',
        string $taskId = 'TASK-1',
        string $confirmedAt = '2026-11-29T21:11:47+00:00',
        string $conclusion = 'Conclusion.',
        string $observation = 'Observation.',
        string $confidence = 'high',
        string $scope = 'src/',
    ): void {
        $this->expectException(InvalidArgumentException::class);
        new LearningFindingProjection($id, $taskId, $confirmedAt, $conclusion, $observation, $confidence, [$scope]);
    }

    /** @return iterable<string, array<string, string>> */
    public static function unusableValues(): iterable
    {
        yield 'id' => ['id' => ''];
        yield 'task id' => ['taskId' => ' '];
        yield 'confirmation time' => ['confirmedAt' => 'yesterday'];
        yield 'conclusion' => ['conclusion' => ''];
        yield 'observation' => ['observation' => ''];
        yield 'confidence' => ['confidence' => ''];
        yield 'scope entry' => ['scope' => ' '];
    }
}

final class FakeLearningCatalog
{
    public static mixed $findings = [];
    public static ?string $requestedRoot = null;

    public function __construct(string $root)
    {
        self::$requestedRoot = $root;
    }

    public function openValidatedFindings(): mixed
    {
        return self::$findings;
    }
}

final readonly class FakeFindingProjection
{
    /** @param array<string, mixed> $changes */
    public function __construct(private array $changes = [])
    {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => 'finding.a',
            'status' => 'validated',
            'task_id' => 'TASK-1',
            'created_at' => '2026-11-28T21:11:47+00:00',
            'validated_at' => '2026-11-29T21:11:47+00:00',
            'observation' => 'Observation.',
            'validated_conclusion' => 'Conclusion.',
            'confidence' => 'high',
            'scope' => ['src/'],
            ...$this->changes,
        ];
    }
}
