<?php

declare(strict_types=1);

namespace voku\AgentRecallCompiler\Tests;

use PHPUnit\Framework\TestCase;
use voku\AgentRecallCompiler\BundledOperatingPromptManifest;
use voku\AgentRecallCompiler\OperatingPromptArgument;
use voku\AgentRecallCompiler\OperatingPromptCatalog;
use voku\AgentRecallCompiler\OperatingPromptRecipe;
use voku\AgentRecallCompiler\OperatingPromptRequest;

final class OperatingPromptCatalogApiTest extends TestCase
{
    public function testBundledCatalogProjectsDeterministicTypedMetadata(): void
    {
        $catalog = OperatingPromptCatalog::bundled();
        $recipes = $catalog->recipes();
        $ids = array_map(static fn (OperatingPromptRecipe $recipe): string => $recipe->id, $recipes);
        $sorted = $ids;
        sort($sorted, SORT_STRING);

        self::assertSame($sorted, $ids);
        self::assertContains('discovery-first', $ids);
        self::assertContains('execute-plan-with-blind-spot-check', $ids);
        self::assertContains('refine-l1-contract', $ids);
        self::assertContains('reproduce-before-fix', $ids);
        self::assertContains('regression-hunt', $ids);

        $recipe = $catalog->recipe('regression-hunt');
        self::assertSame('Hunt regressions', $recipe->title);
        self::assertSame(OperatingPromptRecipe::PURPOSE_REVIEW, $recipe->purpose);
        self::assertSame(2, $recipe->level);
        self::assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', $recipe->templateSha256);
        self::assertCount(1, $recipe->arguments);
        self::assertSame('minimum_findings', $recipe->arguments[0]->name);
        self::assertSame(OperatingPromptArgument::TYPE_INTEGER, $recipe->arguments[0]->type);
        self::assertSame(1, $recipe->arguments[0]->minimum);
    }

    public function testOnlyTheSelectedPurposeContributesToRenderingAndIdentity(): void
    {
        $path = BundledOperatingPromptManifest::consumer();
        $bundled = OperatingPromptCatalog::bundled();
        $provider = new OperatingPromptCatalog([$path]);
        $prompts = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR)['prompts'];
        $templates = array_column($prompts, 'template', 'id');
        $seen = [];
        foreach ($bundled->recipes() as $recipe) {
            $presentation = $recipe->presentation;
            self::assertNotNull($presentation);
            $seen[$recipe->purpose] = $presentation['example'];
            $arguments = [];
            foreach ($recipe->arguments as $argument) {
                $arguments[$argument->name] = $argument->examples[0];
            }
            $request = new OperatingPromptRequest($recipe->id, $arguments);
            $preview = $bundled->preview($request);
            self::assertNotNull($preview->content);
            $suffix = "\n\nPresentation when useful and permitted by the output contract: " . $presentation['hint']
                . "\nIllustration only: " . $presentation['example'];
            self::assertStringEndsWith($suffix, $preview->content);
            self::assertSame(1, substr_count($preview->content, 'Illustration only: '));
            self::assertSame(hash('sha256', trim($templates[$recipe->id]) . $suffix), $preview->templateSha256);
            self::assertSame($preview->content, $provider->preview($request)->content);
            self::assertSame($preview->templateSha256, $provider->recipe($recipe->id)->templateSha256);
        }
        self::assertCount(8, array_unique($seen));
        self::assertStringContainsString('[ ]', $seen['plan'] ?? '');
        self::assertStringContainsString('Blocked', $seen['report'] ?? '');
    }

    public function testRecipeRejectsInvalidRuntimeAliasAndIntentLists(): void
    {
        $rejectedCases = 0;

        foreach ([
            ['aliases' => [''], 'intents' => []],
            ['aliases' => [], 'intents' => ['  ']],
            ['aliases' => [1 => 'alias'], 'intents' => []],
            ['aliases' => [], 'intents' => [2 => 'intent']],
        ] as $values) {
            try {
                new OperatingPromptRecipe(
                    id: 'review-example',
                    title: 'Review example',
                    description: 'Checks runtime metadata',
                    level: 1,
                    purpose: OperatingPromptRecipe::PURPOSE_REVIEW,
                    arguments: [],
                    sourceRef: 'owner.json#review-example',
                    templateSha256: hash('sha256', 'template'),
                    aliases: $values['aliases'], // @phpstan-ignore argument.type (intentional malformed host input)
                    intents: $values['intents'], // @phpstan-ignore argument.type (intentional malformed host input)
                );
                self::fail('Invalid metadata was accepted');
            } catch (\InvalidArgumentException) {
                ++$rejectedCases;
            }
        }

        self::assertSame(4, $rejectedCases);
    }

    public function testPreviewIsDeterministicAndDoesNotPersistAnything(): void
    {
        $catalog = OperatingPromptCatalog::bundled();
        $request = new OperatingPromptRequest('regression-hunt', ['minimum_findings' => 3]);

        $first = $catalog->preview($request);
        $second = $catalog->preview($request);

        self::assertTrue($first->validation->valid);
        self::assertSame($first->content, $second->content);
        self::assertSame($first->templateSha256, $second->templateSha256);
        self::assertNotNull($first->content);
        self::assertStringContainsString('at least 3 concrete high-risk regression hypotheses', $first->content);
    }

    public function testContinuationAndReportingKeepDifferentResponsibilities(): void
    {
        $catalog = OperatingPromptCatalog::bundled();
        $work = $catalog->preview(new OperatingPromptRequest('continue-until-done', [
            'done_condition' => 'Pay remains visible at 320px',
        ]));
        $report = $catalog->preview(new OperatingPromptRequest('evidence-report'));

        self::assertNotNull($work->content);
        self::assertNotNull($report->content);
        self::assertStringContainsString('Pay remains visible at 320px', $work->content);
        self::assertStringContainsString('repeat the affected check after each fix', $work->content);
        self::assertStringContainsString('fresh review when permitted', $work->content);
        self::assertStringContainsString('HUMAN_DECISION_REQUIRED', $work->content);
        self::assertStringContainsString('where to look first', $report->content);
        self::assertStringNotContainsString('repeat the affected check after each fix', $report->content);
    }

    public function testRefineL1ContractRecipeKeepsRefinementLocal(): void
    {
        $preview = OperatingPromptCatalog::bundled()->preview(new OperatingPromptRequest('refine-l1-contract'));

        self::assertTrue($preview->validation->valid);
        self::assertNotNull($preview->content);
        self::assertStringContainsString('semantic delta, not a fresh planning pass', $preview->content);
        self::assertStringContainsString('brevity budget', $preview->content);
        self::assertStringContainsString(
            'Never let a subordinate artifact become more specified than the executable decision it exists to support.',
            $preview->content,
        );
    }

    public function testValidationFailsClosedForMissingExtraWrongTypeAndBounds(): void
    {
        $catalog = OperatingPromptCatalog::bundled();

        $missing = $catalog->validate(new OperatingPromptRequest('regression-hunt'));
        self::assertFalse($missing->valid);
        self::assertSame(
            ['operating prompt regression-hunt is missing argument: minimum_findings'],
            $missing->errors,
        );

        $wrongType = $catalog->validate(new OperatingPromptRequest('regression-hunt', ['minimum_findings' => '3']));
        self::assertFalse($wrongType->valid);
        self::assertSame(
            ['operating prompt regression-hunt argument minimum_findings must be integer'],
            $wrongType->errors,
        );

        $belowMinimum = $catalog->validate(new OperatingPromptRequest('regression-hunt', ['minimum_findings' => 0]));
        self::assertFalse($belowMinimum->valid);
        self::assertSame(
            ['operating prompt regression-hunt argument minimum_findings must be >= 1'],
            $belowMinimum->errors,
        );

        $extra = $catalog->validate(new OperatingPromptRequest('reproduce-before-fix', ['unexpected' => true]));
        self::assertFalse($extra->valid);
        self::assertSame(
            ['operating prompt reproduce-before-fix received unknown argument: unexpected'],
            $extra->errors,
        );
    }

    public function testLegacyManifestWithoutPresentationMetadataPreservesScalarArgumentCompatibility(): void
    {
        $directory = sys_get_temp_dir() . '/agent-recall-catalog-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($directory, 0777, true));
        $manifest = $directory . '/operating-prompts.json';
        self::assertNotFalse(file_put_contents($manifest, json_encode([
            'schema_version' => '1.0',
            'prompts' => [[
                'id' => 'legacy-prompt',
                'level' => 1,
                'template' => 'Run {{count}} checks.',
            ]],
        ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)));

        try {
            $catalog = new OperatingPromptCatalog([$manifest, BundledOperatingPromptManifest::consumer()]);
            $recipe = $catalog->recipe('legacy-prompt');
            self::assertSame(OperatingPromptRecipe::PURPOSE_UNSPECIFIED, $recipe->purpose);
            self::assertNull($recipe->presentation);
            self::assertSame(hash('sha256', 'Run {{count}} checks.'), $recipe->templateSha256);
            self::assertSame('Run 2 checks.', $catalog->preview(new OperatingPromptRequest('legacy-prompt', ['count' => 2]))->content);
            self::assertSame(OperatingPromptArgument::TYPE_SCALAR, $recipe->arguments[0]->type);
            self::assertTrue($catalog->preview(new OperatingPromptRequest('legacy-prompt', ['count' => 2]))->validation->valid);
            self::assertTrue($catalog->preview(new OperatingPromptRequest('legacy-prompt', ['count' => 'two']))->validation->valid);
        } finally {
            self::assertTrue(unlink($manifest));
            self::assertTrue(rmdir($directory));
        }
    }
}
