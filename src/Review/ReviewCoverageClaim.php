<?php

declare(strict_types=1);

namespace voku\AgentRecallCompiler\Review;

use InvalidArgumentException;

/**
 * One implementing-agent assertion that a focused test covers one acceptance criterion.
 *
 * A claim is unverified review input for generated review prompts. It is not
 * coverage evidence, test-execution evidence, or approval, and Recall does not
 * check it against any host Contract file.
 */
final readonly class ReviewCoverageClaim
{
    public const int MAX_TEST_PATH_BYTES = 512;
    public const int MAX_CRITERION_BYTES = 1024;

    /**
     * The most claims one review accepts. A host that stores claims ahead of a review checks this bound
     * itself, so stored claims never exceed what review preparation accepts.
     */
    public const int MAX_PER_REVIEW = 256;

    public function __construct(
        public string $testPath,
        public string $criterionText,
        public string $criterionSha256,
    ) {
        self::assertTestPath($testPath);
        self::assertCriterionText($criterionText);
        if (preg_match('/\Asha256:[a-f0-9]{64}\z/', $criterionSha256) !== 1) {
            throw new InvalidArgumentException('Review coverage claim criterion digest must be sha256:<64 lowercase hex>.');
        }
        if (!hash_equals(self::digest($criterionText), $criterionSha256)) {
            throw new InvalidArgumentException('Review coverage claim criterion digest does not match the criterion text.');
        }
    }

    /** Builds a claim whose digest is computed from the exact criterion text. */
    public static function forCriterion(string $testPath, string $criterionText): self
    {
        self::assertCriterionText($criterionText);

        return new self($testPath, $criterionText, self::digest($criterionText));
    }

    /** Builds a claim from a host-supplied digest; fails when it does not match the text. */
    public static function withDigest(string $testPath, string $criterionText, string $criterionSha256): self
    {
        return new self($testPath, $criterionText, $criterionSha256);
    }

    private static function digest(string $criterionText): string
    {
        return 'sha256:' . hash('sha256', $criterionText);
    }

    private static function assertTestPath(string $testPath): void
    {
        if ($testPath === '' || strlen($testPath) > self::MAX_TEST_PATH_BYTES) {
            throw new InvalidArgumentException('Review coverage claim test path must be non-empty and at most ' . self::MAX_TEST_PATH_BYTES . ' bytes.');
        }
        if (preg_match('//u', $testPath) !== 1 || self::containsUnsafeCharacter($testPath) || str_contains($testPath, '\\')) {
            throw new InvalidArgumentException('Review coverage claim test path must be UTF-8 without control characters, line separators, or backslashes.');
        }
        if (str_starts_with($testPath, '/') || preg_match('/\A[A-Za-z]:/', $testPath) === 1) {
            throw new InvalidArgumentException('Review coverage claim test path must be repository-relative.');
        }
        foreach (explode('/', $testPath) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                throw new InvalidArgumentException('Review coverage claim test path must not contain empty, "." or ".." segments.');
            }
        }
    }

    private static function assertCriterionText(string $criterionText): void
    {
        if (trim($criterionText, ' ') === '' || strlen($criterionText) > self::MAX_CRITERION_BYTES) {
            throw new InvalidArgumentException('Review coverage claim criterion text must be non-empty and at most ' . self::MAX_CRITERION_BYTES . ' bytes.');
        }
        if (preg_match('//u', $criterionText) !== 1 || self::containsUnsafeCharacter($criterionText)) {
            throw new InvalidArgumentException('Review coverage claim criterion text must be one UTF-8 line whose only whitespace is plain spaces.');
        }
    }

    /** Control, format (including bidi overrides), line/paragraph separators, and any whitespace except U+0020. */
    private static function containsUnsafeCharacter(string $value): bool
    {
        return preg_match('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]|(?! )[\p{Zs}]/u', $value) === 1;
    }
}
