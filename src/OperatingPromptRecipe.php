<?php

declare(strict_types=1);

namespace voku\AgentRecallCompiler;

use InvalidArgumentException;

final readonly class OperatingPromptRecipe
{
    public const string PURPOSE_EXECUTE = 'execute';
    public const string PURPOSE_HANDOFF = 'handoff';
    public const string PURPOSE_PLAN = 'plan';
    public const string PURPOSE_RECOVER = 'recover';
    public const string PURPOSE_REPORT = 'report';
    public const string PURPOSE_REVIEW = 'review';
    public const string PURPOSE_SIMPLIFY = 'simplify';
    public const string PURPOSE_START = 'start';
    public const string PURPOSE_UNSPECIFIED = 'unspecified';

    private const array PRESENTATION = [
        self::PURPOSE_EXECUTE => [
            'hint' => 'Pair the change with observed evidence.',
            'example' => 'Fixed the page boundary. The failing page-two test now passes.',
        ],
        self::PURPOSE_HANDOFF => [
            'hint' => 'Give the next reader a starting point and the remaining uncertainty.',
            'example' => 'Start at Cache::get(). Concurrent expiry is still untested.',
        ],
        self::PURPOSE_PLAN => [
            'hint' => 'Use a checklist of verifiable steps.',
            'example' => '- [ ] Reproduce the empty last page before editing the query.',
        ],
        self::PURPOSE_RECOVER => [
            'hint' => 'Connect the failed attempt to a different next check.',
            'example' => 'The clean build still fails. Compare the locked dependency versions.',
        ],
        self::PURPOSE_REPORT => [
            'hint' => 'Separate completed, active and blocked work.',
            'example' => 'Completed: local tests. Active: CI. Blocked: review awaits CI.',
        ],
        self::PURPOSE_REVIEW => [
            'hint' => 'Ground each finding in a location, consequence and fix.',
            'example' => 'Cache.php:42: A missing expiry deletes valid entries. Check the key first.',
        ],
        self::PURPOSE_SIMPLIFY => [
            'hint' => 'Name what can go and the behavior to preserve.',
            'example' => 'Inline the single-use wrapper. Preserve the timeout override.',
        ],
        self::PURPOSE_START => [
            'hint' => 'Lead with the unresolved question and the evidence needed.',
            'example' => 'Which writer produced this entry? Check the stored schema version.',
        ],
    ];

    /** @var array{hint: string, example: string}|null */
    public ?array $presentation;

    /** @var 1|2 */
    public int $level;

    /** @var self::PURPOSE_* */
    public string $purpose;

    /**
     * @param list<OperatingPromptArgument> $arguments
     * @param list<string> $aliases
     * @param list<string> $intents
     */
    public function __construct(
        public string $id,
        public string $title,
        public string $description,
        int $level,
        string $purpose,
        public array $arguments,
        public string $sourceRef,
        public string $templateSha256,
        public array $aliases = [],
        public array $intents = [],
    ) {
        if (preg_match('/\A[a-z][a-z0-9._-]*\z/', $id) !== 1) {
            throw new InvalidArgumentException('operating prompt id must match [a-z][a-z0-9._-]*: ' . $id);
        }
        if (trim($title) === '' || trim($description) === '') {
            throw new InvalidArgumentException('operating prompt title and description must not be empty: ' . $id);
        }
        if ($level !== 1 && $level !== 2) {
            throw new InvalidArgumentException('operating prompt level must be 1 or 2: ' . $id);
        }
        if (!in_array($purpose, [
            self::PURPOSE_EXECUTE,
            self::PURPOSE_HANDOFF,
            self::PURPOSE_PLAN,
            self::PURPOSE_RECOVER,
            self::PURPOSE_REPORT,
            self::PURPOSE_REVIEW,
            self::PURPOSE_SIMPLIFY,
            self::PURPOSE_START,
            self::PURPOSE_UNSPECIFIED,
        ], true)) {
            throw new InvalidArgumentException('unsupported operating prompt purpose: ' . $purpose);
        }
        if (preg_match('/\A[a-f0-9]{64}\z/', $templateSha256) !== 1) {
            throw new InvalidArgumentException('operating prompt template digest must be sha256: ' . $id);
        }

        self::assertTermList('aliases', $aliases, $id);
        self::assertTermList('intents', $intents, $id);

        $this->level = $level;
        $this->purpose = $purpose;
        $this->presentation = self::PRESENTATION[$purpose] ?? null;
    }

    /** Include the selected guidance in the template identity before argument substitution. */
    public static function withPresentation(string $template, string $purpose): string
    {
        $presentation = self::PRESENTATION[$purpose] ?? null;
        if ($presentation === null) {
            return $template;
        }

        return $template . "\n\nPresentation when useful and permitted by the output contract: " . $presentation['hint']
            . "\nIllustration only: " . $presentation['example'];
    }

    /**
     * Whether this recipe may only be composed for an existing task projection.
     */
    public function requiresTaskContext(): bool
    {
        return $this->requiresMutationAuthority();
    }

    /**
     * Whether current workflow mutation authority is required before emitting a copyable prompt.
     */
    public function requiresMutationAuthority(): bool
    {
        return $this->purpose === self::PURPOSE_EXECUTE || $this->id === 'execution-dispatch';
    }

    /**
     * Free-form developer instructions are forbidden unless Recall explicitly opts a recipe in.
     * No bundled recipe currently grants that extension point.
     */
    public function allowsAdditionalInstruction(): bool
    {
        return false;
    }
    /** @param mixed $values */
    private static function assertTermList(string $field, mixed $values, string $id): void
    {
        if (!is_array($values) || !array_is_list($values)) {
            throw new InvalidArgumentException('operating prompt ' . $field . ' must be a list: ' . $id);
        }
        foreach ($values as $value) {
            if (!is_string($value) || trim($value) === '') {
                throw new InvalidArgumentException('operating prompt ' . $field . ' must contain non-empty strings: ' . $id);
            }
        }
    }

}
