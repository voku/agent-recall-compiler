# Memory and document selection: current behavior

This page records how Recall selects `MEMORY.md` sections and registered project documents today (#346). It is a baseline to measure against, not a design. Every statement names the test that pins it; `tests/MemoryAndDocumentSelectionCharacterizationTest.php` is abbreviated as *Characterization*.

## `MEMORY.md` (`MemoryRecallProvider`)

| Situation | What the task receives | Reported as | Test |
|---|---|---|---|
| File of at most 12000 bytes | the whole file | `is_pruned: false`, `canonical_source_ref`, `source_sha256` | `TaskScopedRecallPruningTest::testSmallMemoryIsPreservedUnchanged` |
| Task without files, scopes and tags | the whole file | as above | `TaskScopedRecallPruningTest::testUntrackedTaskPreservesAllMemorySections` |
| Large file without `##` headings | the whole file | as above | *Characterization* `testALargeMemoryWithoutSecondLevelHeadingsIsReturnedWhole` |
| Large file, no section matches | the whole file | as above, with no reason that tells it apart from the rows above | *Characterization* `testWhenNoSectionMatchesTheWholeMemoryIsReturnedWithoutAReason`, `TaskScopedRecallPruningTest::testPruningFallbackPreservesMemoryWhenOnlyPreambleRemains` |
| Large file, at least one section matches | the preamble, "required" sections and matching sections | `is_pruned: true`, `full_source_sha256`, no `canonical_source_ref`; the briefing marks the excerpt (see below) | `TaskScopedRecallPruningTest::testLargeMemoryIsPrunedToRequiredAndRelevantSectionsForTask`, `testPrunedMemoryOmitsCanonicalSourceRefAndPreservesAppliedGuidance` |
| `MEMORY.md` missing, a symlink, outside the project root or unreadable | nothing | no fact; the provider digest equals that of a project without `MEMORY.md` | `MemoryProjectRootRecallTest::testMissingProjectMemoryIsOptionalAndDoesNotFallOutsideProjectRoot`, *Characterization* `testASymlinkedMemoryIsIndistinguishableFromNoMemoryToday` |

How a section is kept once pruning applies:

- **Matching** compares task tokens with the section **heading** only. Tokens are task tags, path segments of at least 3 characters and description words of at least 4 characters. A section whose body states the rule but whose heading does not name a task term is dropped (*Characterization* `testACriticalRuleUnderANeutralHeadingIsDroppedWhenTheHeadingDoesNotMatchToday`).
- **"Required" sections** are those whose heading contains `core`, `general`, `global`, `north star`, `architecture`, `principles`, `security`, `conventions`, `baseline`, `rules of engagement`, `never`, `invariant`, `safety`, `workflow` or `standards`. This is a naming heuristic, not a declaration: it keeps unrelated sections such as "Workflow for e-mail templates" (*Characterization* `testARequiredSectionKeywordKeepsAnUnrelatedSectionToday`), and it misses a mandatory rule under a neutral heading.
- There is no output budget: kept sections are delivered whole.

### What the briefing shows

`RecallPromptBuilder` renders the memory under `## Repository Global Memory (MEMORY.md)`. Since #346 a pruned memory carries an excerpt note with the SHA-256 of the whole file, stating that an omitted section is not evidence that no rule exists (*Characterization* `testABriefingMarksAPrunedMemoryAsAnExcerptWithTheFullSourceHash`, `testABriefingOfAWholeMemoryCarriesNoExcerptNote`). Before, an excerpt read like the whole file.

Context Explain has no item for the memory fact: which sections were kept or omitted, and why, is not explained (*Characterization* `testMemoryGetsNoContextExplainItemToday`).

## Registered documents (`ScopedDocumentRecallProvider`)

- Only documents listed in the manifest are considered. An unregistered ADR or skill is invisible.
- A document with an empty scope, `*` or `/` is selected for every task. A scoped document is selected when a task file lies under one of its paths, or when its tags overlap the task tags (*Characterization* `testProjectWideDocumentsAreSelectedForEveryTaskAndScopedOnesOnlyOnAPathOrTagMatch`, `RecallCompilerTest::testCompileIncludesScopedGitTrackedProjectDocuments`, `testCompileIncludesGitTrackedProjectDocumentByRelevanceTagAcrossDirectories`).
- An excluded document leaves no fact and no exclusion record.
- A selected document is cut to `max_chars` (default 4000, at most 12000) and ends with `[truncated by document manifest]`. Its payload sets `truncated: true`, and `content_sha256` covers the whole document. A rule after the cut is not delivered. The briefing says the excerpt was truncated (*Characterization* `testATruncatedDocumentIsFlaggedAndHashedWhole`).
- A missing source, a source outside the project root or an unreadable source fails the compilation (*Characterization* `testAMissingRegisteredDocumentFailsClosed`, `SecurityAuditContainmentTest::testScopedDocumentProviderRejectsTraversalOutsideProjectRoot`).
- Context Explain lists each selected document with its reasons: project-wide policy, scope overlap or tag overlap.

## Authority and conflicts

`FactResolver` resolves facts that share an explicit `conflict_key`: higher `priority`, then authority precedence, wins; equal precedence blocks the compilation (`RecallCompilerTest::testFactResolverUsesExplicitAuthorityAndBlocksAmbiguousEqualPrecedence`). Facts without a `conflict_key` are never compared, so two documents that contradict each other in prose are both delivered.

## Which declarations can express mandatory applicability

| Need | Expressible today | Where |
|---|---|---|
| Global policy, independent of relevance | yes, for registered documents (empty scope, `*` or `/`), but subject to `max_chars` truncation, and through Learning-owned constraints with scope `*` or `/` | document manifest, `RecallDecisionEngine` |
| Scoped mandatory policy | yes, through Learning-owned constraints (scope, tags, `subjectPatterns`); an excluded constraint is recorded with `no_scope_overlap` | `RecallDecisionEngine` |
| Scoped mandatory policy in a document | only as applicability (path or tags); nothing marks a document as mandatory rather than advisory | document manifest |
| A mandatory `MEMORY.md` section | **no**: only the heading-keyword heuristic above | `MemoryRecallProvider` |
| Advisory candidates | LearningNote precedents ("historical precedent, not instruction"), open validated Findings on the same paths, and non-required memory sections | `LearningNoteRecallProvider`, `LearningFindingRecallProvider`, `MemoryRecallProvider` |

## Known gaps, left for a deliberate decision

These change selection or output contracts, so they are measured against the frozen evaluation of voku/agent-loop#1650 before anything is changed:

1. A mandatory rule in `MEMORY.md` cannot be declared. Heading keywords stand in for it.
2. Matching ignores section bodies.
3. The whole-file fallback is reported exactly like a small file or a task without signals.
4. A `MEMORY.md` that exists but is not read (symlink, unreadable) is reported as absent.
5. Memory selection has no Context Explain item and no exclusion record. Neither do excluded documents.
6. A project-wide document can lose a mandatory rule to `max_chars` truncation. The truncation is flagged, not refused.
7. Contradicting documents without a shared `conflict_key` are both delivered, without a conflict marker.
