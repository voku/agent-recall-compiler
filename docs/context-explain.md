# Context Explain Plan

Recall does not only expose task context. It can also explain why that context was selected and what a receiving agent may safely infer from it.

The explain projection is deterministic and is derived from the same facts and selection decisions already used by compilation. It does not ask an LLM to invent rationale and it does not create a second source of truth.

Each explain item uses six core fields:

```text
WHAT       source, command, document, recipe, or decision being explained
WHY        why it is relevant to the current task
HOW        deterministic derivation path that established the relevance
AUTHORITY  what makes the referenced source or claim authoritative
USE        what the receiving agent may use it for
STATE      confidence in the provenance claim: verified, inferred, unknown, blocked
```

Known exclusions additionally expose `why_not`.

## Provenance is not implementation rationale

The explain plan answers questions such as:

- Why did Recall include this file?
- How was the relation to the target derived?
- Why is this command considered project-native?
- Why is this document in scope?
- Why may this dependency be read but not edited merely because it appears in context?
- Why was a candidate excluded or left UNKNOWN?

It deliberately does **not** explain why an implementation agent preferred one design, believed its patch was elegant, or rejected an alternative. That rationale can anchor a fresh reviewer and belongs to a different evidence surface.

## `HOW` and `AUTHORITY` are different

A source slice discovered through agent-map is a useful example:

```text
WHAT       src/Parser.php:40-91
WHY        requested edit target
HOW        agent-map EditContextPlan role: primary
AUTHORITY  repository_source_via_agent_map
USE        implementation_candidate
STATE      verified
```

`agent-map` explains how the source entered the context. The current repository source is what gives the slice authority. By contrast, an agent-map blind spot or omission is itself a derived navigation claim and keeps `derived_navigation` authority.

## Exact commands versus tool presence

A Composer script is executable repository evidence:

```text
WHAT       composer ci
HOW        composer.json scripts.ci
USE        verification_candidate
STATE      verified
```

An installed package proves less:

```text
WHAT       phpunit/phpunit ^11.5
HOW        composer.json require-dev
USE        capability_presence_only_do_not_infer_command
STATE      verified
```

The second item proves that PHPUnit is present. It does not prove that `vendor/bin/phpunit` is the repository's preferred validation command.

## Context-only source is not edit permission

Target-aware agent-map roles preserve usage semantics:

- `primary` -> `implementation_candidate`
- `contract` -> `compatibility_contract`
- `change_candidate` -> `inspect_and_edit_if_required`
- `verification` -> `verification`
- `dependency` / `type_definition` -> `context_only_do_not_edit_from_selection_alone`

Unknown future roles remain `UNKNOWN` and `context_only_until_verified` instead of silently widening edit permission.

## Documents, recipes, and guidance decisions

Scoped project documents explain whether selection came from path overlap, tag overlap, or project-wide policy. Operating prompts explain explicit task selection plus manifest/template provenance. Guidance decisions expose the deterministic selection reason or the exact exclusion reason already produced by the decision engine.

When the compiler cannot reconstruct a stronger explanation from emitted evidence, it keeps the item `UNKNOWN`; plausible prose is not a substitute for provenance.

## Outputs and authority boundary

`selection-report.json` contains the complete machine-readable `context_explain` projection for deterministic audit and replay. `system.md` renders task-relevant provenance for context exposed to the receiving agent. Project capabilities that are not referenced by the current task contract or validation remain fully represented in `selection-report.json.context_explain` but collapse to a bounded kind/count summary in runtime prose. Learning precedents omitted from runtime prose use the same evidence-conservation pattern: their individual source, evidence, state, and `why_not` detail remains in `selection-report.json.context_explain`. Guidance excluded only because it does not concern the task (`no_scope_overlap`, `no_subject_match`) follows the same pattern and collapses to a reason/count summary; exclusions that carry evidence the agent may need (`stale`, `superseded`, `conflicting`, `rejected`, `invalid_schema`, ...) stay rendered per item.

An entry is also counted instead of repeated when the same briefing already states its fact (voku/agent-loop#1868). This applies to both briefings:

- guidance excluded with `canonical_home_loaded` (applied guidance whose canonical home — repository memory or a project document — the briefing already loads with the same content) is counted by reason in the same `Omitted Guidance` block;
- a selected Learning precedent is shown under `Relevant Learning Precedents`, an offered Finding under `Validated Findings on These Paths`, and a declared path's navigation status under `Indexed Navigation Availability`. For each of the three, a `Provenance Stated Elsewhere in This Briefing` block carries one counted line that names the section, the authority and use of the counted entries, and `selection-report.json.context_explain`.

Findings that the budget left out, and a failed read of the Findings, have no entry here either: the section `Validated Findings on These Paths` states their number or the reason.

Everything else stays rendered per item: guidance excluded for any other reason, selected guidance and constraints, project documents, commands, runtime constraints and every entry whose state is `UNKNOWN`, `INFERRED` or `BLOCKED`. `selection-report.json` keeps every entry.

The reviewer briefing (`system.reviewer.md`, see [CLI reference](cli-reference.md#reviewer-briefing)) additionally counts plain provenance of selected sources — selected entries whose state is `VERIFIED`, except project documents and runtime constraints — in a `Selected-Source Provenance (counted for review)` block by kind. Exclusions for cause, conflicts and entries with any other state stay rendered per item there as well.

The same boundary applies to the Learning precedent section itself: rendered precedents keep their useful case detail, while non-rendered precedents are summarized by omission reason instead of consuming one runtime line per considered candidate. Runtime context therefore scales with rendered facts plus a bounded omission summary rather than with every candidate considered.

The canonical `recall.bundle.json` remains the source evidence. The explain plan is derived from already-bound facts and selection results, and `selection-report.json` remains covered by the normal compile output hashes. No new lifecycle or evidence authority is introduced.

`VERIFIED` describes the provenance claim in the explain item. It does not mean every statement inside the referenced source is automatically true.
