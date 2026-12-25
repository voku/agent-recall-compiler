<?php

declare(strict_types=1);

namespace voku\AgentRecallCompiler\Review;

use InvalidArgumentException;
use RuntimeException;
use voku\AgentRecallCompiler\Command\CommandOption;
use voku\AgentRecallCompiler\Command\OptionParser;
use voku\AgentRecallCompiler\Command\ParsedOptions;
use voku\AgentRecallCompiler\Output\CompiledRecallOutputReader;
use voku\AgentRecallCompiler\RecallRootResolver;

final class ReviewCli
{
    private const string FORMER_DIRECTORY = '.agent-recall/current';

    /** @var list<ReviewCoverageClaim> */
    private array $coverageClaims = [];

    private ?ReviewCheckpoint $reviewCheckpoint = null;

    /**
     * @param bool $rootNamesWorkspace Whether `--root` replaces the workspace, as on the command line. A host such as
     *                                 agent-loop passes its workspace here, and its own `--root` has no effect.
     */
    public function __construct(
        private readonly string $workspacePath,
        private readonly bool $rootNamesWorkspace = false,
    ) {}

    /**
     * The same CLI with unverified implementing-agent coverage claims for the `blindspots` and `code` prompts.
     *
     * Claims cannot be expressed as argv, so an embedding host that owns them (for example `voku/agent-loop`,
     * which records them on its Contract) passes them here. They reach the semantic prompts only, never the
     * audit report or its digest, exactly as through `ReviewAuditPreparer::prepare()`.
     *
     * @param list<ReviewCoverageClaim> $claims
     */
    public function withCoverageClaims(array $claims): self
    {
        $cli = clone $this;
        $cli->coverageClaims = ReviewCoverageClaimList::fromList($claims)->claims;

        return $cli;
    }

    /**
     * The same CLI with a host-recorded independent review checkpoint for the `blindspots` audit.
     *
     * A governed host records its review as workflow state, which argv cannot carry, so the host that owns
     * it passes it here. The audit report names its source instead of warning `missing_review_checkpoint`.
     */
    public function withReviewCheckpoint(?ReviewCheckpoint $checkpoint): self
    {
        $cli = clone $this;
        $cli->reviewCheckpoint = $checkpoint;

        return $cli;
    }

    /** @param list<string> $argv */
    public function run(array $argv): int
    {
        $tokens = $argv;
        array_shift($tokens);
        $command = array_shift($tokens) ?? 'help';

        if (in_array($command, ['help', '--help', '-h', ''], true)) {
            echo self::usage();
            return 0;
        }

        if (!in_array($command, ['blindspots', 'code', 'first-draft'], true)) {
            return $this->unknownCommand($command);
        }

        if (OptionParser::asksForHelp($tokens)) {
            echo self::usage();
            return 0;
        }

        try {
            if ($command === 'first-draft') {
                (new OptionParser('review first-draft', []))->parse($tokens);
                echo (new FirstDraftReviewPromptBuilder())->build() . "\n";
                return 0;
            }

            $parsed = self::optionParser($command)->parse($tokens);
        } catch (InvalidArgumentException $exception) {
            fwrite(\STDERR, '[ERROR] ' . $exception->getMessage() . "\n");
            return 1;
        }
        $taskId = $parsed->arguments[0] ?? '';
        if (!BlindSpotReviewer::isValidTaskId($taskId)) {
            fwrite(\STDERR, "[ERROR] Invalid or missing task id. Use an alphanumeric first character followed by letters, numbers, dots, underscores, or hyphens.\n");
            return 1;
        }

        $root = $parsed->stringOption('root');
        if ($root === null || !$this->rootNamesWorkspace) {
            return $this->review($command, $taskId, $parsed);
        }

        try {
            $workspacePath = $this->workspaceNamedBy($root, $taskId, trim($parsed->stringOption('output-dir') ?? ''));
        } catch (RuntimeException $exception) {
            fwrite(\STDERR, '[ERROR] ' . $exception->getMessage() . "\n");
            return 1;
        }

        return $this->inWorkspace($workspacePath)->review($command, $taskId, $parsed);
    }

    /** The project that `--root` names, by its directory or by its learning root as for `compile`. */
    private function workspaceNamedBy(string $root, string $taskId, string $outputDir): string
    {
        $directory = realpath($root);
        if ($directory === false || !is_dir($directory)) {
            throw new RuntimeException('Option --root names no directory: ' . $root);
        }
        $directory = str_replace('\\', '/', $directory);
        $resolver = new RecallRootResolver();
        $rootConfig = $resolver->resolve($root);
        $learningRoot = $rootConfig->root;
        $project = $resolver->projectDirectory($learningRoot, $root) ?? $rootConfig->projectRoot ?? $directory;
        $workingDirectory = str_replace('\\', '/', (string) getcwd());
        // `compile` writes below the working directory. That is the only clue if no project names the learning root.
        $isUnclaimed = $project === $learningRoot;

        if (str_starts_with($outputDir, '/')) {
            return match (true) {
                str_starts_with($outputDir, $project . '/') => $project,
                str_starts_with($outputDir, $learningRoot . '/') => $learningRoot,
                $isUnclaimed && str_starts_with($outputDir, $workingDirectory . '/') => $workingDirectory,
                default => $project,
            };
        }

        // Output may also lie below the learning root, where `--root` used to start every path.
        $directories = $outputDir === '' ? [self::compileDirectory($taskId), self::FORMER_DIRECTORY] : [$outputDir];
        foreach ([$project, $learningRoot] as $workspace) {
            foreach ($directories as $candidate) {
                if (ReviewedOutput::existsFor($workspace . '/' . $candidate, $taskId)) {
                    return $workspace;
                }
            }
        }

        if ($isUnclaimed) {
            $reader = new CompiledRecallOutputReader();
            foreach ($directories as $candidate) {
                if ($reader->read($workingDirectory . '/' . $candidate)?->describesTask($taskId) === true) {
                    return $workingDirectory;
                }
            }
        }

        return $project;
    }

    private function inWorkspace(string $workspacePath): self
    {
        $cli = new self($workspacePath);
        $cli->coverageClaims = $this->coverageClaims;
        $cli->reviewCheckpoint = $this->reviewCheckpoint;

        return $cli;
    }

    private function review(string $command, string $taskId, ParsedOptions $parsed): int
    {
        $outputDir = $parsed->stringOption('output-dir');
        if ($outputDir === null || trim($outputDir) === '') {
            $outputDir = $this->defaultOutputDirectory($taskId);
        }

        try {
            return $command === 'blindspots'
                ? $this->runBlindspots(
                    $taskId,
                    $outputDir,
                    $this->contractRevision($parsed),
                    $this->implementationSnapshot($parsed),
                    $this->promptOptions($parsed),
                )
                : $this->runCode($taskId, $outputDir, $this->promptOptions($parsed));
        } catch (RuntimeException|InvalidArgumentException $exception) {
            fwrite(\STDERR, '[ERROR] ' . $exception->getMessage() . "\n");
            return 1;
        }
    }

    /** Where `compile` writes by default, or the former shared directory for a task that was not compiled there. */
    private function defaultOutputDirectory(string $taskId): string
    {
        $directory = self::compileDirectory($taskId);

        return is_file(rtrim($this->workspacePath, '/') . '/' . $directory . '/meta.json') ? $directory : self::FORMER_DIRECTORY;
    }

    private static function compileDirectory(string $taskId): string
    {
        return '.agent-loop/recall/' . $taskId;
    }

    private function runBlindspots(
        string $taskId,
        string $outputDir,
        ?int $contractRevision,
        ?string $implementationSnapshot,
        ReviewPromptOptions $promptOptions,
    ): int {
        if (($contractRevision === null) !== ($implementationSnapshot === null)) {
            throw new RuntimeException('--contract-revision and --implementation-snapshot must be provided together.');
        }

        $artifact = (new ReviewAuditPreparer($this->workspacePath))->prepare(
            taskId: $taskId,
            outputDirectory: $outputDir,
            contractRevision: $contractRevision,
            implementationSnapshot: $implementationSnapshot,
            promptOptions: $promptOptions,
            coverageClaims: $this->coverageClaims,
            reviewCheckpoint: $this->reviewCheckpoint,
        );
        $report = $artifact->report;

        $base = rtrim($outputDir, '/') . '/reviews/' . $taskId . '.blindspots';
        echo 'Deterministic blind-spot evidence audit for ' . $taskId . ': ' . $report->status() . "\n";
        echo 'Audit Markdown report: ' . $base . ".md\n";
        echo 'Audit JSON report: ' . $base . ".json\n";
        echo 'Semantic L2 review prompt: ' . $base . ".prompt.md\n";
        echo 'Audit findings: ' . count($report->findings) . "\n";
        echo "Semantic review: NOT EXECUTED by this command; the emitted L2 prompt is the handoff for that review.\n";

        return $report->status() === 'fail' ? 1 : 0;
    }

    private function runCode(string $taskId, string $outputDir, ReviewPromptOptions $promptOptions): int
    {
        $prompt = (new CodeReviewPromptBuilder($this->workspacePath))->build($taskId, $outputDir, $promptOptions, $this->coverageClaims);
        $relativeDirectory = rtrim($outputDir, '/') . '/reviews';
        $directory = str_starts_with($relativeDirectory, '/') ? $relativeDirectory : rtrim($this->workspacePath, '/') . '/' . $relativeDirectory;
        if (!is_dir($directory) && !mkdir($directory, 0o775, true) && !is_dir($directory)) {
            throw new RuntimeException('Unable to create review directory: ' . $directory);
        }

        $path = $directory . '/' . $taskId . '.code.prompt.md';
        ReviewFileWriter::write($this->workspacePath, $path, $prompt);

        echo 'Review code prompt for ' . $taskId . ': ' . $relativeDirectory . '/' . $taskId . ".code.prompt.md\n";

        return 0;
    }

    private function unknownCommand(string $command): int
    {
        fwrite(\STDERR, "Unknown review command: {$command}\n\n");
        fwrite(\STDERR, self::usage());
        return 1;
    }

    public static function usage(): string
    {
        return <<<'TXT'
agent-recall-compiler review - deterministic evidence audits and review-prompt helpers.

Usage:
  agent-recall-compiler review help
  agent-recall-compiler review first-draft
  agent-recall-compiler review blindspots <task-id> [--output-dir PATH] [--language TAG] [--tone measured|direct|unflinching] [--focus TEXT] [--contract-revision N --implementation-snapshot sha256:DIGEST]
  agent-recall-compiler review code <task-id> [--output-dir PATH] [--language TAG]

Commands:
  help                  Show review help.
  first-draft           Print a compact context-light falsification lens for manual or automated review.
  blindspots <task-id>  Run a deterministic prerequisite/evidence audit and emit the semantic L2 blind-spot review prompt. The command does not execute that semantic review.
  code <task-id>        Generate an L2 code-review prompt from recall artifacts and task files.

Options of blindspots and code, as --name VALUE or --name=VALUE:

TXT . self::optionParser('blindspots')->describeOptions();
    }

    private static function optionParser(string $command): OptionParser
    {
        $options = [
            new CommandOption('root', 'PATH', 'Project that relative paths start from, or its learning root (default: <cwd>). A host such as agent-loop passes its own project and ignores this option.'),
            new CommandOption('output-dir', 'PATH', 'Recall output directory of the task (default: .agent-loop/recall/<task-id>, or .agent-recall/current if that has none).'),
            // A host such as agent-loop appends its configured language and tone; the first value wins.
            new CommandOption('language', 'TAG', 'Language of the review (default: en). The first value wins.', repeatable: true),
            new CommandOption('tone', 'measured|direct|unflinching', 'Tone of the review (default: measured). The first value wins.', repeatable: true),
            new CommandOption('focus', 'TEXT', 'One line the review looks at first.'),
        ];
        if ($command === 'blindspots') {
            $options[] = new CommandOption('contract-revision', 'N', 'Contract revision, for blindspots only. Requires --implementation-snapshot.');
            $options[] = new CommandOption('implementation-snapshot', 'sha256:DIGEST', 'Snapshot digest, for blindspots only. Requires --contract-revision.');
        }

        return new OptionParser('review ' . $command, $options, maxArguments: 1);
    }

    private function promptOptions(ParsedOptions $options): ReviewPromptOptions
    {
        return new ReviewPromptOptions(
            language: $options->stringOption('language') ?? 'en',
            tone: $options->stringOption('tone') ?? 'measured',
            focus: $options->stringOption('focus'),
        );
    }

    private function contractRevision(ParsedOptions $options): ?int
    {
        $value = $options->stringOption('contract-revision');
        if ($value === null) {
            return null;
        }
        if (filter_var($value, FILTER_VALIDATE_INT) === false || (int) $value < 1) {
            throw new RuntimeException('--contract-revision requires a positive integer.');
        }

        return (int) $value;
    }

    private function implementationSnapshot(ParsedOptions $options): ?string
    {
        $value = $options->stringOption('implementation-snapshot');
        if ($value === null) {
            return null;
        }
        $value = trim($value);
        if (preg_match('/^sha256:[a-f0-9]{64}$/', $value) !== 1) {
            throw new RuntimeException('--implementation-snapshot must be a sha256:<64 lowercase hex> digest.');
        }

        return $value;
    }
}
