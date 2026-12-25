<?php

declare(strict_types=1);

namespace voku\AgentRecallCompiler\Command;

use ErrorException;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use voku\AgentMap\Context\EditContextPolicy;
use voku\AgentRecallCompiler\BundledOperatingPromptManifest;
use voku\AgentRecallCompiler\CanonicalJson;
use voku\AgentRecallCompiler\Compilation\RecallCompilationService;
use voku\AgentRecallCompiler\Context\ContextExplainProjector;
use voku\AgentRecallCompiler\Context\LearningFindingExplainProjector;
use voku\AgentRecallCompiler\Context\LearningPrecedentExplainProjector;
use voku\AgentRecallCompiler\FeedbackAssessmentRenderer;
use voku\AgentRecallCompiler\FeedbackParser;
use voku\AgentRecallCompiler\InlineTaskBriefResolver;
use voku\AgentRecallCompiler\JsonTaskBriefResolver;
use voku\AgentRecallCompiler\OperatingPromptOutcomeDraftAugmenter;
use voku\AgentRecallCompiler\OperatingPromptRequest;
use voku\AgentRecallCompiler\Output\CompiledRecallOutputPaths;
use voku\AgentRecallCompiler\Provider\KanbanContextRecallProvider;
use voku\AgentRecallCompiler\Provider\ItpSourceHintsRecallProvider;
use voku\AgentRecallCompiler\Provider\LearningFindingRecallProvider;
use voku\AgentRecallCompiler\Provider\LearningNoteRecallProvider;
use voku\AgentRecallCompiler\Provider\LearningRecallProvider;
use voku\AgentRecallCompiler\Provider\MapRecallProvider;
use voku\AgentRecallCompiler\Provider\MemoryRecallProvider;
use voku\AgentRecallCompiler\Provider\OperatingPromptRecallProvider;
use voku\AgentRecallCompiler\Provider\ProjectCapabilityRecallProvider;
use voku\AgentRecallCompiler\Provider\ScopedDocumentRecallProvider;
use voku\AgentRecallCompiler\Provider\TaskContextRecallProvider;
use voku\AgentRecallCompiler\RecallCompilationBlockedException;
use voku\AgentRecallCompiler\RecallPromptBuilder;
use voku\AgentRecallCompiler\RecallRepository;
use voku\AgentRecallCompiler\RecallResult;
use voku\AgentRecallCompiler\RecallRootResolver;
use voku\AgentRecallCompiler\Rendering\CompiledBriefingRenderer;
use voku\AgentRecallCompiler\TaskBrief;
use voku\AgentRecallCompiler\Verification\CompiledVerificationPlan;
use voku\AgentRecallCompiler\Verification\VerificationArtifactWriter;
use voku\AgentRecallCompiler\Verification\VerificationContextLoader;
use voku\AgentRecallCompiler\Verification\VerificationPlanCompiler;

final class CompileCommand
{
    private readonly RecallRootResolver $rootResolver;
    private readonly RecallPromptBuilder $promptBuilder;

    public function __construct(private readonly bool $reportToStdout = true)
    {
        $this->rootResolver = new RecallRootResolver();
        $this->promptBuilder = new RecallPromptBuilder();
    }

    public static function optionParser(): OptionParser
    {
        return new OptionParser('compile', [
            new CommandOption('root', 'PATH', 'Learning root, or the project that has one (default: found from <cwd> upwards).'),
            new CommandOption('task-brief', 'PATH', 'Path to JSON task brief file.'),
            new CommandOption('output-dir', 'PATH', 'Compile output (default: <cwd>/.agent-loop/recall/<task-id>).'),
            new CommandOption('task', 'ID', 'Inline task ID selector.'),
            new CommandOption('description', 'DESC', 'Inline task description text.'),
            new CommandOption('file', 'PATH', 'Inline changed file path.', repeatable: true),
            new CommandOption('target', 'CLASS::METHOD', 'Exact agent-map edit target. Requires --map-index.', repeatable: true),
            new CommandOption('tag', 'LABEL', 'Inline relevance tag (domain/system/capability).', repeatable: true),
            new CommandOption('operating-prompt', 'JSON', 'Task-selected operating prompt request.', repeatable: true),
            new CommandOption('operating-prompt-source', 'bundled', 'Use the Recall-owned bundled consumer manifest.'),
            new CommandOption('operating-prompt-manifest', 'PATH', 'Versioned custom operating prompt manifest.', repeatable: true),
            new CommandOption('feedback', 'PATH', 'Untrusted peer-agent feedback file to assess (JSON or text).'),
            new CommandOption('map-index', 'PATH', 'Agent-map JSON or TOON index. Required when --target is used.'),
            new CommandOption('map-root', 'PATH', 'Project root used to verify map entries when the index came from another runtime.'),
            new CommandOption('map-search-index', 'PATH', 'Derived agent-map search database (agent-map search-index build). Adds ranked candidates.'),
            new CommandOption('map-search-limit', 'N', 'How many ranked candidates to include (default 8).'),
            new CommandOption('edit-focus', 'TEXT', 'Narrow target source context around this literal.', repeatable: true),
            new CommandOption('itp-source-hints', 'PATH', 'Optional JSON from itp-context-source-hints (checked against source hashes).'),
            new CommandOption('kanban-context', 'PATH', 'Optional stable JSON projection owned by the board integration.'),
            new CommandOption('document-manifest', 'PATH', 'Git-tracked scoped skill/ADR manifest.', repeatable: true),
            new CommandOption('compilation-id', 'ID', 'Stable ID for this compile session.'),
        ]);
    }

    /** @param list<string> $tokens */
    public function run(array $tokens): int
    {
        $parsed = self::optionParser()->parse($tokens);
        $rootConfig = $this->rootResolver->resolve($parsed->stringOption('root'));

        $targets = $parsed->stringOptions('target');
        $inlineOperatingPrompts = $this->parseOperatingPrompts($parsed->stringOptions('operating-prompt'));
        $briefPath = $parsed->stringOption('task-brief');
        if ($briefPath !== null) {
            $task = (new JsonTaskBriefResolver())->resolveFile($rootConfig->resolveArgument($briefPath));
            $this->assertNoInlineTask($parsed, $task->id);
            $task = $this->withAdditionalTargets($task, $targets);
            $task = $this->withAdditionalOperatingPrompts($task, $inlineOperatingPrompts);
        } else {
            $taskId = $parsed->stringOption('task');
            if ($taskId === null || trim($taskId) === '') {
                throw new InvalidArgumentException('compile requires --task-brief or inline option --task');
            }
            $task = (new InlineTaskBriefResolver())->resolve(
                $taskId,
                $parsed->stringOption('description') ?? '',
                $parsed->stringOptions('file'),
                tags: $parsed->stringOptions('tag'),
                targets: $targets,
                operatingPrompts: $inlineOperatingPrompts,
            );
        }

        $operatingPromptManifests = array_map($rootConfig->resolveArgument(...), $parsed->stringOptions('operating-prompt-manifest'));
        $operatingPromptSource = $parsed->stringOption('operating-prompt-source');
        if ($operatingPromptSource !== null) {
            if ($operatingPromptSource !== 'bundled') {
                throw new InvalidArgumentException('compile --operating-prompt-source must be bundled');
            }
            $operatingPromptManifests[] = BundledOperatingPromptManifest::consumer();
        }
        if ($task->operatingPrompts !== [] && $operatingPromptManifests === []) {
            throw new InvalidArgumentException('compile operating prompts require --operating-prompt-source bundled or at least one --operating-prompt-manifest');
        }

        $outputDir = $parsed->stringOption('output-dir') ?? '.';
        $compilationId = $parsed->stringOption('compilation-id') ?? $this->generateCompilationId($task->id);

        $feedbackPath = $parsed->stringOption('feedback');
        $feedback = ($feedbackPath !== null && trim($feedbackPath) !== '')
            ? (new FeedbackParser())->parseFile($feedbackPath)
            : null;

        $mapIndex = $parsed->stringOption('map-index');
        $mapRoot = $parsed->stringOption('map-root');
        $mapSearchIndex = $parsed->stringOption('map-search-index');
        $mapSearchLimitOption = $parsed->stringOption('map-search-limit');
        $mapSearchLimit = $mapSearchLimitOption === null ? 8 : (int) $mapSearchLimitOption;
        if ($mapSearchLimit < 1) {
            throw new InvalidArgumentException('compile --map-search-limit must be a positive integer');
        }
        if ($mapSearchIndex !== null && $mapIndex === null) {
            throw new InvalidArgumentException('compile --map-search-index requires --map-index');
        }
        $mapIndex = $mapIndex === null ? null : $rootConfig->resolveArgument($mapIndex);
        $mapRoot = $mapRoot === null ? null : $rootConfig->resolveArgument($mapRoot);
        $mapSearchIndex = $mapSearchIndex === null ? null : $rootConfig->resolveArgument($mapSearchIndex, mayBeMissing: true);
        $mapPolicy = new EditContextPolicy(
            focusTerms: $parsed->stringOptions('edit-focus'),
            includeRelatedContext: $parsed->stringOptions('edit-focus') === [],
        );

        try {
            $repository = new RecallRepository();
            $providers = [
                new TaskContextRecallProvider(),
                new MemoryRecallProvider($repository),
                new LearningRecallProvider($repository),
                new LearningNoteRecallProvider(),
                new LearningFindingRecallProvider(),
            ];
            if ($rootConfig->projectRoot !== null && $this->hasProjectCapabilityEvidence($rootConfig->projectRoot)) {
                $providers[] = new ProjectCapabilityRecallProvider($rootConfig->projectRoot);
            }
            if ($task->operatingPrompts !== []) {
                $providers[] = new OperatingPromptRecallProvider($operatingPromptManifests);
            }
            if ($task->targets !== [] && $mapIndex === null) {
                throw new InvalidArgumentException('compile targets require --map-index');
            }
            if ($mapIndex !== null) {
                $providers[] = new MapRecallProvider(
                    $mapIndex,
                    $mapRoot,
                    $mapPolicy,
                    searchDatabase: $mapSearchIndex,
                    searchLimit: $mapSearchLimit,
                );
            }
            $sourceHints = $parsed->stringOption('itp-source-hints');
            if ($sourceHints !== null) {
                $providers[] = new ItpSourceHintsRecallProvider($rootConfig->resolveArgument($sourceHints));
            }
            $kanbanContext = $parsed->stringOption('kanban-context');
            if ($kanbanContext !== null) {
                $providers[] = new KanbanContextRecallProvider($rootConfig->resolveArgument($kanbanContext));
            }
            foreach ($parsed->stringOptions('document-manifest') as $manifestPath) {
                $providers[] = new ScopedDocumentRecallProvider($rootConfig->resolveArgument($manifestPath));
            }
            $compilation = (new RecallCompilationService($providers))->compile($task, $rootConfig);
            $result = $compilation->result;
        } catch (RecallCompilationBlockedException $e) {
            $blockedMeta = $this->promptBuilder->buildMetaJson(
                $task,
                new RecallResult([], [], [$e->getMessage()]),
                $compilationId,
                [],
                true,
                $e->getMessage(),
            );
            $this->createDirectory($outputDir);
            $earlierArtifacts = $this->unchangedArtifacts($outputDir);
            $this->writeFile($outputDir . '/meta.json', $blockedMeta);
            // A blocked compile has no briefing. One left by an earlier compile would be read as the current one.
            // An embedding program may turn the warning of unlink() into an ErrorException.
            $failures = [];
            foreach ($earlierArtifacts as $path) {
                try {
                    $this->removeFileIfPresent($path);
                } catch (RuntimeException|ErrorException $removal) {
                    $failures[] = $removal->getMessage();
                }
            }

            throw $failures === [] ? $e : new RecallCompilationBlockedException(implode(' ', [$e->getMessage(), ...$failures]), 0, $e);
        }

        $verification = $this->compileVerification($task, $result, $compilation->facts, $mapIndex, $mapRoot, $mapPolicy);
        $verificationWriter = new VerificationArtifactWriter();

        $bundle = $compilation->bundle;
        $bundleDigest = CanonicalJson::digest($bundle);
        $contextExplain = (new ContextExplainProjector())->project(
            $compilation->effectiveTask,
            $compilation->facts,
            $result,
        );
        array_push(
            $contextExplain,
            ...(new LearningPrecedentExplainProjector())->project($compilation->facts, $result),
            ...(new LearningFindingExplainProjector())->project($compilation->facts),
        );
        usort($contextExplain, static fn (array $left, array $right): int => $left['id'] <=> $right['id']);
        $facts = [
            'schema_version' => '1.0',
            'bundle_sha256' => $bundleDigest,
            'facts' => $compilation->facts,
        ];
        $selectionReport = [
            'schema_version' => '1.0',
            'bundle_sha256' => $bundleDigest,
            'evaluated_guidance' => $bundle['evaluated_guidance'],
            'selected_guidance' => $bundle['selected_guidance'],
            'selected_constraints' => $bundle['selected_constraints'],
            'selected_rejections' => $bundle['selected_rejections'],
            'warnings' => $bundle['warnings'],
            'effective_scope' => $compilation->effectiveScope,
            'context_explain' => $contextExplain,
        ];
        // Both briefings are renderings of this one compile result; no second selection runs.
        $briefingRenderer = new CompiledBriefingRenderer($this->promptBuilder);
        $memory = $this->memoryFromFacts($compilation->facts);
        $systemMd = $briefingRenderer->renderBuilder($task, $memory, $result, $feedback, $compilation->facts, $bundleDigest, $contextExplain);
        $reviewerSystemMd = $briefingRenderer->renderReviewer($task, $memory, $result, $feedback, $compilation->facts, $bundleDigest, $contextExplain);
        $validationPlan = $this->promptBuilder->buildValidationPlan($compilation->effectiveTask, $result);
        /** @var array{plan: string, key: string}|null $verificationArtifacts */
        $verificationArtifacts = null;
        if ($verification !== null) {
            $verificationQuestions = $verificationWriter->renderQuestionsMarkdown($verification);
            $systemMd = rtrim($systemMd) . "\n\n" . $verificationQuestions;
            $reviewerSystemMd = rtrim($reviewerSystemMd) . "\n\n" . $verificationQuestions;
            $validationPlan = rtrim($validationPlan) . "\n\n" . $verificationWriter->renderValidationMarkdown($verification);
            $verificationArtifacts = [
                'plan' => $verificationWriter->renderPlan($verification),
                'key' => $verificationWriter->renderKey($verification),
            ];
        }
        $logDraft = (new OperatingPromptOutcomeDraftAugmenter())->augment(
            $this->promptBuilder->buildRecallLogDraft($task, $result, $compilationId),
            $task,
        );
        $bundleJson = CanonicalJson::pretty($bundle);
        $factsJson = CanonicalJson::pretty($facts);
        $selectionJson = CanonicalJson::pretty($selectionReport);

        // Draft files are edited after compilation and therefore deliberately
        // excluded. Immutable verification artifacts are included, including
        // the verifier-owned key, so stale keys cannot silently survive a map change.
        $outputHashes = [
            'system.md' => hash('sha256', $systemMd),
            'system.reviewer.md' => hash('sha256', $reviewerSystemMd),
            'validation-plan.md' => hash('sha256', $validationPlan),
            'recall.bundle.json' => hash('sha256', $bundleJson),
            'facts.json' => hash('sha256', $factsJson),
            'selection-report.json' => hash('sha256', $selectionJson),
        ];
        if ($verificationArtifacts !== null) {
            $outputHashes['verification-plan.json'] = hash('sha256', $verificationArtifacts['plan']);
            $outputHashes['verification-key.json'] = hash('sha256', $verificationArtifacts['key']);
        }

        $feedbackAssessment = null;
        if ($feedback !== null && !$feedback->isEmpty()) {
            $feedbackAssessment = (new FeedbackAssessmentRenderer())->render($task, $feedback, $compilationId);
        }

        $metaJson = $this->promptBuilder->buildMetaJson(
            $task,
            $result,
            $compilationId,
            $outputHashes,
            bundleDigest: $bundleDigest,
            snapshotDigest: $compilation->snapshot->digest(),
        );
        if ($verification !== null) {
            $metaJson = $this->withVerificationMetadata(
                $metaJson,
                $verification,
                $verificationArtifacts['plan'],
                $verificationArtifacts['key'],
            );
        }

        $this->createDirectory($outputDir);
        $this->writeFile($outputDir . '/system.md', $systemMd);
        $this->writeFile($outputDir . '/system.reviewer.md', $reviewerSystemMd);
        $this->writeFile($outputDir . '/meta.json', $metaJson);
        $this->writeFile($outputDir . '/validation-plan.md', $validationPlan);
        $this->writeFile($outputDir . '/recall.bundle.json', $bundleJson);
        $this->writeFile($outputDir . '/facts.json', $factsJson);
        $this->writeFile($outputDir . '/selection-report.json', $selectionJson);
        $this->writeFile($outputDir . '/recall-log.draft.json', $logDraft);
        $this->writeFile($outputDir . '/compilation-receipt.json', CanonicalJson::pretty([
            'schema_version' => '1.0',
            'compilation_id' => $compilationId,
            'bundle_sha256' => $bundleDigest,
            'created_at' => (new \DateTimeImmutable('now'))->format(\DateTimeInterface::ATOM),
        ]));
        if ($verification !== null) {
            $verificationWriter->write($outputDir, $verification);
        } else {
            $this->removeFileIfPresent($outputDir . '/verification-plan.json');
            $this->removeFileIfPresent($outputDir . '/verification-key.json');
        }
        if ($feedbackAssessment !== null) {
            $this->writeFile($outputDir . '/feedback-assessment.draft.json', $feedbackAssessment);
        }

        if ($this->reportToStdout) {
            fwrite(\STDOUT, sprintf("Briefing compiled successfully under: %s/\n", rtrim($outputDir, '/')));
            fwrite(\STDOUT, sprintf("- compilation ID: %s\n", $compilationId));
            fwrite(\STDOUT, sprintf("- system.md (selected guidance: %d, selected constraints: %d)\n", count($result->selectedGuidance), count($result->selectedConstraints)));
            $hasLearningRoot = is_dir($rootConfig->root);
            $learningRoot = $this->fromWorkingDirectory($rootConfig->root);
            fwrite(\STDOUT, $hasLearningRoot
                ? sprintf("- learning root: %s\n", $learningRoot)
                : sprintf("- no guidance was read: the learning root %s does not exist\n", $learningRoot));
            fwrite(\STDOUT, "- system.reviewer.md (reviewer rendering of the same compilation)\n");
            fwrite(\STDOUT, "- recall.bundle.json (canonical, replayable)\n");
            fwrite(\STDOUT, "- facts.json and selection-report.json\n");
            fwrite(\STDOUT, "- validation-plan.md\n");
            if ($verification !== null) {
                fwrite(\STDOUT, "- verification-plan.json (public questions, checklist, and gates)\n");
                fwrite(\STDOUT, "- verification-key.json (verifier-owned expected answers)\n");
            }
            $nothingToLog = $result->evaluatedGuidance === [] && $task->operatingPrompts === [];
            fwrite(\STDOUT, '- recall-log.draft.json' . match (true) {
                !$nothingToLog => '',
                $hasLearningRoot => ' (nothing to log: no guidance and no operating prompt applies)',
                default => ' (nothing to log)',
            } . "\n");
            if ($feedbackAssessment !== null) {
                fwrite(\STDOUT, "- feedback-assessment.draft.json (untrusted peer feedback to verify)\n");
            }
            if (!$nothingToLog) {
                fwrite(\STDOUT, $this->logOutcomeHandoff(rtrim($outputDir, '/') . '/recall-log.draft.json', $parsed->stringOption('root')));
            }
        }

        return 0;
    }

    /**
     * The draft is not evidence until log-outcome records it; name the command
     * that completes it, so a direct compile does not end at an unlogged draft.
     */
    private function logOutcomeHandoff(string $draftPath, ?string $explicitRoot): string
    {
        $command = 'vendor/bin/agent-recall-compiler log-outcome';
        if ($explicitRoot !== null && trim($explicitRoot) !== '') {
            $command .= ' --root=' . $this->shellArgument($explicitRoot);
        }
        $command .= ' --draft=' . $this->shellArgument($draftPath) . ' --by <actor> --commit <sha>';

        return "After implementation and validation, complete the draft and log it:\n"
            . '  ' . $command . "\n"
            . "  <actor>: who did the work (agent or human name)\n"
            . "  <sha>: the commit the outcome describes, or working-tree\n";
    }

    private function fromWorkingDirectory(string $path): string
    {
        $directory = rtrim(str_replace('\\', '/', (string) getcwd()), '/') . '/';

        return str_starts_with($path, $directory) ? substr($path, strlen($directory)) : $path;
    }

    private function createDirectory(string $directory): void
    {
        if (!is_dir($directory) && !mkdir($directory, 0777, true) && !is_dir($directory)) {
            throw new RuntimeException(sprintf('Directory "%s" was not created', $directory));
        }
    }

    private function shellArgument(string $value): string
    {
        return preg_match('~\A[A-Za-z0-9_./:@%+=,-]+\z~', $value) === 1 ? $value : escapeshellarg($value);
    }

    /** @param list<array<string, mixed>> $facts */
    private function compileVerification(
        TaskBrief $task,
        RecallResult $result,
        array $facts,
        ?string $mapIndex,
        ?string $mapRoot,
        EditContextPolicy $mapPolicy,
    ): ?CompiledVerificationPlan {
        if ($mapIndex === null || count($task->targets) !== 1) {
            return null;
        }

        $context = (new VerificationContextLoader())->load(
            $mapIndex,
            $mapRoot,
            $mapPolicy,
            $task->targets[0],
            $this->mapDigestFromFacts($facts),
        );

        return (new VerificationPlanCompiler($context->map))->compile(
            $task,
            $context->editContext,
            $result,
        );
    }

    /** @param list<array<string, mixed>> $facts */
    private function mapDigestFromFacts(array $facts): string
    {
        foreach ($facts as $fact) {
            if (($fact['id'] ?? null) !== 'map.snapshot') {
                continue;
            }
            $payload = is_array($fact['payload'] ?? null) ? $fact['payload'] : [];
            $digest = $payload['map_digest'] ?? null;
            if (is_string($digest) && $digest !== '') {
                return $digest;
            }
        }

        throw new LogicException('Target-aware verification requires the compiled map snapshot digest.');
    }

    private function withVerificationMetadata(
        string $metaJson,
        CompiledVerificationPlan $verification,
        string $planJson,
        string $keyJson,
    ): string {
        $meta = json_decode($metaJson, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($meta)) {
            throw new LogicException('Compiled metadata must decode to an object.');
        }
        /** @var array<string, mixed> $meta */
        $meta['verification_plan_sha256'] = 'sha256:' . hash('sha256', $planJson);
        $meta['verification_key_sha256'] = 'sha256:' . hash('sha256', $keyJson);
        $meta['verification_generator'] = $verification->plan->generator;

        return CanonicalJson::pretty($meta);
    }

    /** An inline task next to a brief would be ignored. `CompileRequest` refuses the two together as well. */
    private function assertNoInlineTask(ParsedOptions $options, string $briefTaskId): void
    {
        foreach (['description', 'file', 'tag'] as $name) {
            if ($options->stringOptions($name) !== []) {
                throw new InvalidArgumentException(sprintf(
                    'compile takes the task from --task-brief and does not use --%s. Put it into the brief.',
                    $name,
                ));
            }
        }

        $taskId = $options->stringOption('task');
        if ($taskId !== null && trim($taskId) !== $briefTaskId) {
            throw new InvalidArgumentException(sprintf(
                'compile got --task %s, but the task of --task-brief is %s.',
                $taskId,
                $briefTaskId,
            ));
        }
    }

    /** @param list<string> $targets */
    private function withAdditionalTargets(TaskBrief $task, array $targets): TaskBrief
    {
        $merged = $task->targets;
        foreach ($targets as $target) {
            $target = trim($target);
            if ($target !== '' && !in_array($target, $merged, true)) {
                $merged[] = $target;
            }
        }

        if ($merged === $task->targets) {
            return $task;
        }

        return new TaskBrief(
            id: $task->id,
            description: $task->description,
            files: $task->files,
            scopes: $task->scopes,
            nonGoals: $task->nonGoals,
            validation: $task->validation,
            status: $task->status,
            revision: $task->revision,
            sourcePath: $task->sourcePath,
            tags: $task->tags,
            behaviorAnchors: $task->behaviorAnchors,
            targets: $merged,
            operatingPrompts: $task->operatingPrompts,
            governedRun: $task->governedRun,
            acceptanceCriteria: $task->acceptanceCriteria,
        );
    }

    /** @param list<OperatingPromptRequest> $additional */
    private function withAdditionalOperatingPrompts(TaskBrief $task, array $additional): TaskBrief
    {
        if ($additional === []) {
            return $task;
        }

        $merged = $task->operatingPrompts;
        $seen = [];
        foreach ($merged as $request) {
            $seen[$request->id] = true;
        }
        foreach ($additional as $request) {
            if (isset($seen[$request->id])) {
                throw new InvalidArgumentException('task selects operating prompt more than once: ' . $request->id);
            }
            $seen[$request->id] = true;
            $merged[] = $request;
        }

        return new TaskBrief(
            id: $task->id,
            description: $task->description,
            files: $task->files,
            scopes: $task->scopes,
            nonGoals: $task->nonGoals,
            validation: $task->validation,
            status: $task->status,
            revision: $task->revision,
            sourcePath: $task->sourcePath,
            tags: $task->tags,
            behaviorAnchors: $task->behaviorAnchors,
            targets: $task->targets,
            operatingPrompts: $merged,
            governedRun: $task->governedRun,
            acceptanceCriteria: $task->acceptanceCriteria,
        );
    }

    /**
     * @param list<string> $jsonRequests
     * @return list<OperatingPromptRequest>
     */
    private function parseOperatingPrompts(array $jsonRequests): array
    {
        $requests = [];
        $seen = [];
        foreach ($jsonRequests as $jsonRequest) {
            try {
                $data = json_decode($jsonRequest, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException $exception) {
                throw new InvalidArgumentException('invalid --operating-prompt JSON: ' . $exception->getMessage(), 0, $exception);
            }
            if (!is_array($data)) {
                throw new InvalidArgumentException('--operating-prompt must be a JSON object');
            }
            try {
                /** @var array<string, mixed> $data */
                $request = OperatingPromptRequest::fromArray($data);
            } catch (\InvalidArgumentException $exception) {
                throw new InvalidArgumentException('invalid --operating-prompt: ' . $exception->getMessage(), 0, $exception);
            }
            if (isset($seen[$request->id])) {
                throw new InvalidArgumentException('inline operating prompt selected more than once: ' . $request->id);
            }
            $seen[$request->id] = true;
            $requests[] = $request;
        }

        return $requests;
    }

    private function hasProjectCapabilityEvidence(string $projectRoot): bool
    {
        $root = rtrim($projectRoot, '/\\');

        return is_file($root . '/composer.json') || is_dir($root . '/.github/workflows');
    }

    private function writeFile(string $path, string $content): void
    {
        if (file_put_contents($path, $content) === false) {
            throw new RuntimeException('Unable to write compile artifact: ' . $path);
        }
    }

    /**
     * The immutable artifacts in the output directory that still match the hash their meta.json recorded.
     * A file changed since then, one that cannot be read, a symbolic link and a file Recall did not write are not
     * among them.
     *
     * @return list<string>
     */
    private function unchangedArtifacts(string $outputDir): array
    {
        $paths = new CompiledRecallOutputPaths($outputDir);
        $meta = is_file($paths->identity()) && is_readable($paths->identity()) ? file_get_contents($paths->identity()) : false;
        $decoded = $meta === false ? null : json_decode($meta, true);
        $hashes = is_array($decoded) ? $decoded['output_hashes'] ?? null : null;
        if (!is_array($hashes)) {
            return [];
        }

        return array_values(array_filter(
            [
                $paths->briefing(),
                $paths->reviewerBriefing(),
                $paths->validationPlan(),
                $paths->bundle(),
                $paths->facts(),
                $paths->selectionReport(),
                $paths->verificationPlan(),
                $paths->verificationKey(),
            ],
            static fn (string $path): bool => is_file($path)
                && !is_link($path)
                && is_readable($path)
                && is_string($hashes[basename($path)] ?? null)
                && hash_file('sha256', $path) === $hashes[basename($path)],
        ));
    }

    private function removeFileIfPresent(string $path): void
    {
        if (!file_exists($path) && !is_link($path)) {
            return;
        }
        if (!unlink($path)) {
            throw new RuntimeException('Unable to remove stale compile artifact: ' . $path);
        }
    }

    private function generateCompilationId(string $taskId): string
    {
        $safeTaskId = preg_replace('/[^A-Za-z0-9_-]+/', '-', $taskId);
        if (!is_string($safeTaskId) || trim($safeTaskId) === '') {
            $safeTaskId = 'task';
        }

        return sprintf('compilation.%s.%s.%s', trim($safeTaskId, '-'), gmdate('Y-m-d-His'), bin2hex(random_bytes(4)));
    }

    /** @param list<array<string, mixed>> $facts */
    private function memoryFromFacts(array $facts): string
    {
        foreach ($facts as $fact) {
            if (($fact['type'] ?? null) !== 'memory') {
                continue;
            }
            $content = $fact['payload']['content'] ?? null;
            if (is_string($content)) {
                return $content;
            }
        }

        return '';
    }
}
