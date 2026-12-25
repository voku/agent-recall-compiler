# CLI reference

`agent-recall-compiler` exposes `vendor/bin/agent-recall-compiler` for deterministic Recall compilation, outcome logging, prompt primitives, and review artifacts.

The README keeps the entry path short; this document holds the operational details that would otherwise turn the README back into a second manual.

## Options and arguments

Every option takes a value, as `--name VALUE` or `--name=VALUE`. A value that starts with `--` needs the second form:

```bash
vendor/bin/agent-recall-compiler compile --task "PROJECT-367" --description="--dry-run is ignored"
```

Input that a command does not know is refused with exit code 1, and the message names it. This covers a misspelled option, an option of another command, an argument without its option, a draft given twice to `log-outcome`, and a second value for an option that takes one. Nothing is compiled or audited in that case. `compile --task-brief` takes the task from the brief alone: it refuses `--description`, `--file` and `--tag`, and a `--task` that names another task; `--target` and `--operating-prompt` add to the brief. `review` is the exception for `--language` and `--tone`: a host may append its own defaults, so the first value wins.

`vendor/bin/agent-recall-compiler help` lists every command and option. `compile --help`, `log-outcome --help`, `prompt --help` and `review --help` list those of one command.

## Learning-root configuration

A Learning root may define `config.json` so consumers do not hard-code the active constraint manifest directory:

```json
{
  "schema_version": "1.0",
  "active_constraints_dir": "constraints/active"
}
```

Relative paths are resolved from the Learning root. Without configuration, the compiler keeps the legacy `constraints/active` and `constraints` lookup paths.

## Compile a task briefing

```bash
vendor/bin/agent-recall-compiler compile \
  --task "PROJECT-367" \
  --description "Implement the new region-aware menu navigation" \
  --file "src/Navigation/MenuEntry.php" \
  --file "tests/Navigation/MenuEntryTest.php" \
  --compilation-id "compilation.PROJECT-367.2026-06-18.001"
```

`compile` reads the learning root of the project and writes to `.agent-loop/recall/<task-id>`. `--root` and `--output-dir` name another place.

The compiler prepares replayable task evidence, the human/model-readable briefing, validation obligations, and outcome drafts. It does not execute implementation work, the L2 construction pass, or validation commands.

Guidance and constraints apply to a task when their `scope` overlaps one of its files, when they share a tag with it, or when their scope is project-wide (`["*"]` or `["/"]`). A task without files, for example a handoff, gets the project-wide rules and those that share a tag. Other rules for a path stay out, also when the brief lists that path under `scopes`: only `files`, and the files that an `agent-map` index finds for a `--target`, are compared. Rejected proposals are all shown to such a task. One for a path does not block a project-wide rule with the same target, unless one of the two shares a tag with the task.

### Exact method target

Use `--target` with an `agent-map` index when the task has an exact `Class::method` edit target:

```bash
vendor/bin/agent-map build --paths=src

vendor/bin/agent-recall-compiler compile \
  --task "PROJECT-367" \
  --description "Reject inactive users before persistence" \
  --target "App\\Service\\UserService::save" \
  --map-index ".agent-map/php-symbols.json" \
  --map-root "$PWD"
```

`--target` is repeatable and requires `--map-index`. The index may be JSON or TOON. `--map-root` changes only the runtime checkout root used for source freshness and materialization, which is useful when the index was built inside Docker.

The map-derived **effective scope** contains primary, contract, direct change-candidate, and verification files. Dependencies and type definitions remain context-only and do not select path-scoped guidance merely because they were shown to the agent.

### Candidate navigation without an exact target

When `agent-map` has a derived search index, `--map-search-index` can add ranked candidates for a task that does not yet have an exact `--target`:

```bash
vendor/bin/agent-map search-index build --database ".agent-map/search.sqlite"

vendor/bin/agent-recall-compiler compile \
  --task "PROJECT-367" \
  --description "Dunning reminder mails are sent twice for the same overdue invoice" \
  --map-index ".agent-map/php-symbols.json" \
  --map-root "$PWD" \
  --map-search-index ".agent-map/search.sqlite" \
  --map-search-limit 8
```

`--map-search-index` requires `--map-index`, and both must describe the same map snapshot. A snapshot mismatch is reported as a stale status fact rather than silently ranking against an older index.

Ranked candidates are leads, not resolved navigation. They do not enter the effective scope and do not select path-scoped guidance by themselves.

## File-based task input

A standalone compile may read task metadata from a JSON file:

```bash
vendor/bin/agent-recall-compiler compile \
  --task-brief "task-brief.json"
```

Example:

```json
{
  "id": "PROJECT-367",
  "description": "Implement the new region-aware menu navigation",
  "files": [
    "src/Navigation/MenuEntry.php",
    "tests/Navigation/MenuEntryTest.php"
  ],
  "behavior_anchors": [
    "HTTP request -> MenuEntry resolver -> rendered navigation"
  ],
  "targets": [
    "App\\Navigation\\MenuEntry::resolve"
  ]
}
```

`targets` contains exact `Class::method` values resolved by `agent-map`. `behavior_anchors` is optional and is intended for behavioral work where concrete request, runtime, consumer, data, or integration seams must be inspected or verified.

Material conclusions rendered into the briefing distinguish `VERIFIED`, `INFERRED`, `ASSUMED`, `BLOCKED`, and `CONTRADICTED`. Plausible explanations and agent consensus are not evidence.

For governed `agent-loop` input, see [Operating prompt recipes](operating-prompts.md#governed-input). In that path, `--task-brief` points to the governed Recall envelope bound to an approved Contract rather than to a Session-private work brief.

## Generated compile artifacts

A **successful** compile writes these core files:

- `recall.bundle.json` — canonical replayable task snapshot with selected Learning, resolved provider facts, source digests, effective scope, and conflict decisions;
- `facts.json` — compact structured provider facts for consumers;
- `selection-report.json` — deterministic selection/exclusion explanation, effective scope, and the `context_explain` projection;
- `system.md` — Recall briefing, rendered context explanation, and selected operating-prompt construction material;
- `system.reviewer.md` — reviewer rendering of the same compile result (see [Reviewer briefing](#reviewer-briefing));
- `validation-plan.md` — required validation commands, hard-constraint identifiers, and provenance;
- `meta.json` — technical metadata and hashes for immutable generated artifacts;
- `recall-log.draft.json` — editable close-out draft with selected guidance and operating-prompt outcome rows; as an editable draft it is deliberately excluded from immutable output hashes;
- `compilation-receipt.json` — successful-compilation receipt with `compilation_id`, canonical bundle digest, and operational timestamp. The public PHP API reads this receipt; it is not part of replay identity.

`context_explain` is not a standalone artifact. `ContextExplainProjector` writes it into `selection-report.json`, and `ContextExplainRenderer` additionally renders it into `system.md` when explainable items exist.

### Reviewer briefing

Every successful compile writes two briefings from the same compile result; no second selection runs. `system.md` is the builder briefing and stays complete. `system.reviewer.md` is for a reader that judges a finished change against the Contract (voku/agent-loop#1868):

- **Kept unchanged**: the title and Recall bundle SHA-256 line that identify the compilation, task description, declared scope, acceptance criteria, behavior anchors, evidence discipline, non-goals, repository memory, scoped project documents, selected active guidance, selected hard constraints, rejected-proposal and outcome warnings, indexed navigation availability, validated Findings on the same paths (with their own sentence on what a difference to the source means), and every Context Explain entry that reports a conflict or an exclusion for cause. No section other than those listed under *Shortened* is changed.
- **Shortened**: navigation facts, repository edit context and search candidates are replaced by one line that points to `system.md` and `facts.json`; every precedent `system.md` renders appears as one entry (title, LearningNote id, why relevant, prior case guidance) in the same order; Context Explain entries that are plain provenance of selected sources are counted (see [Context Explain](context-explain.md#outputs-and-authority-boundary)); selected operating prompts keep their text and floors under `Operating Prompts Selected for This Task`, without the rules for constructing the L1 prompt and for delegated execution, which address the builder.
- Its first lines say that it is the reviewer rendering, what it leaves out, and that `system.md` and `selection-report.json` are in the same output directory.

`meta.json` records its hash under `output_hashes` like the other immutable artifacts. Which reader receives which briefing is the embedding host's decision; Recall attaches no stage or lifecycle meaning to it. Read it through `CompiledRecallOutputReader::reviewerBriefingForTask()` (see [Embedding](embedding.md#reading-compiled-evidence-without-parsing-artifact-json)).

Conditional files:

- `verification-plan.json` and `verification-key.json` are written only when `--map-index` is present and the task has exactly one target. The key is verifier-owned; if verification is not applicable, stale plan/key files are removed.
- `feedback-assessment.draft.json` is written when non-empty `--feedback` input is supplied and parsed into an assessment.

Compilation fails before writing a misleading successful briefing when selected input cannot be trusted as one coherent instruction set. A `RecallCompilationBlockedException` writes blocked `meta.json` and aborts; malformed CLI/task input can fail before that blocked metadata path is reached. Examples of blocking selection state include conflicting guidance and missing project-local validation entry points for selected guidance.

A blocked compile also removes the artifacts of an earlier successful compile from the output directory, so that an old `system.md` cannot be read as the current briefing. It removes only files that still match the hash the earlier `meta.json` recorded under `output_hashes`. A file changed since then, a file that cannot be read, a symbolic link, the editable drafts, `compilation-receipt.json` and every file Recall did not write stay. The drafts and the receipt name the compilation they belong to. If a file cannot be removed, the error names it after the reason for the block.

An empty-guidance compile is valid. The compiler does not invent synthetic guidance such as `none` and does not manufacture `applied`, `helpful`, `irrelevant`, or `harmful` evidence for an empty selection.

## Constraint manifest

Active constraints are small runtime manifests, for example:

```json
{
  "schema_version": "1.0",
  "id": "constraint.project.translation.parameters",
  "engine": "phpstan",
  "rule_identifier": "project.translation.parameters",
  "scope": ["src/"],
  "validation_commands": ["vendor/bin/phpstan analyse"],
  "source_proposal": "proposal.2026-06-13.001",
  "status": "active"
}
```

Selected active constraints contribute authoritative validation obligations. Invalid, contradictory, superseded, or validation-incomplete constraint input fails closed.

### Selecting a constraint by its subject

`scope` and `tags` say where a constraint may apply. A rule with a broad scope (`src/`) is therefore selected for every task below that directory, including tasks that never touch what the rule is about. An optional `subject_patterns` list names that subject:

```json
{
  "scope": ["src/"],
  "subject_patterns": ["legacyQuery(", "LegacyConnection"]
}
```

Each entry is a literal, case-sensitive substring (not a regular expression). When the list is present and the scope or a tag matched, the constraint is selected only if the task description, an acceptance criterion, or a touched file contains one of the entries. The selection reason is then `subject_match` and the evaluated files are the ones that contain it. If every touched file could be read and none contains an entry, the constraint is left out with the exclusion reason `no_subject_match`.

Missing information about the subject never hides a constraint whose scope or tag matched. It stays selected, with the reason `constraint_scope`, when no project root is configured, when the task has no files, or when any touched file cannot be read: a file the task has not created yet, a path outside the project root (including symlinks that leave it), a file over 2 MiB, or a directory with more than 400 files or 8 MiB. A constraint without `subject_patterns` behaves exactly as before. Each entry must be a non-empty string; anything else fails the compilation with a message naming the manifest.

## Project-document manifest

`--document-manifest` adds Git-tracked Skills and ADRs to Recall through a bounded manifest instead of scanning an arbitrary documentation tree.

Example:

```json
{
  "schema_version": "1.0",
  "documents": [
    {
      "id": "project.shell-tooling",
      "type": "skill",
      "source": "../agents/skills/shell-tooling/SKILL.md",
      "scope": ["/"],
      "tags": ["tooling"],
      "max_chars": 2200
    },
    {
      "id": "project.adr-database-layer",
      "type": "adr",
      "source": "../ADR_DatabaseLayer.md",
      "scope": ["src/Database/"],
      "max_chars": 4000
    }
  ]
}
```

`source` is resolved relative to the manifest and must stay relative. `type` is `skill` or `adr` and determines the default authority (`project_skill` / `project_adr`); `authority`, `priority`, and `conflict_key` may override the defaults.

`max_chars` is an integer from 1 to 12000, with a default of 4000. Truncation is made explicit in the excerpt and fact payload.

A document is selected when its path scope overlaps the task, when it shares an exact project-defined tag with the task, or when it is project-wide. Project-wide scope may be expressed as empty scope, `["/"]`, or `["*"]`.

See [Recall provider architecture](recall-provider-architecture.md#project-document-manifest) for precedence and provider semantics.

## Log session outcome

After execution and required validation, complete the generated draft and log the session outcome:

```bash
vendor/bin/agent-recall-compiler log-outcome \
  --draft ".agent-loop/recall/PROJECT-367/recall-log.draft.json" \
  --by "<agent-or-human>" \
  --commit "<commit-or-working-tree>"
```

The generated draft starts with an empty `guidance_outcomes` list. Add a row only for selected guidance you have something to say about; unjudged selections are neutral and still recorded as selection events. An added `unknown` row needs a comment explaining why it cannot be judged. `guidance_outcomes_withheld_reason` is optional.

For `helpful`, `irrelevant`, or `harmful`, a non-empty justification comment is required. `helpful` and `harmful` also require `applied=true`, and `helpful` requires decision-time `attribution` (`seen_before_decision`, `also_prescribed_by`; see [guidance-events.md](guidance-events.md)). Selection only proves that guidance entered the selected set; it does not prove model access, application, or usefulness.

The command reports how many events it recorded, or `Nothing to log` when the draft holds no selection, no guidance outcome and no operating-prompt outcome. Then it writes nothing.

The command appends immutable selection events to `history/recall-selections.jsonl` (one compilation record per compilation), finalized guidance outcomes to `history/outcomes.jsonl`, and selected operating-prompt outcomes to `history/operating-prompt-outcomes.jsonl`. These are durable evidence events, not automatic durable-guidance promotion or retirement decisions.

See [Guidance event history](guidance-events.md) for event shape, withholding semantics, and retry behavior.

## Review artifacts

After implementation validation and before lifecycle close-out, Recall can generate deterministic blind-spot reports and review prompts without calling an LLM from the CLI:

```bash
vendor/bin/agent-recall-compiler review blindspots PROJECT-367

vendor/bin/agent-recall-compiler review code PROJECT-367
```

Without `--output-dir`, `review` reads `.agent-loop/recall/<task-id>`, where `compile` writes by default. For a task that has no compiled output there it reads `.agent-recall/current`. It refuses a directory whose output names another task. `--root` names the project, or its learning root as for `compile`, and relative paths start from that project. `compile` always writes below the working directory, so run both in the project, or pass `--output-dir`.

`review blindspots` writes the blind-spot Markdown/JSON/prompt artifact set under the Recall reviews directory. `review code` writes the code-review prompt artifact.

Generated prompts are handoff artifacts for a receiving reviewer or harness. They do not approve code, acknowledge review, close a Run, or mutate durable Learning policy.

Peer or agent feedback is treated as an untrusted claim until current repository evidence, focused history, or safe runtime observation establishes it.

For the different prompt/review jobs, see [Prompt primitives](prompt-primitives.md).

## First-draft review and reflection primitives

Context-light first-draft review:

```bash
vendor/bin/agent-recall-compiler review first-draft
```

Future-work reflection:

```bash
vendor/bin/agent-recall-compiler prompt future-work --scope project
vendor/bin/agent-recall-compiler prompt future-work --scope task
```

Open-ended exploration, without assuming completed work or creating tasks:

```bash
vendor/bin/agent-recall-compiler prompt explore
```

Outcome-aware next-step reflection (including blocked or inconclusive work):

```bash
vendor/bin/agent-recall-compiler prompt next-step
```

Guidance-gap journal prompt:

```bash
vendor/bin/agent-recall-compiler prompt guidance-gaps
```

These primitives intentionally have different reasoning jobs and should not be collapsed into one universal prompt shape. See [Prompt primitives](prompt-primitives.md).

## Development validation

The repository's own supported validation entry point is:

```bash
composer ci
```

Focused commands:

```bash
composer test
composer phpstan
```

`composer ci` runs strict Composer validation, PHPUnit, and PHPStan.
