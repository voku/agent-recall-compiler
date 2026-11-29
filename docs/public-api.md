# Public PHP API

## Recall compilation

Stable host-facing Recall compilation uses:

- `voku\AgentRecallCompiler\CompileRequest`
- `voku\AgentRecallCompiler\InlineCompileTask` for bounded inline/target-aware host input
- `voku\AgentRecallCompiler\RecallCompiler`
- `voku\AgentRecallCompiler\CompileResult`

A `CompileRequest` provides exactly one task source: either `taskBrief` for the persisted/governed brief path or `inlineTask` for a host that already owns the bounded task id, description, and concrete target list. Both forms enter the same Recall compilation pipeline and return the same `CompileResult` contract.

Command classes, CLI option arrays, `InlineTaskBriefResolver`, provider construction, and console output are implementation details. Hosts must not construct `CompileCommand` token arrays merely to use inline task input. See `embedding.md` for the integration contract.

## Review audit preparation

Hosts that need Recall to prepare the deterministic blind-spot evidence audit use:

- `voku\AgentRecallCompiler\Review\ReviewAuditPreparer`
- `voku\AgentRecallCompiler\Review\ReviewCoverageClaim`
- `voku\AgentRecallCompiler\Review\ReviewReportArtifact`
- `voku\AgentRecallCompiler\Review\ReviewReport`

`ReviewAuditPreparer::prepare()` owns the deterministic audit, optional Contract-revision/implementation-snapshot binding, report persistence, semantic L2 prompt handoff, and exact persisted report identity. The optional Contract revision and implementation snapshot must be provided together.

The optional trailing `list<ReviewCoverageClaim> $coverageClaims` argument carries the implementing agent's focused-test coverage claims into the semantic L2 blind-spot prompt. Each claim names one repository-relative test path, the exact text of one acceptance criterion, and its `sha256:<hex>` digest. Build one with `ReviewCoverageClaim::forCriterion($testPath, $criterionText)`, which computes the digest, or `ReviewCoverageClaim::withDigest($testPath, $criterionText, $criterionSha256)`, which rejects a digest that does not match the text. Paths must not be absolute or contain `.`/`..`/empty segments, backslashes or control characters; criterion text must be one line whose only whitespace is plain spaces. Paths are limited to 512 bytes, criterion text to 1024 bytes, and one call to 256 claims with no repeated (test path, digest) pair. `prepare()` rejects an invalid list before it writes anything.

Claims render, sorted by test path and digest, in a "Focused-test coverage claims (unverified)" section just before the prompt's artifacts. Test paths and criterion text are JSON-quoted in the same way as the review focus. The section asks the reviewer to check that each test really exercises its claimed criterion and to report acceptance criteria that no claim names. Claims are the implementing agent's assertions, not coverage evidence or approval. They do not enter the JSON or Markdown audit report or its digest. Recall does not read the host's Contract to check them. With no claims, the prompt is byte-identical to release 0.29.15.

The returned `ReviewReportArtifact` is evidence, not lifecycle authority. Recall does not decide whether the report is current for a host Run, acknowledge it, approve the implementation, or execute the emitted semantic review prompt.

Hosts should not reproduce audit preparation by composing `BlindSpotReviewer`, `ReviewReportWriter`, or other Review implementation pieces directly. Those classes remain implementation details even though they are PSR-4 autoloadable before 1.0.

## Review report evidence

Lifecycle hosts that only need the current persisted deterministic audit result use:

- `voku\AgentRecallCompiler\Review\ReviewReportReader`
- `voku\AgentRecallCompiler\Review\ReviewReportArtifact`
- `voku\AgentRecallCompiler\Review\ReviewReport`

`ReviewReportReader::read()` returns `null` when no report exists. A present but invalid, mismatched, or internally inconsistent report fails explicitly. A valid result includes the typed report, canonical JSON path, and SHA-256 identity of the exact persisted JSON bytes.

`ReviewReportReader::jsonPath()` returns that same canonical JSON artifact path without requiring the report to exist or creating state. Lifecycle hosts may use it for missing/invalid evidence diagnostics while keeping Recall's review directory and filename convention owner-private.

The report digest is evidence identity only. A lifecycle host may bind its own acknowledgement or close-out decision to that identity, but Recall does not manufacture acknowledgement authority merely because a report exists.

Hosts should not reconstruct the `reviews/<task>.blindspots.json` path, parse its JSON schema, validate its Contract/snapshot binding, or compute its digest independently. Use `ReviewReportReader::jsonPath()` when the expected path itself is needed and `ReviewReportReader::read()` when report evidence is needed.
