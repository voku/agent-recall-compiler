# LearningNote precedents

Recall can consume `voku/agent-learning` LearningNotes as deterministic solved-case precedent when the Learning owner is installed. The integration is optional: standalone Recall does not require Learning at runtime, and absence of the owner package contributes no precedent facts. With Learning installed and an existing learning root, the compilation snapshot names the note provider, and the Finding provider if that version can list Findings (0.27.3 or newer), also when they select nothing. The bundle digest of such a project therefore changes when Learning is installed or updated to 0.27.3.

## Ownership

`agent-learning` owns LearningNote schema, storage, lifecycle, source-Finding lineage, redaction, repository-evidence status, and the public read projection. For notes, Recall consumes only that projection. It does not parse `notes/**`, infer Finding validity, repair Learning state, or author LearningNote prose.

For compatibility proof, Recall's development graph pins the exact released Learning owner version exercised by the projection adapter. This remains a development/test dependency rather than a production dependency.

## Deterministic selection

A current LearningNote is eligible only through mechanically available owner metadata:

- the note and the task name the same path, or one names a directory below the project root that contains the other's path;
- project-wide scope;
- exact canonical tag intersection.

Recall does not use embeddings, fuzzy title/prose similarity, model judgement, recency scoring, or repository-wide grep to recover a missing relevance signal.

Eligible notes are ordered by current evidence state, scope specificity, exact tag overlap, and finally stable LearningNote ID. The normal context budget bounds rendered precedent prose and preserves deterministic omission reasons.

## Authority

A LearningNote is precedent, not instruction. `learning_precedent` sits below `project_skill` and above legacy `repository_memory` in explicit fact-conflict precedence. Stronger current Contract/task/ADR/approved Learning/project-skill authority still wins, and precedent never widens task scope or satisfies validation.

When active guidance carries the same explicit non-empty `pattern_key`, Recall preserves the precedent fact and lineage but suppresses duplicate full precedent prose with `covered_by_active_guidance`. It does not infer semantic duplication from prose.

## Validated Findings on the same paths

Most Findings never become a LearningNote or a Proposal. Recall therefore also offers up to three validated Findings that are about the paths of the task, in their own section below the precedents. They can come from any task, also from an earlier run of the same one.

- `agent-learning` decides which Findings are open: `LearningCatalog::openValidatedFindings()` leaves out, for example, the ones that a LearningNote or a decided Proposal cites. Recall does not repeat that rule. A Learning version without this method (older than 0.27.3) contributes no Findings.
- The path decides whether a Finding is offered: the Finding and the task name the same path, or one names a directory below the project root that contains the other's path. As for LearningNotes, the files that `agent-map` adds for an edit target count as paths of the task. Unlike for a LearningNote, tags do not count, and neither does a project-wide or missing scope. A shared `CHANGELOG.md` or `composer.lock` at the project root does not count either, because almost every change touches them.
- The matches are ordered by the number of different words of at least four letters that the Finding shares with the goal and the file names of the task, then by scope specificity, then by ID. Words never bring in a Finding whose path does not match.
- `learning_finding` sits below `repository_memory`, because nobody has decided to keep the lesson. A Finding has no evidence hash, so nothing can tell whether it still holds: the section says when it was confirmed and that a follow-up named in a Finding is not part of the task. A builder reads that the current source is right where they differ. For a reviewer the source is the change under review, so there it says that a difference proves neither side.
- Every match is a `learning_finding` fact and a context-explain item with the matching paths, the shared words and its rank. The ones after the third carry `context_budget` and no text.
- When only this read fails, for example because of a damaged retired note, the compilation goes on. The section then says `UNKNOWN` with the reason, and a `learning_finding_status` fact records it. A damaged Finding, Proposal or active note still stops the compilation, because the guidance and the notes of the task depend on those records too.

`LearningPrecedentPreview` shows LearningNotes only.

## Staleness and corruption

- `current`: eligible for bounded precedent rendering.
- `review_needed`: remains inspectable as historical provenance, but full case guidance is withheld from normal execution context.
- `no_hashable_repository_evidence`: retained as historical context, not current execution advice.
- missing source or unsupported/corrupt configured owner state: explicit compilation failure rather than empty success.

Recall trusts the Learning owner's projected evidence state. It does not recompute Learning-owned source hashes.

## Explain and replay

Selected and withheld precedents are represented as typed facts and context-explain items with exact selection or omission reasons, source Finding lineage, note digest, and evidence state. Equivalent task input plus equivalent eligible LearningNote projections reproduces the same provider digest and output. Changes to an eligible note change the digest; changes confined to out-of-scope notes do not perturb task-specific precedent output.

## Product dogfood boundary

This package proves deterministic selection, authority, explainability, replay, and compatibility with the released Learning projection. The cross-run product proof belongs to `voku/agent-loop#349`: one real task produces an evidence-backed LearningNote, transient Session/chat state is discarded, and a later related task receives the precedent through normal `agent-loop enter` without a new mandatory lifecycle command.
