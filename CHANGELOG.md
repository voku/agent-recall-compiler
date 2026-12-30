# Changelog

All notable changes to `voku/agent-recall-compiler` will be documented in this file.

The format follows Keep a Changelog, and this project uses semantic versioning where practical.

## [Unreleased]

## [0.32.0] - 2026-12-30

### Changed

- The suggested `voku/agent-learning` is `^0.28` (was `^0.27`), which has the `migrate` command for a history of earlier versions. The error for a compilation record without agent-learning names this version too.

### Removed

- **Breaking:** the session summary (`outcome.*`), an outcome record without a compilation. `log-outcome` still wrote one for a draft without a `compilation_id`, although `voku/agent-learning` has refused new ones for a long time. What earlier summaries added to the outcome counts of a briefing is no longer counted. `log-outcome` refuses such a draft, and `compile` refuses a history that holds summaries and names `agent-learning migrate`. The count `violation_detected`, which only summaries could set, is gone.
- **Breaking:** the shared output directory. `review`, `CompiledRecallOutputReader` and `CompiledContextExplanationReader` read the output of a task from its own directory and no longer fall back to `.agent-recall/current` or `<recall root>/current`. A directory that you name yourself (`--output-dir`) is read as before.
- `review` no longer looks for a card in `.agent-loop/todo/jira/`, and LearningNote lineage is read only in the form that `voku/agent-learning` ^0.27 writes.

See [UPGRADING.md](UPGRADING.md#one-kind-of-outcome-record-and-one-output-directory-per-task).

## [0.31.7] - 2026-12-27

### Changed

- `continue-until-done` asks for a comparison of the first usable result, a recheck after repairs and fresh review when permitted. `evidence-report` directs a human to the most useful remaining check. Both templates have new digests.

## [0.31.6] - 2026-12-25

### Added

- A briefing offers up to three validated Findings that are about the paths of the task, in the section "Validated Findings on These Paths" of the builder and the reviewer briefing. Until now a Finding reached a task only after somebody had made a LearningNote or a Proposal from it, which never happens for most. The path decides whether a Finding is offered; the number of words it shares with the goal and the file names only decides the order. Each entry says from which task it is and when it was confirmed. A builder reads that the current source is right where they differ, a reviewer that a difference proves neither side. The new `learning_finding` facts have less authority than LearningNotes and repository memory, and LearningNotes are selected as before. When only this read fails, the section says so and the compile goes on; records that already stopped a compile still do. This needs `voku/agent-learning` 0.27.3 or newer; with an older one, or without it, a briefing has no such section.

### Fixed

- A task without files gets the project-wide guidance and constraints. They were left out as `no_scope_overlap` unless they shared a tag with the task, so a briefing without files, such as a handoff, lacked the rules that apply everywhere. Such a compile can now stop for a project-wide rule, as a task with files already did; `UPGRADING.md` lists the cases. Rules for a path still stay out, unless they share a tag with the task. A rejected or retired proposal for a path does not block a project-wide rule with the same target there, unless one of the two shares a tag with the task.
- Several applied guidance items with one target are refused when any of them is a file target whose proof names another file. Only the first item was checked, so the order of the items decided.
- A task that names a directory gets the LearningNotes on paths inside it. A task planned for `src/Workflow` got a note scoped to `src/` or `src/Workflow`, but not one scoped to `src/Workflow/Gate.php`; rules scoped to a path already matched both ways. For one named directory, a note on the directory itself comes first, then notes inside it, then wider ones, so notes inside it can take the place of a wider note, or of one that only shares a tag, among the five that are printed. A note inside the directory whose evidence file is missing now blocks the compile, as it already did for a task that names the file; `UPGRADING.md` says how to repair it. This needs `voku/agent-learning` 0.27.3 or newer; an older one returns a note inside the directory only when it also shares a tag with the task or comes from the same task.

## [0.31.5] - 2026-12-25

### Fixed

- `log-outcome` works when only this package is installed. Since 0.30.0 it failed with `Class "voku\AgentLearning\RecallCompilationRecord" not found` as soon as a rule was evaluated, because `voku/agent-learning` is only a development dependency. Without that package it now writes one schema 1.0 line per event, which agent-learning reads as well. With it, the history is unchanged.
- `compile` stops at an approved, applied or retired proposal file that is not a JSON object and names it. Without `voku/agent-learning` it left the rule out of the briefing and reported success. `log-outcome` still accepts a draft that does not need such a file, and names it when a rule of the draft is unknown.
- The examples run as shipped, and a test runs them. `recall-log.completed.json` was rejected by `log-outcome`, and the `project-agent-recall` skill told agents to judge every selected rule, which the current outcome contract warns against.
- The CLI refuses input that it does not understand and names it, instead of dropping it and reporting success. `compile --descripton "..."` wrote a briefing without a description, `compile ... src/Foo.php` ignored the file, a second `--task` was ignored, `review code` ignored the options of `review blindspots`, and `review` and `prompt` ignored unknown options. The message suggests the option that was probably meant.
- `--name=VALUE` works for every option. `review blindspots <task> --output-dir=PATH` audited `.agent-recall/current` instead of `PATH` and reported `fail`, `--focus=TEXT` was ignored, and `compile --root=PATH` was rejected.
- `compile` finds the learning root like `log-outcome` and the PHP API: `paths.learning_root` in `.agent-loop/init.json`, then `.agent-loop/learning`, in the working directory or above it. It always read `<cwd>/.agent-loop/learning`, so a project with a configured learning root got no guidance and no message. The nearest learning root counts whatever it holds; one with only `constraints/` was skipped by the search. `compile` now prints which learning root it read.
- An `.agent-loop/init.json` that is not valid JSON is an error that names the file. It was ignored, so the rules of an outer project could be used instead.
- A learning root that `.agent-loop/init.json` configures belongs to the project of that file. That also holds for a learning root that is a link or lies outside the project. Recall took the learning root itself for the project, so a compile was blocked by `missing project-local entry point` for a script that exists, and `MEMORY.md` and `composer.json` of the project were not read. `project_root` in the `config.json` of the learning root still comes first.
- `review --root PATH` on the command line reads the project at `PATH`, also when `PATH` is its learning root. The command audited a directory below the learning root instead, reported `fail` and wrote its reports there. Output that was compiled below the learning root is still found, and so is output below the working directory for a learning root that no project names. A `PATH` that does not exist is refused; `review code` created it and reported success. Hosts that call `ReviewCli` keep the workspace that they pass.
- `compile` says when the learning root does not exist. A mistyped `--root` looked like a project without matching guidance.
- `log-outcome` refuses a draft given both as `--draft` and as an argument. It logged the first and did not mention the other.
- A task description may start with `--`. `RecallCompiler::compile()` threw `Option --description requires a value.` for an `InlineCompileTask` with such a description. On the command line, write `--description=VALUE`.
- `compile --help`, `log-outcome --help` and `prompt --help` print the options of that command and exit 0. They exited 1 before. `help` also lists the `review` commands and their options.
- `help | head` no longer prints a PHP notice about a broken pipe.
- The same repository gives the same `recall.bundle.json` hash in every directory. Artifacts named the task brief, the operating-prompt manifest, the agent-map index and `composer.json` by the absolute path they were passed with, so two checkouts of one commit had different hashes and the briefing contained a path of the machine. A source below the project root is now named relative to it, also when it was passed relative to another directory; a source elsewhere keeps its path. The report about a search index that is missing or stale names its paths the same way, and the paths in its command start from the project root.
- `map_digest` in the edit context and in the verification plan is the digest of the stored agent-map index again. Recall left out the local bindings and exits of the index before it computed the digest, so it matched no map. The edit context uses them too, so it can name the type of more expressions, for example `string` instead of `mixed` for the result of a function call.
- `review blindspots <task>` finds the output that `compile --task <task>` wrote. The two commands had different default directories, so the audit reported `fail` with five missing artifacts for a task that was compiled. `.agent-recall/current` is still the default for a task without output in `.agent-loop/recall/<task-id>`.
- `review blindspots` and `review code` refuse the compiled output of another task and name both tasks. For a task that was not compiled they read whatever was in `.agent-recall/current`, so the review of one task could contain the briefing and the evidence of another. `ReviewAuditPreparer` and the prompt builders refuse it too. Output that does not name its task is still read.
- `log-outcome` reports what it recorded, and says `Nothing to log` for a draft without guidance and operating prompts. It printed `Logged outcome successfully` for a draft that adds nothing to the history and created `history/`, which could hide the real learning root, and `compile` asked to complete and log such a draft.
- `compile --task-brief PATH` refuses `--description`, `--file` and `--tag`, and a `--task` other than the task of the brief. It ignored them. `CompileRequest` already refused a brief together with an inline task.
- `unknown operating prompt id` lists the known ids.
- Two calls on one line become one verification question that asks for both. Each call had its own question with the same text but a different answer, so naming both was graded as wrong twice. No question is asked about a place where another called method cannot be verified, for example one of a PHP class or of an object of unknown type, and a question about a place with `new` leaves out the constructor that it calls; `omitted_probe_candidates` names the place. The probe generator version is now `2`.
- `prompt approval-queue` refuses a learning root that does not exist. It reported an empty queue with nothing to decide. For an empty queue it now names the learning root, and it reads the `MEMORY.md` of a project whose learning root `.agent-loop/init.json` names, so it can tell whether a proposal is already applied.
- `compile --kanban-context` with a file that does not exist no longer prints a PHP warning before the error.
- The commands in the documentation use `vendor/bin/` and the default directories. Some were not found as written, and others named a learning root that a new project does not have.
- A compile that is refused, for example for `--target` without `--map-index`, no longer leaves an empty output directory.

### Changed

- The briefing names a path that is both a task file and a scope once, as `File/path and scope`, instead of in two lists.

### Added

- `OutcomeLogger::record()` returns a `LoggedOutcome` with the number of recorded events. `log()` still returns the id.

## [0.31.4] - 2026-12-23

### Fixed

- Embedded text can no longer leave its code block. A project document with a line of four backticks closed its fence in `system.md` and `system.reviewer.md`, and what followed read as a section of the briefing. The same held for guidance directives, source excerpts in the repository edit context, and the validation commands in `system.md` and `validation-plan.md`. The fence is now longer than any run of backticks in the text, as the review prompts already did. Text without such a run renders byte for byte as before; a directive or command that contains three backticks now gets a longer fence.
- `BoundedChoicePromptBuilder` renders a task intent of several lines in a code fence, so its text can no longer add a candidate or a second `## Instructions` section to the prompt. The prompt for a task of one line is unchanged.
- A blocked compile no longer leaves the briefing of an earlier compile in the output directory. It removes the artifacts that still match the hashes of the earlier `meta.json` (`system.md`, `system.reviewer.md`, `validation-plan.md`, `recall.bundle.json`, `facts.json`, `selection-report.json` and the verification files). Files changed since then, drafts, `compilation-receipt.json` and files Recall did not write stay. `CompiledRecallOutputReader::briefingForTask()` returns `null` for a blocked output, as `reviewerBriefingForTask()` already did.
- `prompt approval-queue` renders the reason and the proposed rule of a candidate in a code fence, and every other value on one line. A candidate could add its own sections to the prompt that a person uses to approve it. A candidate whose `id` is not made of letters, digits, `.`, `_` and `-` is refused, because the prompt puts the id into the commands to copy.
- Peer feedback keeps characters whose UTF-8 bytes include `0x85`, such as `Å` and the Cyrillic `х`. They counted as a line break, so the claim was cut inside the character and `system.md` was not valid UTF-8. A line break in the `source` of a feedback item no longer ends the untrusted section.
- The redaction guard for the event history also refuses environment variables such as `DB_PASSWORD=x` and `OPENAI_API_KEY: "x"`, JSON fields such as `{"token": "x"}`, and an assignment such as `password=x` at the start of a later line or after a character such as `„`. These were written to the history before. In a record, a tab before or after `=` or `:` no longer hides an assignment. An empty value, a reference such as `$KEY`, a placeholder such as `<key>` or `...`, and a JSON number such as `{"token": 5}` still pass in these forms, but not after a plain `password=` or `token:`, as before. The guard is the same as in `voku/agent-learning` and is not a secret scanner.

### Documentation

- `SECURITY.md` no longer says that compilation prevents prompt injection. Embedded text cannot leave its code block, but a model may still follow instructions in it, and `compile` does not scan for secrets.

## [0.31.3] - 2026-12-22

### Changed

- The `agent-recall-consumer` skill calls `agent-loop setup paths` instead of `agent-loop init paths`. agent-loop drops the old name before 1.0 (voku/agent-loop#1868); `setup` exists since agent-loop 0.20.108.

## [0.31.2] - 2026-12-22

### Fixed

- The review prompts no longer contradict themselves (voku/agent-loop#1868):
  - The blind-spot prompt said to use only the embedded artifacts, while its lens asks to compare repository examples and to run probes. It now starts from the artifacts, allows reading the repository without changing it, and asks for the path of every piece of evidence. The coverage-claim section reports a test only when it is in neither place.
  - The blind-spot and code review prompts embed `system.reviewer.md` instead of the builder briefing `system.md`. Outputs without a reviewer briefing still use `system.md`.
  - `system.reviewer.md` no longer tells the reviewer to construct an L1 prompt or to carry out a build recipe. It lists the selected recipes with their floors under `Operating Prompts Selected for This Task`. `system.md` is unchanged.

## [0.31.1] - 2026-12-19

### Fixed

- Stop flagging unrelated retired proposals targeting the same shared guidance document (such as `MEMORY.md`) as conflicts when both active guidance and the retired proposal carry distinct `pattern_key` values (voku/agent-recall-compiler#380).

## [0.31.0] - 2026-12-19

### Added

- Every compile also writes `system.reviewer.md`, a reviewer rendering of the same compile result for a reader that judges a finished change against the Contract (voku/agent-loop#1868, voku/agent-recall-compiler#377). It keeps the task, its criteria and everything binding unchanged and shortens only material that serves building: navigation facts, repository edit context and search candidates become one pointer line, each rendered Learning precedent becomes one entry (title, LearningNote id, why relevant, prior case guidance) with no precedent dropped, and Context Explain entries that are plain provenance of selected sources are counted. Its first lines say what it leaves out and where `system.md` and `selection-report.json` are. Read it with `CompiledRecallOutputReader::reviewerBriefingForTask()`, which returns `null` for outputs compiled before this change and throws when a recorded reviewer briefing is missing or does not match its hash; `CompileResult::reviewerSystemPath()` and `CompiledRecallOutputPaths::reviewerBriefing()` name its path. Which reader receives it is the embedding host's decision.
- `meta.json` `output_hashes` gains the additive key `system.reviewer.md`, and the CLI compile report lists the file. `selection-report.json`, `facts.json`, `recall.bundle.json`, `validation-plan.md`, `recall-log.draft.json` and the shape of `compilation-receipt.json` are unchanged for the same input.

### Changed

- The Context Explain Plan in `system.md` counts entries whose fact the briefing already states (voku/agent-loop#1868): guidance excluded with `canonical_home_loaded` is counted by reason in the `Omitted Guidance` block, and a selected Learning precedent or a declared path's navigation status is counted in one line that names `Relevant Learning Precedents` or `Indexed Navigation Availability` and `selection-report.json`. Every other entry stays rendered per item. Apart from these entries `system.md` is byte-identical for the same input, every matched Learning precedent included in full and in the same order; an existing consumer keeps reading `system.md` through `briefingForTask()` unchanged.

## [0.30.0] - 2026-12-18

### Changed

- `log-outcome` writes one schema 2.0 `recall-compilation` line per compilation to `history/recall-selections.jsonl` instead of one line per selection event (voku/agent-learning#260). The line stores the compilation's shared data once, its selected guidance in full, and its excluded guidance as guidance ID to event ID, grouped by exclusion reason and guidance type. Every selection event keeps its ID. `nextEventId()` and the duplicate checks see the events inside such a line, so a history that `agent-learning history-compact` rewrote keeps working. Requires `voku/agent-learning ^0.27.0`, which owns the record and reads both shapes.
- Recording a Recall outcome no longer decodes the whole event history. `EventHistoryWriter` streams `recall-selections.jsonl`, `outcomes.jsonl` and `operating-prompt-outcomes.jsonl` and decodes only the lines that name an id or compilation of the batch (or, for `nextEventId()`, today's id prefix); a failed append is undone by truncating each file to its previous length instead of rewriting a full in-memory copy, and a history file that the failed append created is removed instead of being left empty. On a synthetic 21 MB / 13,400-line selection history, `nextEventId()` + one 46-event append went from ~230 ms to ~26 ms. A malformed line is still rejected when it could conflict with the batch; checking the integrity of the whole history is left to agent-learning's `validate`. The candidate scan uses several bounded patterns, so a batch of thousands of events cannot exceed the regular-expression size limit and silently skip the duplicate check; a numeric compilation id is matched as a string; and an append after a malformed last line without a newline starts on a new line, which a failed append removes again (voku/agent-recall-compiler#372).

## [0.29.36] - 2026-12-18

### Changed

- The Composer dist archive no longer ships development-only files: `.claude/`, `.release/`, `AGENTS.md`, `CODE_OF_CONDUCT.md`, `CONTRIBUTING.md`, `SECURITY.md`, `Makefile`, `renovate.json`, `docs/`, `examples/` and `tools/`. `src/`, `bin/`, `resources/` (bundled skills and operating-prompt catalog), `README.md`, `CHANGELOG.md`, `UPGRADING.md` and `LICENSE` still ship. No command, API or schema changes.

## [0.29.35] - 2026-12-18

### Added

- The bundled operating-prompt catalog has an `acceptance-criteria` recipe (L1, purpose `plan`, no arguments, no task context required). It tells the planner to write each acceptance criterion so that a reviewer can decide it from the change and the named evidence: name the observable and what it is compared with, bound the criterion to what the change touches instead of claiming something over all text or every case, state a condition by its cases, and claim only what the evidence can show. For a criterion that a review or a clarification shows to be too wide, it asks for the smallest change to that criterion alone, as a new revision for the approver (voku/agent-loop#1868). The `agent-recall-consumer` skill names the recipe.

## [0.29.34] - 2026-12-15

### Added

- Operating prompt recipes expose one optional presentation hint and example per purpose. Preview and compilation include the selected pair in the template digest. Manifests without a known purpose retain their existing content and identity (voku/agent-loop#1840).

## [0.29.33] - 2026-12-13

### Changed

- The shared continuation rules, which Recall renders into the L1 Operating Contract section and into the L2 meta prompt's delegated execution rules, now say that a slice groups related changes that are implemented and validated together, not a single edit, and that work proceeds slice by slice. Before the first slice, the agent checks the slice plan internally: every authorized item assigned to exactly one slice, no slice beyond the approved scope, dependency order, and an executable checkpoint per slice. If a correct plan would need a scope change or a human, owner, reviewer or accepted-risk decision, the agent stops with `HUMAN_DECISION_REQUIRED` / `BLOCKED` instead of amending the plan itself; the check is not approval. As before, the rules' first line tells the agent not to apply them to pure planning recipes such as `todo-card-handoff`. `docs/prompt-primitives.md` describes where the slice wording lives.

## [0.29.32] - 2026-12-13

### Added

- `SuppressedLearningPrecedent` now carries `noteScope` and `matchingNoteScope`, like `RenderedLearningPrecedent`: the scope the withheld note declares and the declared entries that selected it for the task (voku/agent-loop#1716). `CompiledRecallOutput::suppressedLearningPrecedents()` fills them from the `learning_precedent` fact's scope and `matching_note_scope`; both default to an empty list, also for bundles compiled before 0.29.31.

## [0.29.31] - 2026-12-13

### Added

- `RenderedLearningPrecedent::$matchingNoteScope` and the `learning_precedent` fact payload's `matching_note_scope` name the note-scope entries, as the note declares them, that selected the note for the task: entries that matched a task file, or `*`/`/` for a project-wide scope (voku/agent-loop#1716). `noteScope` minus these entries is the rest of the earlier case's scope, so a host no longer lists a directory entry such as `src/Workflow`, or a `./`-prefixed one, as historical when it is the entry that matched; it no longer needs to repeat Recall's path matching. A tag-only match names none. Direct construction validates the list like `noteScope`.

## [0.29.30] - 2026-12-12

### Fixed

- LearningNote scope matching no longer strips the dot of a dot-named path. Path normalisation trimmed every leading `.` and `/`, so `.github/workflows/ci.yml` became `github/workflows/ci.yml`: a note scoped `github` matched a task file under `.github/`, and `matching_task_files` reported the path without its dot, which made a host's comparison with the note scope fail (voku/agent-loop#1716). Normalisation now removes only `./` segments and leading slashes, after collapsing repeated slashes and backslashes as before.

## [0.29.29] - 2026-12-12

### Added

- `RenderedLearningPrecedent::$noteScope` carries the whole scope the earlier case's LearningNote declared (files, directories or globs), next to `matchingTaskFiles`, the current task's matches. `LearningPrecedentPreview::forCandidateScope()` and `CompiledRecallOutput::renderedLearningPrecedents()` fill it from the `learning_precedent` fact's existing `scope`, so `facts.json` is unchanged. A host can show the files outside the current task as historical evidence of that case without reading Learning itself (voku/agent-loop#1716); they are not files the current task must change. Direct construction rejects a `noteScope` that is not a list of strings, as it already did for `matchingTaskFiles`.

## [0.29.28] - 2026-12-11

### Added

- An embedding host can pass a `ReviewCheckpoint`, an independent review it recorded as its own workflow state, to `ReviewAuditPreparer::prepare(reviewCheckpoint: ...)`, `BlindSpotReviewer::review()` or `ReviewCli::withReviewCheckpoint()` (#353). The blind-spot audit then reports an INFO `review_checkpoint_supplied` finding that names the source, instead of the `missing_review_checkpoint` warning, which a governed `agent-loop` Run triggered on every task because its review is not session prose. Without a checkpoint, the session-marker check is unchanged.

## [0.29.27] - 2026-12-11

### Fixed

- Selected guidance for a named skill target no longer blocks compilation as contradicting a rejected or retired proposal on the same skill when the two match different task files and share no task tag. A skill is one `SKILL.md` document that holds unrelated guidance, like a Markdown target, but the existing exemption for shared Markdown targets recognised only targets ending in `.md`, so a task that touched files of two unrelated skill rules was blocked. The same task file or a shared tag still blocks.

## [0.29.26] - 2026-12-11

### Fixed

- Two applied guidance items for the same named target (for example one skill) no longer block compilation with "Multiple active guidance items target …" when both proofs point at the same current file snapshot. The check compared the proof's file path (`target_source_ref`, e.g. `docs/skills/x/SKILL.md`) with the target name (`x`), which never matches for a named target, so every task that selected two applied items of one skill was blocked. It now reads the proven file, requires every item to name that same file and hash, and requires each item's wording in it. Different proof files, a changed file, missing wording, or a `file` target whose proof names another file still block.

## [0.29.25] - 2026-12-09

### Fixed

- A briefing whose `MEMORY.md` was pruned to task-relevant sections now says so (#346). Under `## Repository Global Memory`, an excerpt note names the SHA-256 of the whole file and states that an omitted section is not evidence that no rule exists. Before, the excerpt read like the whole file. A memory delivered whole is rendered as before.

### Documentation

- `docs/memory-and-document-selection.md` records how `MEMORY.md` sections and registered documents are selected today, which declarations can express mandatory applicability, and seven known gaps left for a deliberate decision (#346). `tests/MemoryAndDocumentSelectionCharacterizationTest.php` pins that behavior.

## [0.29.24] - 2026-12-09

### Added

- The L2 recipe `developer-interview` (purpose `start`, required integer argument `maximum_questions >= 1`, aliases `developer interview`, `business rules interview`, `Entwickler-Interview`). It builds a project-specific prompt that surfaces the business rules a task depends on before a human approves its scope:
  - It reads all accepted evidence: the task, the project's rule documents in recall context (MEMORY.md, AGENTS.md, ADRs), any supplied interview evidence including answers a named human already recorded, and the code in scope.
  - It classifies each rule as VERIFIED (stated by the task, a rule document or a recorded human answer, with anchors), MISSING (no accepted source states it), SKIPPED (a source was named but not read, which is never evidence of absence) or CONTRADICTED.
  - A recorded human answer is an authoritative decision and is never asked again. Code behavior alone never makes a rule VERIFIED.
  - It asks one batch of at most `maximum_questions` questions about MISSING and CONTRADICTED rules and open edge cases. Each question records why the evidence leaves it open and the evidence it rests on.
  - The developer always gets a turn to ask back, answered only from evidence or as `UNKNOWN`. The agent never answers, waives or approves for the developer.
  - When the evidence settles every rule, it asks no filler questions: it reports the VERIFIED rules and leaves the decision to skip the interview to the developer.

  It differs from `clarify-missing-inputs`: it covers only business rules, asks in one recordable batch rather than one question at a time, and always runs both ways. It serves voku/agent-loop's developer interview round (voku/agent-loop#1647).

### Changed

- `clarify-missing-inputs` judges business rules against all accepted evidence: the task, the rule documents in recall context and any supplied interview evidence, including recorded human answers. A recorded human answer settles its rule. Code behavior alone never makes a rule VERIFIED. A rule no accepted source states is a `HUMAN_DECISION_REQUIRED` gap; a source named but not read is `UNKNOWN`, never evidence of absence; disagreeing sources are `CONTRADICTED`. When a human takes part, the clarification runs both ways: after its questions, the human gets a turn to ask back, answered only from evidence with concrete anchors or as `UNKNOWN`, outside `maximum_questions`, and neither side's questions or answers decide anything or add scope. Its argument is unchanged, so existing selections stay valid; its template digest changes.

## [0.29.23] - 2026-12-04

### Changed

- `compile` now ends its report with the `log-outcome --draft <file> --by <actor> --commit <sha>` command that completes `recall-log.draft.json`, with both placeholders explained and `--root` repeated when compile was given one. A direct, ungoverned compile previously named the draft but not the command that turns it into selection evidence, so drafts were left unlogged (voku/agent-recall-compiler#336).
- The outcome draft's `comment` lists the allowed outcome values and the rules `log-outcome` rejects on (a comment for `helpful`, `irrelevant`, `harmful` and `unknown`; `applied=true` for `helpful` and `harmful`; attribution for `helpful`) instead of pointing to `docs/guidance-events.md`. The list is generated from `OutcomeValue`, which `OutcomeLogger` now uses to enforce the same rules, and a test pins it to the logger's actual rejections.
- A draft with a `compilation_id` no longer pre-fills the legacy outcome-record fields (`id`, `session`, `guidance_used`, `constraints_used`, `applied_proposals`, `selected`, `applied`, `helpful`, `irrelevant`, `harmful`, `result`). `log-outcome` takes the event path for such drafts and never read them, so their presence only suggested they mattered. Drafts built without a `compilation_id` keep them.

## [0.29.22] - 2026-12-03

### Added

- `RenderedLearningPrecedent::$rootCause`: the precedent note's `root_cause`, read from the bounded content Recall already compiles, or null when the note has none. Hosts that surface precedents can now show why the earlier case went wrong, not only its title and guidance. In voku/agent-loop's dogfood runs (E5c/E5d, 2026-12-03), agents given only the title and guidance reached the correct design 0/3 times; with the full note, including the root cause, 2/3. The new constructor parameter is optional and last, so existing callers are unaffected.

## [0.29.21] - 2026-12-01

### Fixed

- Avoid false conflicts between guidance and rejected or retired proposals that target the same Markdown file but match separate task files. Conflicts with overlapping task files or matching tags remain blocked.

## [0.29.20] - 2026-12-01

### Changed

- Accept `voku/agent-map` `^0.26.0`.

## [0.29.19] - 2026-11-30

### Changed

- The blind-spot review's `missing_validation_evidence` check also accepts the task's own declared validation commands (`task.validation` in the compiled `recall.bundle.json`) as markers, next to the PHP markers. A Node/TypeScript task that declares e.g. `npm run verify` no longer gets this WARN on every report. A declared command matches only as the whole trimmed command with non-alphanumeric boundaries, so `make` does not match "makes"; non-string or blank entries and repeats are ignored. When the WARN still fires, "Searched markers:" lists the PHP markers followed by the declared commands. With no bundle, an unreadable or malformed bundle, or no declared commands, the report is byte-identical to 0.29.18. This is marker parity with PHP tasks, not execution evidence: `validation-plan.md` lists every declared command and is part of the scanned text, so a task that declares validation always satisfies the check, just as a plan naming `composer ci` satisfies the PHP markers whether or not it ran (voku/agent-loop#1142).

## [0.29.18] - 2026-11-30

### Added

- `ReviewCoverageClaim::MAX_PER_REVIEW` (256) is the public limit on coverage claims for one review. A host that stores claims ahead of a review can check this bound instead of copying the `@internal` `ReviewCoverageClaimList::MAX_CLAIMS`, which now equals it. The limit and the prompts are unchanged (voku/agent-loop#1383).

## [0.29.17] - 2026-11-29

### Added

- `ReviewCli::withCoverageClaims(list<ReviewCoverageClaim>)` returns a `ReviewCli` whose `review blindspots` and `review code` commands render the given coverage claims, exactly as `ReviewAuditPreparer::prepare(coverageClaims:)` and `CodeReviewPromptBuilder::build()` do. Claims cannot be expressed as argv, so an embedding host that records them (voku/agent-loop) passes them here when it dispatches the CLI; before, `review blindspots` always wrote a claim-less prompt for the same Contract revision and snapshot. The claim list is validated when it is passed (the same limits: at most 256, no repeated pair); claims never enter the audit report or its digest, the original `ReviewCli` is not changed, and without claims both prompts are byte-identical to 0.29.16 (voku/agent-loop#1263).

## [0.29.16] - 2026-11-29

### Added

- `ReviewCoverageClaim` and an optional trailing `list<ReviewCoverageClaim> $coverageClaims = []` argument on `ReviewAuditPreparer::prepare()` let a host such as `voku/agent-loop` list the focused tests a Contract revision added, each with the acceptance criterion it claims to cover. `ReviewCoverageClaim::forCriterion()` computes the criterion's `sha256:` digest, and `ReviewCoverageClaim::withDigest()` rejects a digest that does not match. Unsafe test paths, control characters, oversized values, more than 256 claims and repeated (test path, digest) pairs are rejected before anything is written. Claims appear in a "Focused-test coverage claims (unverified)" section of the blind-spot review prompt, and of the code-review prompt through `CodeReviewPromptBuilder::build()`. The section asks the reviewer to verify each claim and report criteria without one, and says claims are not evidence or approval. Claims never enter the JSON or Markdown audit report or its digest. Without claims, both prompts are byte-identical to 0.29.15 (voku/agent-loop#1263).

## [0.29.15] - 2026-11-29

### Changed

- The `system.md` Context Explain Plan now counts unselected agent-map edit-context candidates by omission reason, as it already does for project capabilities, irrelevant guidance and Learning precedents, instead of rendering a provenance block per candidate. Each omitted symbol and its reason are still listed once under "Repository Edit Context" > "Omitted Context", and `selection-report.json.context_explain`, `facts.json` and the bundle are unchanged. For an exact `Arrayy\Arrayy::create` target in `voku/arrayy` (382 omitted candidates), the briefing shrank from 239,490 to 76,593 bytes (#174, #314).

## [0.29.14] - 2026-11-28

### Fixed

- `RecallDecisionEngine::decide()` no longer blocks when append-only outcome history references a guidance ID that no longer exists (for example a constraint manifest its owner removed). Such an ID can never be selected, so it is reported once per ID as a warning with its record count; previously every later compile of the repository failed with "Conflict: outcome references unknown rule ID" (#311).

## [0.29.13] - 2026-11-27

### Added

- `compile --itp-source-hints <file>` (and `CompileRequest::$itpSourceHints`) adds an optional **PHP Architecture Rule Leads (Unverified)** section to L2 briefings from `voku/itp-context` source-hints JSON. Each referenced source is checked against its recorded SHA-256; stale or unavailable hints are reported as such. Omitting the option leaves compilation unchanged (#308).

### Changed

- The delegated-execution continuation prompt asks for a standalone completion report that keeps observed evidence, with its source, separate from unverified claims, and reports failing, skipped or missing checks as such (#303).

## [0.29.12] - 2026-11-24

### Fixed

- Allow applied guidance to share a target when the current target matches their recorded snapshot and contains each reviewed directive; keep unverified or competing changes blocked (#304).

## [0.29.11] - 2026-11-22

### Changed

- Accept `voku/agent-map` `^0.25.0` (opt-in TypeScript/JavaScript declarations; PHP-only maps are unchanged).

## [0.29.10] - 2026-11-21

### Fixed

- `OutcomeLogger::log()` accepts an outcome draft that names a proposal retired after the compilation. A draft records the guidance evaluated at compile time; when that proposal was legitimately retired before the outcome was logged (for example replaced by a successor constraint), logging failed with "referenced guidance … does not exist in learning repository", and agent-loop's `finish` kept routing the same command that could not succeed (voku/agent-loop#1132). Retired proposals now count as known, typed references: `evaluated_guidance` still checks the recorded `guidance_type` against the retired proposal's `target_type`, and ids unknown to the learning repository are still rejected. `RecallRetirement` gains an optional `targetType`.

## [0.29.9] - 2026-11-21

### Added

- `Output\CompiledRecallOutputPaths` names every artifact in one compiled Recall output directory (`identity()`, `briefing()`, `outcomeDraft()`, `verificationPlan()`, `verificationKey()` and the rest), so hosts no longer spell `meta.json`, `system.md`, `recall-log.draft.json` or `verification-plan.json` themselves. `CompileResult::paths()` returns it for a fresh compilation; `CompileResult`, `CompiledRecallOutputReader` and `VerificationArtifactWriter` now resolve their paths through it.
- `Verification\VerificationPlanReader::read()` returns a `VerificationPlanDocument` bound to the plan's exact bytes (`sha256`, `task_id`, `target`, probe and checklist ids, decoded plan). It returns null only once absence is established: the output directory can be listed and holds no `verification-plan.json` entry. Everything else throws instead of reading as absent or empty:
  - an entry that exists but cannot be reached (a dangling link, open_basedir, a failed lookup);
  - a missing or unlistable output directory;
  - an unreadable file, malformed JSON or a non-object;
  - a plan without the writer's top-level shape: `schema_version` `1.0`, every top-level key the writer emits with its JSON type, and `knowledge_probes`, `checklist` and `objective_gates` as arrays of objects with unique non-empty `id`s.

  Fields inside those entries other than `id` are not validated. On direct construction, `VerificationPlanDocument` validates its own fields: a non-empty path, task id and target, a `sha256:` digest, and lists of unique non-empty ids.

## [0.29.8] - 2026-11-21

### Fixed

- An applied DELETE is no longer selected as active guidance. Its target is gone and it carries no guidance text, yet a MEMORY.md task could still receive "Selected Active Guidance" naming the deleted row with the placeholder "No new wording provided". Until now it was dropped only when the loaded MEMORY.md hash happened to equal the hash recorded at apply time. It is now always evaluated as `inactive` and stays known to outcome history. An approved, not yet applied DELETE is still selected (#296).

## [0.29.7] - 2026-11-21

### Fixed

- Recall no longer reports an approved DELETE as contradicting a retired proposal for the same target. 0.29.6 fixed the same false conflict for rejected proposals only; a MEMORY.md row whose earlier REPLACE was retired still blocked every task touching MEMORY.md once the owner approved deleting it.

## [0.29.6] - 2026-11-21

### Fixed

- Recall no longer reports an approved DELETE as contradicting a rejected proposal for the same target. A DELETE removes the target and asserts no guidance text, so a rejected REPLACE of a MEMORY.md row no longer blocks every task once the owner approves deleting that row.

## [0.29.5] - 2026-11-20

### Changed

- Fresh-agent handoffs allow normally authorized repository and network access without requiring offline isolation. Discovery and clarification can use available authorized sources beyond Recall context (#290).

## [0.29.4] - 2026-11-20

### Changed

- `CompiledRecallOutput::hasFinalLearningPrecedentSelection()` reports whether `renderedLearningPrecedents()` reflects the compilation's final, bundle-bound selection. When it is false, the list shows render eligibility only, and it can include a note the briefing omitted because selected guidance covered it.
- Corrected the `LearningPrecedentPreview` contract: it covers the candidate files only, so it can differ from a compiled briefing in both directions. Compilation can add Map-derived scope, and selected guidance can cover a note. The 0.29.3 entry called the preview a superset.

## [0.29.3] - 2026-11-19

### Added

- `LearningPrecedentPreview::forCandidateScope()` previews which LearningNotes Recall would render for a candidate task scope, without compiling or writing anything. It uses the same selection, ranking and rendering budget as compilation, and fails closed on missing note evidence in the same way. It is a documented superset of the compiled result: only a full compilation knows which active guidance it selects, and that can cover a note's pattern. A host can therefore show a precedent while the task's scope is still a candidate, before the design is approved (agent-loop#1091).
- `CompiledRecallOutput::renderedLearningPrecedents()` lists the LearningNotes a compiled briefing renders (note id, pattern key, title, guidance, matching task files), in the briefing's rank order. The final selection comes from the bundle-bound `selection-report.json`, so it includes guidance coverage. Ranking is shared with the renderer through `LearningPrecedentRanking`. Hosts can name them instead of leaving them only in `system.md`. In agent-loop's learning-effect experiment, a scope-matched note was compiled into all three governed runs' briefings, and no agent opened it.

## [0.29.2] - 2026-11-19

### Dependencies

- Allow `voku/agent-map ^0.24.0` alongside `^0.20.0 || ^0.21.0 || ^0.22.0 || ^0.23.0`. 0.24.0 indexes `.phtml` templates as PHP source and keeps same-line calls apart in rename plans. That fix includes the byte range in the identity of call relations, so relation IDs differ from earlier versions. Recall only passes relation IDs through as evidence from the map it is given, and stores or compares none across versions. The full suite (426 tests) gives the same result against agent-map 0.24.0 and 0.23.0, and PHPStan passes. This unblocks downstream consumers (agent-loop, agent-ui) from adopting agent-map 0.24.

### Fixed

- The `agent-recall-consumer` skill linked the package embedding documentation with `../../../docs/embedding.md`, which only resolves inside this repository. Projected into a consumer (for example `.claude/skills/agent-recall-consumer/`), it pointed at the consumer's own root. It now uses an absolute package URL, and `PackageResourcesTest` rejects consumer-skill links that leave the skill directory.

## [0.29.1] - 2026-11-19

### Dependencies

- Allow `voku/agent-map ^0.23.0` alongside `^0.20.0 || ^0.21.0 || ^0.22.0`. 0.23.0 only adds pluggable template dialects, an experimental Smarty evidence API and Smarty/Blade template-reference fixes; Recall uses none of the changed APIs directly, and the full suite passes against both agent-map 0.23.0 and 0.22.7. This unblocks downstream consumers (agent-loop, agent-ui) from adopting agent-map 0.23.

### Fixed

- Release tag workflow: capture the target `CHANGELOG.md` once and match in-shell instead of `git show | grep -Fq` under `pipefail`. That pipeline fails with SIGPIPE (141) as soon as `grep` matches early in a changelog larger than the pipe buffer, reporting a present release section as missing. It failed 6/6 locally from 100 KB up and already blocked a voku/agent-learning release check at 75 KB (lesson from voku/agent-loop finding `2026-09-19.95209d`). `tests/ReleaseTagWorkflowTest.php` runs the real workflow script against a real repository with a local bare `origin`.

## [0.29.0] - 2026-11-13

### Removed

- **Breaking (fact shape):** the Map provider no longer computes implicit repository-wide `architecture_discovery` facts for tasks without explicit files or targets (agent-loop#1031). The fact was never rendered into `system.md`, never projected by context-explain, and read by no first-party host, yet cost ~112 s on a real repository. Provider contract versions move from 2.1/2.2 to 3.0/3.1. Explicit `agent-map discover` is unchanged.

## [0.28.1] - 2026-11-13

### Fixed

- Task-scoped memory pruning no longer throws a `TypeError` when the task description contains a numeric word (e.g. a year): PHP turns numeric-string token keys into ints, which were passed to `str_contains()` as the needle.

## [0.28.0] - 2026-11-09

### Added

- Add task-scoped recall pruning and intermediate bundle optimization (#457, #264). Prunes non-mandatory context from intermediate bundles when tasks specify narrow scope, while preserving 100% of required security, architectural, and workflow constraints.
- Cryptographically bind `resolved_facts_digest` to the intermediate compilation bundle identity via `CanonicalJson::digest`.

### Fixed

- Prevent suppression of applied guidance when memory is pruned (#264). Pruned memory explicitly marks `is_pruned = true` and omits `canonical_source_ref`, preventing `preferLoadedCanonicalHomes` from falsely suppressing guidance that belongs to pruned sections.

### Compatibility and scope

- Intermediate bundle formats remain backward-compatible; downstream consumers continue to receive standard bundle structures.
- Compilation outputs remain deterministic for identical inputs.

### Validation

- Tested with comprehensive PHPUnit test suite (422 tests, 2,218 assertions) and PHPStan Level 8 clean.
- Benchmark verified ~70-94% intermediate bundle size reduction on targeted tasks with zero loss of required constraints.

## [0.27.0] - 2026-11-07

### Added

- Add explicit `prompt explore` for context-light inquiry during conversations, research, architecture discussions, or unfinished work. It proposes one evidence-backed non-mutating investigative question or `NOTHING_TO_EXPLORE`, without creating tasks or execution authority.

### Compatibility and scope

- Existing `next-step`, `future-work`, and task execution contracts remain unchanged. Exploration does not invoke a model, auto-route a recipe, require a repository, or authorize cross-project edits.
- Do not ship the duplicate `opportunity-scan` command from closed unmerged PR #257. Native-memory and inference experiments #252/#254 and empirical reflection evaluation #259 are not part of this release.

### Validation

- PR #260 exact-head PHP 8.3/8.4/8.5 PHPUnit and PHPStan, plus installed `agent-loop` dogfood passed in Actions #42386042655; post-merge `main` PHP matrix passed in Actions #42386994481.
- `ExplorePromptTest` verifies command output bytes, argument rejection, evidence/abstention language, and separation from authorized work. Live-model semantic performance remains unverified.

## [0.26.0] - 2026-11-07

### Added

- Expose an optional, read-only bounded-choice candidate selection contract through `Selection\BoundedChoicePromptBuilder` and `Selection\BoundedChoiceValidator`. Callers provide a zero-indexed list of **existing source-backed recipe IDs**; the builder emits an LLM selection prompt, and the validator accepts only an unambiguous `{"selected":"cand_N"}` or `{"selected":"none"}` response. The package does not run an LLM or select a recipe automatically.
- Add opt-in `enforceWorkflowApplicability: true` prompt guidance to distinguish an explicitly requested working method from mere topical overlap. The legacy default remains unchanged.
- Expand the bundled, owner-controlled recipe metadata with `aliases` and `intents` and expose the values on `OperatingPromptRecipe`. The canonical JSON templates and explicit request/approval workflow remain authoritative.

### Security

- Reject duplicate or escaped JSON choice keys, additional fields, malformed and noncanonical candidate indices, and oversized model responses. Validate list shape, candidate IDs, candidate fields, and metadata supplied by direct PHP consumers to prevent ambiguous candidate-to-ID mappings.

### Compatibility

- Existing explicit operating-prompt selection and compilation are unchanged. No C daemon, native memory engine, SQLite retriever, LLM transport, implicit routing, mutation authority, or dependency change is introduced. The Navi-Brain and candidate-retrieval research remains in experimental PRs #252 and #254.

### Validation

- Source PR #255 passed PHPUnit and PHPStan under PHP 8.3, 8.4 and 8.5, including malformed JSON and PHP-caller regressions. An installed `agent-loop` context-governance consumer also passed. Post-merge `main` CI passed the PHP matrix at commit `f996fd44b7711a517168e7c016a41c246d920891`.

## [0.25.10] - 2026-10-31

### Added

- Add the explicit context-light `prompt next-step` reflection primitive. It re-grounds the observed task outcome (`DONE`, `INCOMPLETE`, `BLOCKED`, or `INCONCLUSIVE`) before recommending a single evidence-backed continuation, discriminating check, pivot, follow-up, external decision, or justified stop. It does not create workflow authority or assume successful completion.

### Validation

- `NextStepPromptTest` covers outcome classification, bounded recommendations, authority boundaries, CLI invocation, and rejection of unsupported arguments. GitHub Actions passed PHPUnit, PHPStan on PHP 8.3/8.4/8.5, and the installed `agent-loop` consumer dogfood at exact PR #249 head `a8f4c395dbf6213664fd9ffd4cf7aaa58c5c182c`.

## [0.25.9] - 2026-10-24

### Security

- Constrain manifest source paths and review/report files to the project, and refuse symlinked MEMORY.md, review, and output paths.

### Changed

- Task-backed code-review prompts now use first-draft falsification as the guaranteed default; optional engineering lenses can deepen a concern but their absence no longer blocks review.

- Collapse guidance that was excluded only as irrelevant (`no_scope_overlap`, `no_subject_match`) into a bounded reason/count summary in `system.md`'s Context Explain Plan, as already done for project capabilities and Learning precedents. Exclusions that carry evidence (`stale`, `superseded`, `conflicting`, `rejected`, `invalid_schema`, `inactive`, `canonical_home_loaded`) stay rendered per item, and `selection-report.json.context_explain` is unchanged. On an eight-briefing agent-loop replay with no guidance selected, a briefing dropped from 17,636 to 13,743 bytes.

### Added

- Add the L2 operating-prompt recipe `clarify-missing-inputs` (purpose `start`, required integer argument `maximum_questions >= 1`). It builds a project-specific L1 prompt that separates what recall context already verifies from the gaps that block the next step, classifies each gap as MISSING, UNKNOWN, CONTRADICTED or HUMAN_DECISION_REQUIRED, names for each the exact information or command output needed and the cheapest source, and asks at most `maximum_questions` ordered questions only where evidence cannot answer. It never invents commands, files, scope or authority, never answers human or owner decisions, and stops after clarification. Like every recipe it is selected explicitly and carries no workflow authority.

### Validation

- `ClarifyMissingInputsPromptTest` covers the template invariants and the bundled catalog's argument validation.

## [0.25.8] - 2026-10-08

### Changed

- Accept `voku/agent-map` `^0.20.0 || ^0.21.0 || ^0.22.0`, so installs can resolve agent-map 0.22.0 (and agent-graph 0.3 through `voku/agent-learning` 0.18.32). No Recall behavior change.

## [0.25.7] - 2026-10-08

### Added

- Constraint manifests accept an optional `subject_patterns` list of literal substrings naming what the rule is about. A constraint that declares it is selected by scope or tag only when the task description, an acceptance criterion, or a touched file also contains one of them; the selection reason is `subject_match`, and a task that is demonstrably not about the subject gets the exclusion reason `no_subject_match`. Directory-wide scopes such as `src/` therefore stop pulling a rule into every task below them. Constraints without the field, tasks without readable files, files that do not exist yet, paths leaving the project root, files over 2 MiB and directories over 400 files or 8 MiB all keep the previous behaviour (selected, reason `constraint_scope`), so missing information can never hide a constraint. `meta.json` and the bundle record `subject_patterns` only when a selected constraint has them, and `meta.json` now records the real selection reason of each selected constraint instead of always `constraint_scope`. Motivation: after file-pattern scopes (0.25.5), a consuming project still had constraints whose only plausible scope is a whole tree; the outcome history shows most of their selections rated `irrelevant` or `not_used`.

### Validation

- `ConstraintSubjectMatchTest` (16 tests): a task that never touches the subject, a touched file that does, the task text naming the subject without reading any file, fail-open without a reader and for an unreadable file, unchanged behaviour for constraints without patterns, scope and tag interplay, an excluded constraint that cannot block compilation, reader confinement (missing path, `..`, symlink out, oversized file, directory over the cap), the persisted reason and patterns in `meta.json` and the bundle, an unchanged persisted shape without patterns, and malformed manifests failing loudly. Disabling the gate fails 7 of the 16. Full suite 380 tests, 1981 assertions; PHPStan clean.

## [0.25.6] - 2026-10-08

### Changed

- Accept `voku/agent-map` `^0.20.0 || ^0.21.0`, so installs can resolve agent-map 0.21.0 (adds `agent-map watch`; no plan contract changes). The suite and PHPStan pass against agent-map 0.21.0.

## [0.25.5] - 2026-10-08

### Changed

- `BlindSpotReviewer` evaluates `security_sensitive_context` on what the task touches - the `task_files` and `task_targets` in `meta.json` - instead of on the whole Recall artifact text. `system.md` embeds the selected guidance prose, which names words such as `role`, `sql` and `permission` by construction, so the old scan raised the warning for 220 of 223 real reports (and 221 of 222 recorded reports were `warn`), which made the review gate carry almost no information. On the same reports the task-files signal fires for 14 (6%). The finding keeps its id and word-boundary matching, now reads "Task files or targets mention security-sensitive terms", and its evidence names the first five matching paths. A consumer that matched the old message text must match the finding id instead.

### Added

- Guidance and constraint scopes accept file patterns. A scope entry containing `*` or `?` is matched as a pattern instead of as a literal path: a pattern without a slash (`*_UnitCest.php`) matches the file name anywhere in the tree, a pattern with a slash (`modules/*/lib/*.php`) matches the whole path and everything below a matching directory, and `*` crosses directories. Directory-prefix scopes, the exact entries `*` and `/` (global) and every other existing behaviour are unchanged. Before this, an entry with `*` was compared as a literal path and never matched, so a pattern scope could only ever exclude guidance; the only such entry found in a mature consuming project was on a Finding, not on guidance, so no existing selection changes. Motivation: constraint manifests could only scope whole trees (`lib/`, `modules/`, `infra/`), which selected the same five constraints for nearly every task (1526 constraint selections, 82 percent of recorded outcomes `irrelevant` or `not_used`); a file-type scope such as `*_UnitCest.php` was inexpressible.

### Validation

- `BlindSpotSecurityMarkerTest` (5 tests): guidance prose in `system.md` and the draft no longer triggers the warning, task files and targets do, evidence lists the matching paths capped at five, and word-boundary cases are unchanged. Restoring the whole-text scan fails the guidance-prose test. `RecallScopePatternTest` (5 tests) covers file-name patterns, path patterns, mixed scopes, plain guidance and the unchanged prefix/global controls; disabling the pattern branch fails its four pattern tests. Full suite 364 tests, 1928 assertions; PHPStan clean. `composer ci` stops earlier in this checkout at `composer validate --strict` because the gitignored local `composer.lock` is stale against `composer.json`.

## [0.25.4] - 2026-10-06

### Changed

- Require `voku/agent-map` `^0.20.0` (was `^0.18.0`) so a consumer can also use `voku/agent-edit` `^0.3.0`, which needs agent-map 0.20. Map facts and plans consumed by Recall are unchanged: agent-map 0.19/0.20 only add `class_removal_plan@1.0` and the optional `non_php_references` residue block on plans.

### Validation

- The full PHPUnit suite passes against agent-map 0.20.0.

## [0.25.3] - 2026-10-03

### Changed

- Blind-spot review now starts by auditing supplied results, including the reviewer's own prior conclusions, as candidate claims against primary artifacts before generating new hypotheses. Material contradictions, omitted evidence, and unsupported causal attribution must be surfaced rather than inherited as truth.
- Document the existing owner split for self-review requests: artifact-backed result/conclusion audits use `review blindspots <task-id>`, while an already-authoritative plan that should continue executing after the check uses `execute-plan-with-blind-spot-check`. No new recipe, lifecycle state, or approval authority was added.
- Tighten the repo-first blind-spot lens while reducing its prompt size from 2,959 to 2,854 characters.

### Validation

- PR #223 exact head `c79e2afbdc44922c48567ff8c08c284fffbb1fd3` passed PHPUnit and PHPStan on PHP 8.3, 8.4, and 8.5 plus governed `agent-loop` context-explain dogfood and the released Learning identity bridge in Actions run #757.
- The merge commit `576cf64768ea502f36cbb496a4ada22a2da0ba22` passed post-merge `main` CI in Actions run #758. The review follow-up also pins that the self-audit text survives final `BlindSpotPromptBuilder` composition.

## [0.25.2] - 2026-10-03

### Added

- `CompiledContextExplainItem::$subjectId`: the id of the owner record an explain item is about, carried as a typed field. For a `learning_precedent` item it is the LearningNote id, written from the `note_id` the fact payload already holds - so a selected precedent, one held back by `covered_by_active_guidance` and one omitted by the context budget each name their note. Until now a consumer relating the item to its note had to take the id apart (`learning-precedent:<noteId>`), which is Recall's own format and not a contract (#220, #221).
- `null` means "not recorded", never "no such record": an item that is not about an owner record (for example a map omission) and a `selection-report.json` persisted before this field existed both read back as `null`. The reader treats `context_explain.subject_id` like every other field, so a non-string value is rejected.

No selection, rendering, authority or existing `id`/`source_ref` value changes; the new constructor parameter is trailing and optional. The persisted selection report remains bound to the compiled bundle by `bundle_sha256` but has no digest of its own, so this field has the same integrity as the existing explain items and no more.

### Validation

- Three reader tests (round-trip, a pre-field report still reads, a non-string value is rejected) and one projector test (selected, covered and budget-omitted precedents all carry the note id). Three mutants (reader ignores the field, projector drops it, reader skips the type check) each fail the suite.
- PR #221 head `49114c661ed269db6df7377ebb6b1edfa7c69cf5` passed the PHP 8.3/8.4/8.5 matrix and the governed context-explain job (4 check runs); its merge commit `efc70437a00a1af2121b4df618d326bd5f690949` passed the same on `main` (3 passed, 1 skipped). The changelog section itself was missed in #221 and is added by this release's prepare commit.

## [0.25.1] - 2026-09-29

### Added

- Review prompts accept a validated language tag, `measured`/`direct`/`unflinching` tone, and an optional bounded focus through `ReviewPromptOptions` and the `review` CLI. Code-review prompts also accept the language option.
- Keep presentation preferences outside deterministic blind-spot audit identity; generated prompts direct receiving agents to preserve evidence and machine-readable status tokens while using the requested language and tone.

### Validation

- Docker `composer ci` passed: 352 tests and PHPStan.

## [0.25.0] - 2026-09-23

### Changed

- Guidance outcomes are sparse. The compiled `recall-log.draft.json` starts with an empty `guidance_outcomes` list; a session adds rows only for guidance it has something to say about. Every selection is still recorded as a selection event.
- `log-outcome` accepts selected guidance without an outcome row and no longer requires `guidance_outcomes_withheld_reason` (still optional and still recorded when given). In real consumer history 82% of forced per-item judgements were invented `not_used`/`irrelevant` filler, which pushes guidance toward retirement.
- An added `unknown` row without a comment is still refused, now with a message that says to remove the row instead.

## [0.24.0] - 2026-09-23

### Added

- Record Learning-owned decision-time `attribution` (`seen_before_decision`, `also_prescribed_by`) on guidance outcome events; the outcome draft carries an explicit `attribution` slot per selected guidance row.
- Expose `CompiledRecallOutput::suppressedLearningPrecedents()`: relevant LearningNotes withheld from the briefing because their repository evidence needs review, so hosts can surface the otherwise silent suppression as Learning maintenance.

### Changed

- `log-outcome` refuses a `helpful` guidance outcome without `attribution`. A bare `helpful` cannot distinguish guidance that changed a decision from guidance that merely matched it; real consumer history showed labels written after the credited fix and decisions already prescribed by loaded skills and Constraints.
- Require `voku/agent-learning ^0.18.23`, which owns the attribution semantics; a round-trip test proves Recall-written outcomes parse into Learning's causal-audit set.

## [0.23.1] - 2026-09-22

### Fixed

- Keep explicitly declared task-scope paths visible in L2 context even when those authorized paths do not exist yet, so missing implementation scope remains observable instead of being silently dropped.

## [0.23.0] - 2026-09-22

### Added

- Make the `missingness-audit` recipe surface acceptance-to-scope gaps as explicit implementation-authority and verification-scope blockers instead of leaving the agent to infer them.

### Changed

- Bound rendered context-explanation capability detail by task relevance while retaining complete capability facts and provenance in the canonical selection report and facts artifact.

## [0.22.1] - 2026-09-20

### Changed

- Delegate Search embedding-provider restoration from `MapRecallProvider` to Map's typed `SearchIndexStore::semanticProvider()` owner API.

## [0.22.0] - 2026-09-20

### Changed

- Consume Map 0.18's typed `SearchReadinessInspector` for Search currentness, capability, snapshot identity, and recovery projection instead of reconstructing Search metadata in Recall.
- Refuse unverifiable Map snapshots and empty or stale Search projections explicitly in Recall navigation facts.

## [0.21.0] - 2026-09-20

### Changed

- Require `voku/agent-map ^0.17.0`, the released optional Search maintenance owner baseline used by first-party consumers.

## [0.20.0] - 2026-09-20

### Changed

- Require `voku/agent-map ^0.16.0`, aligning Recall with the released bounded Map preparation owner baseline used across first-party consumers.

## [0.18.0] - 2026-09-19

### Changed

- Require `voku/agent-map ^0.15.0`, the released Map preparation-owner baseline used by first-party consumers.

## [0.19.0] - 2026-09-19

### Added

- Let typed `CompileRequest` carry explicit `OperatingPromptRequest` selections so embedding hosts can use Recall-owned operating recipes without reconstructing `--operating-prompt` CLI JSON.
- Allow `InlineCompileTask` to represent context-only inline compilation without fake code targets, matching the existing standalone compile semantics used by durable handoff construction.
- Reject duplicate typed operating-prompt selections during direct PHP construction, matching the CLI validation boundary.

## [0.17.11] - 2026-09-17

### Added

- Allow `voku/agent-map` `^0.14.0`.
- Discover configured `learning_root` from `.agent-loop/init.json` in `PathResolver`.


### Fixed

- Stop blocking guidance that replaced a retired proposal. `RecallDecisionEngine` rejected every selected guidance whose target matched a retired proposal, including the proposal named in that retirement's `superseded_by`, so replacing a memory or skill row blocked its own successor. `RecallRetirement` now carries `supersededBy` (read from `superseded_by`), and only retirements that do not name the selected guidance still count as contradictions.

## [0.17.9] - 2026-09-14

### Added

- Resolve bundled operating prompts through owner API in CLI (#181).

### Fixed

- Project payload-backed map navigation facts in `RecallPromptBuilder::buildSystemMd()`. When a task declares known files, exact symbols, classes, methods, and line ranges are now rendered into `system.md` under `## Navigation Facts` instead of collapsing into a solitary map index path, removing unnecessary coding-agent source rediscovery. Closes #174.
- Replay tagged release markers before changelog gates in release workflow (#183, #184).

### Validation

- `composer ci` passed with 328 tests, 1793 assertions, and PHPStan clean level max.

## [0.17.8] - 2026-09-14

### Fixed

- Preserve both the earliest and latest content from oversized append-oriented Session `decisions.md` and `assumptions.md` artifacts in review prompts using a bounded head+tail projection, so recent decisions no longer disappear behind the 5 KB head truncation boundary.

### Validation

- Exact product commit `1efd48487431dd9c122c7a6257af8dd3f920647c` passed PHPUnit and PHPStan on PHP 8.3, 8.4, and 8.5 in Actions run `34779676024`.


## [0.17.7] - 2026-09-13

### Added

- Add typed consumer and maintainer resource scoping to `PackageResources`: `consumerSkills()` exposes `agent-recall-consumer`, and `maintainerSkills()` exposes `agent-recall-compiler-maintainer`.


### Added

- Make resumable checkpoint an explicit `continue-until-done` prompt primitive and use case, ensuring structured task resumption across session boundaries.
- Allow `voku/agent-map ^0.13.0` beside existing 0.10, 0.11, and 0.12 compatibility lines.

### Validation

- `composer ci` passed with PHPUnit (319 tests, 1768 assertions) and PHPStan Level Max static analysis with zero errors.

## [0.17.5] - 2026-09-12

### Added

- Forward the current task identity to Learning's bounded precedent owner query, so Recall selects task-relevant retained experience without falling back to repository-wide discovery.

### Fixed

- Preserve numeric task identities in Learning's lineage depth projection. PHP normalizes numeric array keys to integers; Recall now retains their string identity rather than rejecting valid owner output.
- Keep the runtime omission tail bounded while preserving complete per-precedent audit provenance in Recall-owned evidence.

### Validation

- The exact release candidate must pass PHPUnit and PHPStan on PHP 8.3, 8.4, and 8.5 plus the installed `agent-loop` consumer proof that pins released Learning 0.18.5 and exercises numeric task id `403`.
- This patch supersedes the published `0.17.4` package source for numeric task-id lineage. Existing release tags remain immutable; the marker targets this release-ready commit only.

## [0.17.3] - 2026-09-08

### Added

- Expose `ReviewReportReader::jsonPath()` as the supported read-only owner projection for the canonical deterministic review JSON artifact path, so lifecycle hosts can describe missing or invalid review evidence without reconstructing Recall's private `reviews/<task>.blindspots.json` layout.

### Changed

- `ReviewReportReader::read()` now resolves the report through the same owner path projection, keeping expected-path diagnostics and persisted evidence reads on one Recall-owned boundary.

### Validation

- PR #162 exact head `90086b1caac30f702a8caf912e19aef55b7a2ecb` passed PHPUnit and PHPStan on PHP 8.3, 8.4, and 8.5 plus the governed installed `agent-loop` consumer dogfood before merge.
- The owner API merged as `5571a027a37037d9f797a17ab071b11030e617d8`; this release candidate reruns the repository release gates on top of that exact owner change.

## [0.17.2] - 2026-09-07

### Changed

- Widen dependency constraint to support `voku/agent-map` `^0.10.0 || ^0.11.0` and `voku/agent-learning` `^0.18.1`.

## [0.17.1] - 2026-09-07

### Fixed

- Keep the optional LearningNote precedent provider unavailable when the configured project Learning root does not exist. Recall 0.17.0 treated the installed `voku/agent-learning` class alone as provider availability, then called the bounded owner lineage API with a missing root and broke clean consumers with `Learning root must be an existing directory.` Existing Learning roots still flow through the owner API and retain fail-closed stale/corrupt-state behavior.
- Add a focused regression proving an absent project Learning root never invokes the owner projection, and make the positive installed-owner fixture use an actually existing root.

### Validation

- PR #161 exact head `a45ee40b207807c6ad54fe304a5a4515a2a1d3ae` passed PHPUnit and PHPStan on PHP 8.3, 8.4, and 8.5 plus the governed installed `agent-loop` consumer dogfood before merge.
- The owner fix merged as `a69112e1cab536e30a9fff0ff985ea6b90a7ca13`; this release candidate reruns the repository release gates on top of that exact fix.

## [0.17.0] - 2026-09-07

### Added

- Replace the broad `LearningNote` candidate acquisition path with the bounded task-precedent query consuming `voku/agent-learning` `0.18.1` (`LearningLineageService::precedentsForTask()`). Precedent discovery is now scoped to the canonical task identity (`TaskBrief::$id`) rather than scanning all active notes repository-wide.
- Introduce `LearningTaskPrecedentProjection` modeling the bounded lineage envelope (`taskId`, `precedents`, `identityIds`, `depthByIdentityId`, `relations`, `maximumDepth`, `maximumResults`, `truncated`).
- Enrich `learning_precedent_observation` facts with query and selection telemetry (`candidates_returned`, `candidates_considered`, `precedents_selected`, `selected_precedent_ids`).
- Support adaptive rolling plan horizons in operating prompts (#158).
- Support semantic delta refinement for L1 prompt contracts (#157).

### Changed

- Update `voku/agent-learning` dev dependency to `0.18.1`.
- Preserve deterministic precedent ranking (state rank > specificity > tag overlap > note ID) within the bounded task lineage set returned by Learning.
- Propagate owner exceptions and stale states from `voku/agent-learning` explicitly through Recall instead of falling back to global absence claims.

### Removed

- Drop dead legacy SHA-1 repair paths in map integration.

### Validation

- Repository CI passing on PHP 8.3 with 306 tests and 1712 assertions.
- PHPStan Level Max static analysis passing with zero errors.
- Strict Composer validation passing.

## [0.16.0] - 2026-09-06

### Added

- Publish `CompiledRecallBriefing` through `CompiledRecallOutputReader::briefingForTask()` so lifecycle hosts can consume the canonical task briefing with exact path/content/SHA-256 identity without knowing Recall's private `system.md` layout.
- Add typed inline compilation through `InlineCompileTask -> CompileRequest -> RecallCompiler -> CompileResult`, allowing embedding hosts such as `agent-loop edit` to compile task id, description, and concrete targets without constructing Recall CLI tokens or stabilizing `Command\CompileCommand`.
- Add unit test assertions for `todo-card-handoff` and `execution-dispatch` operating prompt recipes in `DiscoveryProductionHandoffPromptTest` (Recall #110 work-package / dispatch lifecycle proof).

### Changed

- `CompileRequest` now accepts exactly one task source: a persisted task-brief path or a typed inline task. Both routes continue through the same existing Recall compilation semantics.

### Fixed

- Fully qualify anonymous class types in `LearningNoteRecallProviderTest` so Level Max PHPStan passes cleanly without iterable warnings.

### Validation

- PR #151 landed the compiled-briefing owner projection with its owner-side regressions and governed consumer dogfood.
- PR #153 exact head `f84eff255c9f72c4edcca7ae3c003db6412f9424` passed repository CI before merge, including the typed target-aware inline compilation regression.
- This release PR must rerun the full PHP 8.3/8.4/8.5 PHPUnit + PHPStan matrix plus PR-only governed `agent-loop` dogfood on its exact head before merge.

## [0.15.0] - 2026-09-04

### Changed

- Require `voku/agent-map ^0.10.0`, which moves its Make include to
  `resources/make/agent-map.mk` and introduces `PackageResources`.
- Move package-owned skills and operating-prompt catalog from root `skills/` to `resources/skills/` following the shared repository layout convention. Introduce `PackageResources` as the single owner of package-shipped asset paths.

### Fixed

- Type the anonymous `LearningNoteProjectionSource` in the test suite explicitly.
  PHPStan does not apply a constructor `@param` docblock to a promoted property,
  so `active()` was reported as returning `array` rather than
  `list<LearningNotePrecedentProjection>`; 0.14.0 shipped with `composer ci` red.
- Widen `VerificationPlan` analysis fingerprint parameter type to `array<string, mixed>|null`
  for `agent-map 0.10.0` `AnalysisFingerprint` compatibility.

## [0.14.0] - 2026-09-04

### Added

- Compile active `voku/agent-learning` LearningNotes as deterministic, low-authority precedents through the Learning owner's public projection API. Recall selects only explicit scope/tag matches, keeps precedent prose bounded, preserves replay identity, and exposes selection, omission, suppression, and review-needed reasons without treating solved cases as current task authority.
- Publish `ReviewAuditPreparer` as the typed Recall-owned boundary for deterministic review evidence preparation, so embedding hosts no longer need to reproduce CLI/private review preparation behavior.
- Publish `BundledOperatingPromptManifest` so hosts can locate the shipped operating-prompt manifest through a Recall-owned API instead of reconstructing package paths.

### Changed

- Treat the LearningNote capability as optional per project root: merely installing `agent-learning` does not change provider snapshots when no active owner projections exist for the current repository.
- Keep LearningNote precedence explicit below active project skills and above legacy repository memory, and document the distinction between precedent context and active authority.
- Clarify that the deterministic review audit and semantic L2 review are separate concerns; an audit result does not imply semantic review completion or acceptance.

### Fixed

- Ground optional LearningNote projection in the current project root and omit unavailable/empty optional providers instead of introducing unrelated compilation drift.
- Preserve exact context-explain shapes and typed LearningNote/provider data under PHPStan while keeping unsupported or malformed owner evidence fail-closed.

### Validation

- Current pre-release `main` head `39d44d519b7c7301f769c2a37935675513070edb` passed repository CI in Actions run `33581972446`.
- PR #146 exact head `c9f0ea5a4fdf9083d46b14e1bbc0a0478fefa9fc` passed PHP 8.3/8.4/8.5 PHPUnit + PHPStan, governed context-explain dogfood, released `voku/agent-learning 0.14.0` compatibility, and completed review with all threads resolved.
- The release PR must rerun the full PHP 8.3/8.4/8.5 matrix plus PR-only governed `agent-loop` context-explain dogfood on its exact head before merge.

## [0.13.16] - 2026-08-31

### Changed

- Require released `voku/agent-map` `^0.9.0` and run the governed `agent-loop` context-explain dogfood against Map 0.9.0 instead of the retired pre-0.9 dependency line.
- Update the portable map-root regression fixture to Map schema 2 / SHA-256; Recall does not restore support for Map schema 1 or add compatibility aliases around removed 0.9 surfaces.

### Validation

- PR #137 compatibility head `2b02a3013ef2c2d12ab89556c217b725a5f5aec2` passed the PHP 8.3/8.4/8.5 PHPUnit + PHPStan matrix and the governed installed `agent-loop` context-explain dogfood using released `agent-map 0.9.0` in Actions run `33387614396`.
- This release changelog entry is the only change added on top of that validated compatibility head; the resulting release head remains gated by the same repository CI before merge.

## [0.13.15] - 2026-08-26

### Added

- Publish the read-only `OperatingPromptCatalog` embedding API with immutable recipe, argument, validation, and deterministic preview projections so hosts can build prompt tooling without parsing Recall manifests or rendered CLI output.
- Expose Recall-owned recipe presentation/input metadata and owner-derived applicability signals, including whether task context or current mutation authority is required and whether free-form developer instructions are allowed.

### Changed

- Route `OperatingPromptRecallProvider` through the same public catalog used by embedding hosts, keeping recipe parsing/rendering and validation under one semantic owner while preserving legacy schema-1.0 custom manifests.
- Harden marker-driven release tagging and document the Recall owner/dependency boundary plus the anti-premature-completion concepts that should be adapted without creating duplicate lifecycle or evidence authorities.

### Fixed

- Keep direct operating-prompt request and recipe/argument runtime guards both fail-closed at runtime and valid under PHPStan after the typed catalog API landed.

### Validation

- PR #126 merged the typed catalog/preview boundary after exact-head PHPUnit/PHPStan verification; PR #127 added owner-derived applicability coverage for execute, dispatch, discovery, and start scenarios.
- The post-merge runtime-guard correction is included in this release target, and the release remains gated by the repository PHP 8.3/8.4/8.5 PHPUnit + PHPStan matrix.


## [0.13.14] - 2026-08-26

### Added

- Add the `plan-as-draft` operating recipe so an apparently complete plan can be challenged as a minimum baseline and strengthened without inventing authority, scope, or missing evidence.
- Add typed persisted context-explanation projections/readers, including selected/excluded guidance and first-class constraint metadata, so consumers can explain the exact compiled context without re-reading current Learning state.
- Add typed `KanbanContextProjection` embedding input so a host can pass the bounded board facts Recall already consumes without persisting a second orchestration-owned context file; the standalone `--kanban-context <path>` contract remains supported.

### Fixed

- Persist selected constraint scope, validation commands, status, and tags in compiled selection evidence so later explanation reads historical compilation truth instead of reporting available-at-compile-time metadata as unavailable.
- Run the package PHPStan check with its explicit 512M analysis budget so the standard Composer CI entry point remains reliable in the supported container runtime.

### Validation

- The Kanban projection owner slice passed PHPUnit and PHPStan on PHP 8.3, 8.4, and 8.5 plus governed `agent-loop` context-explain dogfood on exact PR #121 head `ff1cbbbc333088df84cf7eaf8c30b5d8743913c2` in Actions run `32905912065`.
- The persisted context-explanation/constraint metadata changes were independently regression-covered on their merged owner PRs before this release metadata slice.

## [0.13.13] - 2026-08-24

### Added

- Add `CompiledRecallOutputSuperseder` beside the compiled Recall output model so lifecycle hosts no longer implement Recall-owned output archival themselves. Existing output is archived by the persisted identity digest when available, fallback names remain collision-safe, and dangling symbolic links are treated as occupied archive paths instead of being overwritten or causing the rename to fail.

### Validation

- PR #114 exact head `aede433affb0d5481c290ba65a2b5fc73f69cafc` passed PHPUnit and PHPStan on PHP 8.3, 8.4, and 8.5 plus governed `agent-loop` context-explain dogfood in Actions run `32704270415`. CodeRabbit's dangling-symlink collision finding was reproduced, fixed, regression-covered, and automatically resolved on the final head.

## [0.13.12] - 2026-08-24

### Changed

- Multi-item delegated execution now defines bounded executable slices before implementation, validates each slice, continues still-authorized independent work past dependency-local blockers, distinguishes `PRE_EXISTING`, `INTRODUCED`, and `UNKNOWN_ORIGIN` validation failures when practical, and reconciles final completion claims against actual artifacts and evidence.
- Project future-work reflection now exploits still-hot repository context to identify one highest-leverage next investment with concrete evidence, semantic owner, prerequisite, expected leverage, validation approach, and smallest independent follow-up slice while preserving `NO_FURTHER_INVESTMENT` and authority boundaries.
- Prompt-primitives documentation now routes recurring natural-language continuation and future-investment intents to their existing semantic owners instead of encouraging duplicate prompt recipes.

### Validation

- PR #108 exact head `fe3159fd54bc55ac30480698fd469aa679a80672` passed PHPUnit and PHPStan on PHP 8.3, 8.4, and 8.5 plus governed `agent-loop` context-explain dogfood in Actions run `32664987840`.
- PR #109 exact head `9dc9528ccde4c7abf534defd04ba2ed0ab5b2deb` passed PHPUnit and PHPStan on PHP 8.3, 8.4, and 8.5 plus governed `agent-loop` context-explain dogfood in Actions run `32665686309`.
- PR #111 exact head `7572702f8e5fd239ea3afdf6ddb93b81d65e10eb` passed PHPUnit and PHPStan on PHP 8.3, 8.4, and 8.5 plus governed `agent-loop` context-explain dogfood in Actions run `32692426818`; AccessLint and CodeRabbit were green and CodeRabbit reported no actionable comments.
## [0.13.11] - 2026-08-23

### Added

- Add bundled L2 `discovery-first` and `production-ready-handoff` operating recipes for repository re-grounding and fresh-agent execution handoff without inventing authority, commands, or scope.
- Add bundled L1 `execute-plan-with-blind-spot-check` for executing an existing authoritative plan only after a bounded evidence-backed self blind-spot pass; disproved assumptions may change only the smallest affected plan step, while missing Done When or executable verification evidence fails closed instead of being invented.

### Changed

- Governed Recall consumer guidance now routes ordinary lifecycle work through `agent-loop enter <task-id>` and `agent-loop finish <task-id>` plus the canonical next action instead of teaching a stale internal phase choreography.

### Validation

- PR #98 passed PHPUnit and PHPStan on PHP 8.3, 8.4, and 8.5 plus governed `agent-loop` context-explain dogfood for the discovery/handoff recipes.
- PR #102 passed PHPUnit and PHPStan on PHP 8.3, 8.4, and 8.5 plus governed `agent-loop` context-explain dogfood for `execute-plan-with-blind-spot-check` on exact head `eaa0fab86cf58c4a2f622dca490ad134b50f052f`.
- `agent-loop` PR #272 ran current Loop head `3c38e332c8f4ee87466fed67166ecff4af532f53` against exact Recall candidate `285ba3413a0a92c3dd34251c6bac3e6e574dc73a`; prompt-primitives dogfood run `32662042560` installed the candidate catalog and proved `workflow plan` accepts the new L1 recipe. The probe PR was then closed unmerged because no Loop product change or minimum-version bump was required.
## [0.13.10] - 2026-08-20

### Fixed

- Stop a file's navigation fact from absorbing the relation graph of every sibling that shares an inherited base class. A map file entry also lists the parents its own symbols extend, so an external base such as `PHPUnit\Framework\TestCase` is attributed to every file inheriting it; matching incoming relations against those shared ids grew with the square of the inheriting files. On a 311-file repository one test file's fact carried 88,179 relations (33.7 MB) instead of 949 (0.39 MB), and the compiled bundle reached 124 MB. Symbols listed under more than one file are now excluded from that matching, since a symbol listed by several files is declared by none of them. Files that declare their own symbols are unaffected.

### Validation

- PR #99 passed the PHP 8.3, 8.4, and 8.5 PHPUnit/PHPStan matrix plus governed `agent-loop` dogfood on exact head `c6ce6edb896499db8c2bd28eea1b0bc1e53da977`; no review threads or submitted review findings remained before merge.
## [0.13.9] - 2026-08-19

### Added

- Let `RecallFactsDocumentReader` own the standalone facts-document path through `path()` and `readFromOutputDirectory()`, so hosts no longer need to know the private `facts.json` filename.

### Validation

- PR #96 passed PHPUnit and PHPStan on PHP 8.3, 8.4, and 8.5 plus governed `agent-loop` dogfood; CodeRabbit reported no actionable review thread on the final head.
## [0.13.8] - 2026-08-19

### Added

- Add `RecallFactsDocumentReader` and `RecallFactsDocument` so hosts consuming a standalone compiled facts document can read its canonical bundle identity and typed facts without decoding Recall JSON themselves.

### Changed

- `CompiledRecallOutputReader` now delegates facts parsing to the same owner reader, leaving one implementation of the persisted facts schema inside Recall.
- Facts-document reading validates the real `1.0` document shape, raw lowercase 64-hex bundle digest, JSON-object root, and list-shaped fact collection while preserving open fact payload meaning for the host.

### Validation

- PR #94 passed PHPUnit and PHPStan on PHP 8.3, 8.4, and 8.5 plus the governed `agent-loop` context-explain dogfood.
- CodeRabbit reported no actionable review thread on the final PR head.
## [0.13.7] - 2026-08-19

### Added

- Add `CompiledRecallOutputReader`, `CompiledRecallOutput`, and `RecallFact` as the typed read side of compiled Recall output for lifecycle hosts.
- Expose semantic task/Contract binding, compilation identity, selected guidance/constraints, facts, task files, outcome-draft presence, bundle/facts readability, legacy task fallback, and owner-recorded output-integrity checks without requiring consumers to know Recall filenames or JSON keys.

### Changed

- Missing task identity matches no task; corrupt bundle/facts remain distinguishable from absent artifacts so hosts can preserve stale/incomplete recovery semantics.
- Recall now owns the legacy `current` task fallback and validation of its recorded output hashes, including rejecting unsafe recorded relative paths before hashing.
- Fact provenance and scope are preserved alongside the open payload; real object-shaped `selected_constraints` are exposed as their semantic IDs.

### Validation

- PR #92 passed CI on its final implementation head and resolved all three actionable CodeRabbit review threads.
- Consumer-driven Slice D work in `agent-loop` exercised the API against the existing lifecycle call sites and forced the reader to preserve real constraint, fact-provenance, missing/corrupt, task-fallback, and output-integrity semantics instead of simplifying fixtures around them.
## [0.13.6] - 2026-08-18

### Added

- Add `ReviewReportReader`, `ReviewReportArtifact`, and `ReviewReportPaths` so PHP lifecycle hosts can consume the current blind-spot report and its exact persisted SHA-256 identity without reconstructing Recall's file layout or JSON schema.

### Changed

- `ReviewReportWriter` now uses the same canonical path owner as the reader without changing the existing review artifact layout.
- Present-but-invalid, task-mismatched, binding-invalid, or internally inconsistent review reports fail explicitly; only an actually missing report returns `null`.
- Review artifact identity remains evidence only: Recall does not infer or record acknowledgement authority for lifecycle hosts.

### Validation

- PR #87 added focused regressions for missing state, exact persisted-byte identity, Contract/snapshot binding preservation, task mismatch, and status/finding consistency.
- GitHub Actions for the final PR head remained queued due runner congestion at merge time, so no green-CI claim is made for this release. The exact diff was reviewed before merge and the decoded report shape was made explicit for static analysis.
## [0.13.5] - 2026-08-18

### Added

- Add the bundled `test-driven-development` L2 operating recipe for evidence-backed RED/GREEN/REFACTOR work without turning test-first technique into workflow authority.
- Add typed `CompileRequest`, `RecallCompiler`, and `CompileResult` APIs so PHP lifecycle hosts can embed governed Recall compilation without reproducing CLI option spelling, provider composition, or artifact rules.

### Changed

- Embedded Recall compilation can suppress the human CLI success report while the standalone CLI keeps its existing output, allowing outer JSON or structured host protocols to remain valid.
- Document the PHP embedding boundary in the public docs and consumer skill: hosts own when compilation runs; Recall continues to own what compilation means.

### Validation

- PR #84 passed its exact-head CI before merge for the reusable TDD recipe.
- PR #85 passed CI run #380 after the public API regression suite and PHPStan correction, including the existing governed integration dogfood.
## [0.13.4] - 2026-08-17

### Changed

- `continue-until-done` now treats slice-by-slice self-confirmation as an internal continuation check only. Autonomous execution may continue while existing authority remains valid and evidence supports the next step, but it cannot satisfy human, owner, reviewer, accepted-risk, or approved-contract decisions by confirming itself.
- Crossing an external authority boundary now requires `HUMAN_DECISION_REQUIRED` / `BLOCKED`, while successful completion requires the configured Done condition to be satisfied by observed evidence.

### Validation

- PR #82 first reproduced the missing authority boundary with a test-only red regression, then passed PHPUnit and PHPStan on PHP 8.3, 8.4, and 8.5 plus the governed installed `agent-loop` context-explain dogfood.
- Exact release target `4c621e1e7ff511a7e1cc5c5aa70059b5aa532c5a` passed main-branch CI run #374 after merge. CodeRabbit was rate-limited for #82, so no external-review claim is made.
## [0.13.3] - 2026-08-17

### Added

- Add the bundled `todo-card-handoff` L2 recipe for self-contained durable task handoff to coding agents without chat, Session-private context, hidden reasoning, or prior-agent memory. The recipe requires repository anchors, verified/inferred separation, bounded next steps, observable acceptance, and the repository's existing task owner instead of inventing another backlog format.

### Changed

- Code-review and blind-spot L2 prompts now treat every LLM-produced statement as a candidate claim rather than repository truth. Material claims must be re-grounded against current authoritative artifacts or deterministic evidence before acting; detailed patches, scorecards, confident rationale, or review provenance do not prove that named classes, boundaries, bugs, or metrics exist.
- Blind-spot prompts now inherit the existing first-draft falsification lens and require material claims to carry an epistemic status plus concrete supporting or contradicting evidence. Review findings remain investigation candidates rather than instructions to modify code.

### Validation

- PR #79 added a real CLI compile regression for the bundled TODO handoff recipe.
- PR #80 first reproduced the missing model-output trust boundary with a red regression, then preserved the existing sub-1500-byte first-draft prompt budget after CI rejected an overlong draft.
- Exact release target `5934f4ecce271d00b2229e04bea4108e5c782bc4` passed main-branch PHPUnit and PHPStan on PHP 8.3, 8.4, and 8.5. PR #80 also passed the governed installed `agent-loop` context-explain dogfood. CodeRabbit was rate-limited for #80, so no external-review claim is made.
## [0.13.2] - 2026-08-16

### Fixed

- Deduplicate byte-identical navigation source references in compiled `system.md` while preserving first-seen order. The regression was independently reproduced by `voku/httpful#34` and `voku/phonetic-algorithms#6`.

### CI

- Stage the Recall candidate outside the nested consumer checkout before installed `agent-loop` dogfood, so the candidate under test cannot be confused with consumer-local state.

### Validation

- PR #70 passed PHPUnit and PHPStan on PHP 8.3, 8.4, and 8.5 plus the governed installed `agent-loop` context-explain dogfood. CodeRabbit reported no actionable review findings.

## [0.13.1] - 2026-08-16

### Fixed

- `regression-hunt` now treats `minimum_findings` as a bounded probe budget
  instead of a required defect count. Completed evidence-backed probes may
  return `CLEAN`, missing material evidence may return `BLOCKED`, and the
  recipe explicitly forbids manufacturing defects to satisfy the numeric floor.

### Validation

- PR #74 passed the package CI matrix and pins the CLEAN/BLOCKED and
  anti-defect-quota contract in `RegressionHuntPromptContractTest`.

## [0.13.0] - 2026-08-15

### Changed

- **Breaking:** blind-spot review reports may carry the exact Contract revision
  and implementation snapshot they reviewed, so governed consumers can reject
  a review after relevant implementation content changes without inventing a
  second review-evidence format.
- `review blindspots` accepts paired `--contract-revision` and
  `--implementation-snapshot sha256:<digest>` options. Standalone unbound review
  remains supported; repository snapshot semantics stay with the orchestrator.

## [0.12.4] - 2026-08-14

### Changed

- Allow `voku/agent-map` `^0.8.0` in addition to the existing 0.5, 0.6, and
  0.7 lines. This is a compatibility-only release: Recall providers, facts,
  bundle digests, prompt rendering, and outcome semantics are unchanged.

### Validation

- The package's normal Composer install and PHPUnit/PHPStan matrix must resolve
  against the published `agent-map 0.8.0` line before this compatibility release
  is tagged; no path repository or development-branch alias is used.

## [0.12.3] - 2026-08-14

### Changed

- The opt-in `prompt guidance-gaps` diagnostic now classifies each material
  authority failure as `AUTHORITY_MISSING`, `AUTHORITY_NOT_SURFACED`,
  `AUTHORITY_STALE`, `AUTHORITY_CONFLICTING`, or `AUTHORITY_INCOMPLETE`.
- `AUTHORITY_NOT_SURFACED` is evidence-bound: agents may use it only when an
  applicable authority is proven to exist but was absent from usable context.
  Its remediation points at manifest, scope, retrieval, installation, or
  routing of that existing authority instead of manufacturing replacement docs.

### Validation

- This distinction came from real `agent-loop#113` self-shape dogfood: the
  self-shaping lifecycle document already existed, but the consuming project's
  Recall document manifest did not register it. Registering the existing
  authority changed the real governed Recall bundle without rewriting the doc.
- PR #60 passed PHPUnit and PHPStan on PHP 8.3, 8.4, and 8.5 plus the governed
  `agent-loop` consumer, AccessLint and CodeRabbit. The exact merged commit
  passed main-branch PHP/PHPStan CI before this release candidate was prepared.

## [0.12.2] - 2026-08-14

### Added

- Added the explicit `prompt guidance-gaps` L2 diagnostic for spec-driven,
  human-in-the-loop implementation sessions. The generated project-specific
  prompt keeps a running `implementation-notes.html` journal that separates
  design decisions, deviations, tradeoffs and open questions from actual
  guidance gaps where the expected spec, docs, skill, workflow, tool contract,
  code or tests did not provide usable authority.
- Material ambiguity that would change approved goals, acceptance criteria,
  scope/non-goals, public contracts, security/safety boundaries or destructive
  behavior now has an explicit `HUMAN_DECISION_REQUIRED` / `BLOCKED` boundary
  instead of inviting the coding agent to guess.

### Changed

- The journal is task-local working evidence and is not committed unless the
  approved task or harness explicitly requires it. The technique remains opt-in:
  it does not add a workflow stage, mutate docs or skills, manufacture backlog,
  or promote notes to durable Learning automatically.

### Validation

- Dogfooding the new technique against its own implementation exposed two real
  guidance gaps before release: the journal lifetime was initially unspecified,
  then the builder, documentation and installed skill disagreed about that rule
  and the opt-in boundary. Regressions now bind those agent-facing surfaces.
- PR #57 passed PHPUnit and PHPStan on PHP 8.3, 8.4 and 8.5 plus the governed
  agent-loop consumer dogfood, AccessLint and CodeRabbit; the exact merged commit
  passed main-branch CI before this release candidate was prepared.

## [0.12.1] - 2026-08-14

### Changed

- The canonical `agent-recall-consumer` skill now teaches the released 0.12
  outcome-honesty contract: unedited `unknown` rows are placeholders, explicit
  `unknown` requires a reason, and a caller without evidence must declare
  `guidance_outcomes_withheld_reason` rather than fabricating `not_used` or `
  irrelevant`. Selection events retain `outcome_withheld_reason`.

### Validation

- The bundled-skill regression binds each serialized field to its runtime owner
  and pins the honesty rules; PHP 8.3/8.4/8.5 CI and the governed agent-loop
  consumer dogfood are green.

## [0.12.0] - 2026-08-14

### Changed

- **Breaking:** `log-outcome` no longer accepts an unedited `recall-log.draft.json` as guidance feedback. `compile` pre-fills every selected row with `outcome: unknown` and no comment for a session to complete afterwards; logging that verbatim meant the component that selected the guidance also graded it. An `unknown` outcome now requires a comment saying why the guidance could not be judged.
- Guidance outcomes carry the coherence rules operating-prompt outcomes already enforced: `helpful`, `irrelevant` and `harmful` require a justifying comment, and `helpful` and `harmful` cannot be recorded with `applied: false`.
- A selected guidance may be left unjudged when the draft states `guidance_outcomes_withheld_reason`. Selection is a fact about the compiler and usefulness is a fact about the session; a caller with no evidence was previously forced to invent a bucket, and both `not_used` and `irrelevant` push a rule towards retirement in `agent-learning`'s staleness policies. Silent omission is still refused, so an accidental drop does not look like a deliberate one.

### Added

- Recall selection events record `outcome_withheld_reason` for the selections a declared withholding explains, so a downstream gate can distinguish a declared absence from a dropped one after the draft is pruned. The field is additive and absent on existing records.

### Validation

- PHPUnit 170 tests / 978 assertions and PHPStan clean on PHP 8.3, 8.4 and 8.5, plus the governed `agent-loop` context-explain dogfood, before merging PR #50.
- Exercised end to end through a governed `agent-loop` run, which is where the consuming `workflow close` gate was found to demand a judgement per selection and had to learn to accept a declared withholding.

## [0.11.6] - 2026-08-14

### Changed

- Align the canonical `agent-recall-consumer` skill with the live Recall CLI: compact `.agent-loop` defaults, current compile/outcome/review/reflection commands, and the `agent-loop` project-layout boundary are now documented from the owning package.
- Retired project-specific Learning/Recall paths are no longer taught by the shipped skill.

### Validation

- The bundled-skill regression now checks its documented top-level commands against the real `Cli` dispatch table and rejects retired roots.
- PR #48 passed PHPUnit and PHPStan on PHP 8.3, 8.4, and 8.5 plus the governed `agent-loop` context-explain dogfood before merge.
## [0.11.5] - 2026-08-14

### Changed

- Recall-specific coding instructions and reusable operating-prompt assets now
  live with `agent-recall-compiler`: the first-party catalog ships beside
  `skills/agent-recall-consumer/SKILL.md` instead of requiring a separately
  versioned generic skill repository. Callers still select every recipe and
  provide its arguments explicitly; bundling the catalog adds no hidden prompt
  selection or defaults.
- `docs/operating-prompts.md` now makes the ownership boundary explicit:
  tool-neutral engineering principles may stay with their generic owner, while
  Recall commands, review primitives, manifest schema, and Recall-consumed
  first-party recipe assets are reviewed, tested, and released with this tool.

### Validation

- Added `BundledOperatingPromptCatalogTest`, which compiles the shipped
  `adversarial-review` recipe through the real CLI and proves the falsification
  contract still permits `CLEAN` after evidence-backed probes find no defect.
- PR #44 passed the repository CI matrix before merge; the 0.11.5 release
  candidate reruns the same package gates with the ownership documentation.

## [0.11.4] - 2026-08-14

### Added

- Added a context-light `review first-draft` primitive for manual or automated
  falsification-oriented review without requiring task/run state. The library and
  CLI surface deliberately allows `CLEAN` only after concrete attempts to break
  the implementation find no evidence-backed defect, and rejects unexpected CLI
  arguments instead of silently ignoring them.
- Artifact-backed `review code <task-id>` prompts now inherit the same first-draft
  falsification lens while keeping their existing project evidence and dominant
  installed review-lens routing.

### Changed

- L2 operational prompt construction now preserves approved acceptance criteria,
  non-goals, and scope explicitly; selected context never grants edit permission.
- Missing required verification remains `UNKNOWN` or `BLOCKED`. Model confidence,
  prior rationale, reviewer consensus, prompt construction, and unexecuted commands
  are not verification, and changing an approved contract requires a separate
  approved re-plan rather than weakening requirements inside the generated L1.

### Validation

- PHPUnit and PHPStan passed on PHP 8.3, 8.4, and 8.5 on the exact feature head.
- The governed `agent-loop` context-explain dogfood passed with the candidate, and
  external review found and closed the unapproved contract-change escape hatch
  before merge.

## [0.11.3] - 2026-08-13

### Fixed

- Compile-time `TaskBrief` augmentation now preserves the complete governed task
  semantics when CLI targets or inline operating prompts are added. In particular,
  the governed Run binding and approved acceptance criteria no longer disappear
  while the requested target/prompt collection is extended.

### Validation

- Added public `compile` CLI regressions for both `--target` augmentation and
  inline operating-prompt augmentation from a governed Contract, asserting the
  canonical task-context fact retains exact acceptance criteria and Run lineage.
- PHPUnit and PHPStan passed on PHP 8.3, 8.4, and 8.5, together with the governed
  agent-loop context-explain dogfood, on the exact fix candidate before merge.

## [0.11.2] - 2026-08-13

### Added

- Added approved task `acceptance_criteria` as an optional governed task input.
  Criteria are carried through direct and governed Contract parsing, canonical
  task-context facts, effective task scope, and rendered `system.md` briefings.
- Acceptance criteria are rendered explicitly as required outcomes from the
  approved task Contract, **not** as evidence that those outcomes are satisfied.
  Missing criteria remain backward compatible as an empty list.

### Validation

- Added focused regressions for direct and governed inputs, malformed criteria,
  task-context facts, briefing rendering, and effective-scope preservation.
- PHP 8.3, 8.4, and 8.5 CI plus the governed `agent-loop` dogfood passed on the
  exact release candidate before merge.

## [0.11.1] - 2026-08-13

### Added

- Added context-light future-work reflection prompts through
  `prompt future-work --scope project|task`. Project scope asks for one
  highest-leverage future investment without manufacturing backlog work; task
  scope asks what additional depth may have been missed and emits
  `RETURN_TO_REVIEW` when deeper scrutiny reveals that the task was not actually
  complete.
- Added deterministic library support via `FutureWorkPromptBuilder` and
  `FutureWorkScope`. Reflection deliberately does not inject Recall artifacts or
  reuse the operational L2 `Goal / Context / Constraints / Verification / Done
  When` execution-contract shape.

### Validation

- Added focused PHPUnit coverage for both scopes, context-light rendering,
  invalid-scope failure, and the public CLI path. The release candidate passed
  the repository PHPUnit/PHPStan CI matrix before merge.

## [0.11.0] - 2026-08-12

### Added

- **Breaking:** governed Recall input now requires a non-empty `run_id` and the
  exact Contract revision, source reference and SHA-256 it was compiled for.
  `GovernedRunBinding` carries that lineage into the compiled briefing, so a
  bundle can be tied to the one Run and Contract revision it was built for
  instead of being attributed by filename and timestamp.

  Consumers that passed an ungoverned task brief are unaffected; a brief that
  declares itself governed must now prove which Run it belongs to rather than
  leaving the binding implicit.

## [0.10.2] - 2026-08-11

### Changed

- Allow `voku/agent-map` `^0.7.0` in addition to the existing 0.5 and 0.6 lines.
  This is a compatibility-only release: recall semantics, provider contracts, facts,
  bundle digests, and rendered prompts are unchanged.

### Validation

- Release remains gated on PHPUnit and PHPStan across PHP 8.3, 8.4, and 8.5.
- The package's normal Composer install resolves against the published `agent-map 0.7.0`
  line, proving the new constraint rather than testing an unreleased path dependency.

## [0.10.0] - 2026-08-09

### Added

- Added versioned operating-prompt manifests and typed prompt requests. Recipes
  explicitly declare `level: 1|2`; selected prompt IDs, arguments, rendered
  content, source references, and template digests are carried in replayable
  recall facts and bundle evidence.
- L2 recipes now compile into an explicit project-specific L1 construction
  contract with exactly five ordered sections: `Goal`, `Context`, `Constraints`,
  `Verification`, and `Done When`. `Verification` defines how reality is measured;
  `Done When` defines which observed result permits the task to stop.
- Added bounded deterministic project-capability discovery from supported
  repository evidence: PHP/Composer metadata, exact Composer scripts, known test,
  static-analysis, mutation and formatting tool packages/configuration, plus CI
  workflow anchors. Tool presence never invents an invocation command; unresolved
  commands remain `UNKNOWN`.
- Added per-recipe outcome evidence in
  `history/operating-prompt-outcomes.jsonl`. Selected recipes can record
  `helpful`, `irrelevant`, `harmful`, `not_used`, or `unknown` outcomes with
  argument digest, application state, evidence, actor, task, compilation, commit,
  and time. Future recall facts expose aggregate prior outcome counts without
  automatically mutating recipe policy.
- Added `operating_prompt_outcomes` rows to the outcome draft so recipe use can be
  evaluated separately from normal guidance use.

### Changed

- Generated code-review prompts route through one dominant installed engineering
  review lens with at most one evidence-backed required handoff instead of
  embedding a generic review ritual in recall.
- Repository `MEMORY.md` and other project-root evidence resolve through the
  configured recall project root, with boundary checks that prevent path escape.
- Canonical guidance handoff now prefers the exact physical canonical source when
  an applied proposal has transferred authority there, avoiding duplicate active
  proposal wording in the same compile.
- L2 construction preserves hard numeric floors and stop conditions, prefers
  exact files/symbols/callers/tests/commands from recall, removes hedge language,
  never invents repository policy, and stops after L1 construction rather than
  implementing during the meta-prompt pass.

### Fixed

- Prompt arguments are restricted to deterministic `bool|int|string` values;
  float formatting cannot silently change replay identity across runtimes.
- Literal `{{...}}` text inside supplied argument values is preserved instead of
  being mistaken for an unresolved manifest placeholder.
- Empty prompt selections do not change legacy task-context or bundle shapes and
  therefore do not cause digest drift for tasks that do not use operating prompts.
- Project-capability facts are omitted when no supported evidence exists rather
  than adding an empty provider that changes otherwise identical compilations.

### Documentation

- `docs/operating-prompts.md` defines the L2 -> project-specific L1 flow, exact
  five-section contract, manifest schema, project-capability evidence, recipe
  outcome history, and the boundary that reusable prompt semantics belong in the
  owning catalog while project facts stay in recall.

## [0.9.2] - 2026-08-06

### Fixed

- The binary resolved its autoloader by preferring the package's own `vendor/`
  directory. When one is present next to an installed copy - a path repository, a
  mirrored checkout, a stale local install - that autoloader wins and silently
  loads *its* dependencies instead of the project's. Found by a release-set smoke
  test that reported `Undefined property Session::$ephemeral` against an
  installed version that plainly had it. The outer autoloader is now tried first.

## [0.9.1] - 2026-08-05

### Changed

- Documented the `--document-manifest` format in the README: field meanings,
  `max_chars` bounds and truncation marking, and the three selection paths
  (path-scope overlap, tag overlap, project-wide). The project-wide form -
  `scope` empty, `["/"]`, or `["*"]` - was supported but undocumented, so
  environment-level guidance that has no path scope by nature had no obvious way
  into a briefing.

## [0.9.0] - 2026-08-05

### Added

- `compile --map-search-index PATH` (plus `--map-search-limit N`, default 8) turns
  agent-map 0.4.0's derived hybrid-search index into ranked candidates for a task
  that has a description but no exact `--target` yet. The candidates travel as a
  `navigation_candidates` fact (`map.search.candidates`) and render in `system.md`
  under *Candidate Navigation (ranked, unverified)*.
- Every reason the search cannot produce candidates is emitted as a
  `map.search.status` fact - `missing`, `stale`, `unavailable`, `skipped` - and
  rendered in the briefing. An absent section would be indistinguishable from
  "the search found nothing", which is a different answer.

### Changed

- Candidates are deliberately weaker than the existing facts and are labelled as
  such: they are ranked over a derived index, not resolved through the canonical
  map. They never widen the effective task scope and therefore never select
  path-scoped guidance, and the briefing marks them **INFERRED**.
- A search index whose `map_snapshot` does not match the map's analysis
  fingerprint is refused rather than used, naming both snapshots.
- The provider contract version stays `2.0` when no search index is configured,
  so a compilation that does not use the feature keeps its previous bundle digest.

## [0.8.1] - 2026-08-05

### Changed

- Requires `voku/agent-map` `^0.4.0`. The compiler keeps using the same
  `Index` and `Context` API, but the constraint is what lets a consumer install
  the 0.4.x line at all - the derived hybrid-search index
  (`agent-map search-index`, `.agent-map/search.sqlite`) and the parallel chunk
  extraction it brings are unreachable while any package in the tree still pins
  `^0.3.0`.

## [0.8.0] - 2026-08-05

### Added

- Deterministic verification plans. When a compilation resolves a map target,
  `compile` now emits two new artifacts next to the existing recall output:
  - `verification-plan.json` - the public contract: knowledge probes with their
    question, answer format and evidence ids, the evidence checklist, the
    objective gates and which of them are required, the required evidence
    types, the map digest and analysis fingerprint the plan was derived from,
    and the omitted probe candidates with the reason each was rejected.
  - `verification-key.json` - the verifier-owned answer key: canonical probe
    answers bound to `plan_sha256`, `target` and `map_digest`.
  The key is deliberately not referenced from `system.md`; the prompt receives
  only the questions.
- `system.md` gains a "Repository-Knowledge Verification" section listing the
  probes, and `validation-plan.md` gains a "Declared Verification Contract"
  section listing the checklist, the objective gates, and the fixed scoring
  rule a consumer must apply (`objective_gate != passed -> gated_evidence_score
  = 0`).
- `meta.json` gains `verification_plan_sha256`, `verification_key_sha256` and
  `verification_generator`, and both artifacts are included in `output_hashes`,
  so a stale key cannot survive a map change unnoticed.

### Changed

- A compilation without an eligible map target removes any
  `verification-plan.json` / `verification-key.json` left over from an earlier
  run instead of leaving stale artifacts in the output directory.

## [0.7.2] - 2026-08-04

### Changed

- Requires `voku/agent-map` `^0.3.0`. That release moves each top-level index
  section onto its own line (still ordinary JSON, and `IndexReader` reads both
  layouts), adds `refresh`/`--merge` for incremental index updates, and stops
  the symbol extractor from executing host code while parsing. Recall only
  reads indexes, so nothing in this package changed behaviourally.

## [0.7.1] - 2026-08-03

### Added

- Added repeatable `--edit-focus` literals for target-aware compilation. They
  instruct `agent-map` to render bounded primary-source windows around local
  matches, retaining the full target if none match.
- Requires `voku/agent-map` 0.2.1 or newer for the focus-aware context policy.

## [0.7.0] - 2026-08-03

### Added

- Added repeatable exact `Class::method` task targets through task briefs and
  inline `--target`, backed by `voku/agent-map` 0.2 JSON or TOON indexes.
- Added deterministic rendering of primary methods, contracts, direct callers,
  tests, dependencies, type definitions, blind spots, omissions, exact source
  ranges, and source hashes into the compiled briefing.
- Added explicit map-derived effective scope so path-scoped guidance and
  project documents can match primary/contract/caller/test files while
  dependency-only context does not silently become an intended edit.

### Changed

- `MapRecallProvider` now delegates decoding, SHA-256 freshness checks, target
  resolution, relation traversal, and source materialization to `agent-map`
  instead of parsing the old JSON/SHA-1 schema itself.
- Validation-plan filtering uses the effective task scope; canonical bundles and
  selection reports retain both the original task scope and its derivation.

## [0.6.9] - 2026-08-02

### Fixed

- Rejected duplicate proposals with the same non-empty `pattern_key` as selected
  active guidance no longer block recall compilation merely because they share a
  target. They remain selected as historical warnings; only a rejected *different*
  pattern targeting the same guidance surface is a contradiction.

## [0.6.8] - 2026-08-02

### Added

- Approved work-brief behavior anchors are parsed, carried into task-context
  facts, and rendered in L2 prompts so agents retain the concrete behavior
  that must remain unchanged.
- L2 prompts now require material conclusions to distinguish verified,
  inferred, assumed, blocked, and contradicted claims. Peer feedback remains
  untrusted until corroborated by repository, history, tests, or safe runtime
  evidence.

## [0.6.7] - 2026-07-28

### Fixed

- Accept active `phpcs` constraint manifests, validate either `phpcs` or
  `php_codesniffer` commands, and label the generated validation-plan section
  as `PHPCS`.

## [0.6.6] - 2026-07-23

### Added

- Added an optional `tags` relevance axis, orthogonal to path `scope`. Task
  briefs, guidance/constraint/rejection/retirement records, and scoped
  document manifest entries may declare `tags`; a fact is selected when its
  path scope overlaps the task's files **or** it shares at least one tag with
  the task. This lets a project register cross-cutting knowledge (e.g. an
  LDAP learning) by domain/system/capability instead of directory prefix, so
  selection works the same way regardless of how a project's codebase is
  laid out. Purely additive: briefs and manifests without `tags` behave
  exactly as before.
- Added `SelectionReason::TAG_OVERLAP` to distinguish a tag-only match from a
  path `scope_overlap` or `global` match in `selection-report.json`.
- Added inline `--tag LABEL` (repeatable) to `compile` for ad hoc task input.

## [0.6.5] - 2026-07-22

### Added

- Added internal `RecallProvider` contracts and a canonical, replayable
  `recall.bundle.json` snapshot. Providers now contribute source digests and
  structured facts for task context, repository memory, approved learning and
  hard constraints, optional map indices, typed Kanban projections, and
  explicitly registered project Skills/ADRs.
- Added `facts.json`, `selection-report.json`, and
  `compilation-receipt.json`. The first two are deterministic, hash-covered
  consumer artifacts; the receipt is operational timestamp metadata and is
  deliberately outside the replay identity.
- Added `--map-root`, `--kanban-context`, and repeatable
  `--document-manifest` compile options. Project documents are selected only
  by explicit scope/prefix rules and fixed excerpt limits.

### Changed

- Approved `agent-session` work briefs (`task_id`, `goal`, `scope`,
  `non_goals`, validation, status, revision) are first-class task inputs.
  Rendered L2 prompts are deterministic views of the canonical bundle; the
  compiler never executes them or calls a model.
- Generic fact conflicts resolve only through explicit priority and documented
  authority precedence. Equal-precedence facts with different payloads block
  compilation instead of silently choosing one.
- Validation plans retain the approved work-brief commands and explicitly
  separate legacy constraint commands that name task-external PHP files.

### Fixed

- A Docker-built `agent-map` index can now be verified against an explicitly
  supplied host root. Missing or stale task files are emitted as explicit
  navigation-status facts rather than being silently rebuilt or trusted.

## [0.6.4] - 2026-07-20

### Added

- Contradiction detection now also covers retired proposals, not just rejected ones. `RecallRepository::loadRetiredProposals()` returns full `RecallRetirement` records (target, reason, scope, action) instead of bare IDs, and `RecallDecisionEngine::decide()` blocks compilation when newly selected guidance targets a rule that was retired for cause in the same task scope, surfacing the original retirement reason. `loadRetiredProposalIds()` is kept for callers that only need the ID list.

## [0.6.3] - 2026-07-20

### Fixed

- Only treat a rejected proposal as contradictory when its scope also matches the current task; unrelated rejected proposals may share broad targets such as `MEMORY.md`.

## [0.6.2] - 2026-07-16

### Fixed

- `review blindspots`/`review code` now write their report/prompt files under a `reviews/` subfolder of the same `--output-dir` they read compiled recall inputs from, instead of a hardcoded, workspace-root-relative `.agent-recall/reviews/` that ignored `--output-dir` entirely. A project that points `--output-dir` (or a downstream tool's recall-root config) somewhere other than `.agent-recall/current` now gets one consistent output tree for compile+review instead of review output always landing at the same fixed path regardless of configuration. The default output dir (`.agent-recall/current` when `--output-dir` is omitted) now produces reports under `.agent-recall/current/reviews/` rather than `.agent-recall/reviews/`.

## [0.6.1] - 2026-07-14

### Fixed

- Recall compilation no longer turns a historical `irrelevant` outcome into a warning for a different task. The outcome remains in the immutable history and in projected usage statistics; only prior `harmful` guidance is surfaced as a current-task warning.
- `recall-log.draft.json` and `feedback-assessment.draft.json` are no longer recorded in a compiled `meta.json`'s `output_hashes`. Both files are designed to be hand-edited after compile (`guidance_outcomes`, review verdicts), so including them in that tamper-evidence hash set made every correctly-completed task permanently fail a downstream verifier's staleness check.

## [0.6.0] - 2026-06-29

### Added

- Added a deterministic `review` CLI workflow with `blindspots` and `code` subcommands. The workflow writes audit-ready Markdown/JSON review reports plus L2 blind-spot and code-review prompts under `.agent-recall/reviews/` without invoking an LLM.
- Added `docs/agent-loop-review-follow-up-prompt.md` to carry the dogfooded review workflow and safety corrections into `voku/agent-loop`.
- Added command-level PHPUnit coverage for option parsing and review workflow coverage for task-id validation, report contents, CLI dispatch, malformed meta handling, session matching, and generated prompt formatting.

### Changed

- Refactored the monolithic CLI implementation into command classes for `compile` and `log-outcome`, plus shared parsed-option value objects, so existing commands use the same command-oriented architecture as the new review workflow.

### Fixed

- Compile artifact writes now fail fast when `file_put_contents()` fails instead of printing success with missing or partial output.
- Long CLI options that require values now reject bare `--name` tokens instead of silently treating them as empty strings.
- Review artifact collection now honors `--root`, rejects traversal in output paths, bounds recursive session reads, and avoids pulling unrelated session notes through substring task-id matches.


## [0.5.2] - 2026-06-23

### Fixed

- Retiring a `voku/agent-learning` proposal (0.7.0 `ProposalStatus::RETIRED`) removed it from
  `loadActiveGuidance()` as intended, but `RecallDecisionEngine::decide()`'s "unknown rule ID" check
  builds its known-ID set only from active guidance, constraints, and rejections. A historical
  `outcomes.jsonl` event recorded while the proposal was still `applied` legitimately still
  references its ID, so every later `recall compile` for any task BLOCKED with `Conflict: outcome
  references unknown rule ID '<id>'` the moment that proposal was retired, even though nothing about
  the requested task was wrong. Found by dogfooding against a downstream repository immediately
  after retiring a proposal there for the first time.
- Added `RecallRepository::loadRetiredProposalIds()` (reads `proposals/retired/*.json`, IDs only) and
  a new `decide(..., array $retiredProposalIds = [])` parameter so retired IDs stay known to the
  conflict check without ever being selectable as guidance. `Cli.php`'s `compile` command now loads
  and passes them through. Default value keeps the signature change backward compatible for direct
  `RecallDecisionEngine::decide()` callers that omit the new argument.

## [0.5.1] - 2026-06-23

### Added

- Added `RecallRepository::loadRetiredProposalIds()` (reads `proposals/retired/*.json`, IDs only) and
  a new `decide(..., array $retiredProposalIds = [])` parameter so retired IDs stay known to the
  conflict check without ever being selectable as guidance. `Cli.php`'s `compile` command now loads
  and passes them through. Default value keeps the signature change backward compatible for direct
  `RecallDecisionEngine::decide()` callers that omit the new argument.

## [0.5.0] - 2026-06-20

### Added

- feat: add untrusted peer feedback handling and compilation conflict resolution

## [0.4.1] - 2026-06-19

### Fixed

- `OutcomeLogger::log()` could throw a spurious `type mismatch` error for any
  `log-outcome` draft that evaluated a legacy `target_type: "file"` guidance
  entry (e.g. a MEMORY.md-targeting proposal), even when that entry was not
  selected. `RecallDecisionEngine` projected `"file"` onto `GuidanceType::MEMORY`
  at compile time, but `OutcomeLogger::knownGuidanceTypesById()` re-derived the
  type independently and fell back to `GuidanceType::SKILL`, disagreeing with the
  compiled draft.
- Centralized guidance-type derivation in `GuidanceType::fromTargetType()` so
  `RecallDecisionEngine`, `OutcomeLogger`, and `RecallPromptBuilder` can no
  longer drift apart on this mapping.

## [0.4.0] - 2026-06-19

### Changed

- Refactor recall compiler internals
- Fix duplicate event id sequencing
- Tighten inline task resolver types

## [0.3.2] - 2026-06-18

### Changed

- improve suffix validation (without 'ext-ctype')
- simplify regex in secret assignment detection

## [0.3.1] - 2026-06-18

### Changed

- fix: handle mkdir failure when creating output directory

## [0.3.0] - 2026-06-18

### Added

- Add stable compilation IDs to compile output, with optional `--compilation-id` support and generated IDs when omitted.
- Add evaluated-guidance tracking with typed guidance types, selection reasons, and exclusion reasons.
- Add immutable recall-selection and per-guidance outcome event models.
- Add transactional event history appends to `history/recall-selections.jsonl` and `history/outcomes.jsonl` during governed `log-outcome` close-out.
- Add duplicate protection for event IDs and `compilation_id + guidance_id` pairs.
- Add redaction checks for generated event records.
- Add `meta.json` fields with schema version, compilation ID, task files, evaluated guidance, selection/exclusion reasons, selected constraint reasons, and output hashes.
- Add `recall-log.draft.json` editable guidance outcome rows and schema documentation.
- Add regression coverage for supplied/generated compilation IDs, evaluated-guidance ordering, event appends, duplicate retry safety, invalid outcome references, and redaction.

### Changed

- Extend legacy outcome-stat handling so new per-guidance outcome events and older aggregate outcome records can coexist.
- Treat legacy proposal `target_type=file` records as memory guidance when projecting evaluated guidance events.
- Generate `recall-log.draft.json` with empty usefulness buckets instead of pre-marking selected guidance as helpful.
- Require every selected rule in a logged outcome to be classified exactly once as `helpful`, `irrelevant`, or `harmful`.
- Reject outcome feedback for rules that were not selected for the session.
- Update consumer guidance to state that prompt selection is exposure only, not evidence of usefulness.

## [0.2.0] - 2026-06-18

### Added

- Add outcome statistics for selected guidance and constraints, separating `selected_count`, `helpful_count`, `irrelevant_count`, `harmful_count`, and `violation_detected_count`.
- Include outcome signal counts in generated `system.md` and `meta.json` outputs when prior outcome data exists.
- Add tests proving selection is tracked separately from usefulness.

### Changed

- Generate `recall-log.draft.json` with empty usefulness buckets instead of pre-marking selected guidance as helpful.
- Require every selected rule in a logged outcome to be classified exactly once as `helpful`, `irrelevant`, or `harmful`.
- Reject outcome feedback for rules that were not selected for the session.
- Update consumer guidance to state that prompt selection is exposure only, not evidence of usefulness.

## [0.1.1] - 2026-06-14

- Emit selected hard constraints directly in `system.md` with a concrete execution contract and required validation commands.
- Read `active_constraints_dir` from learning-root `config.json` when loading active hard-constraint manifests.
- Expand root auto-discovery to the same common learning-root directories supported by `voku/agent-learning`.

## [0.1.0] - 2026-06-14

### Added

- Add constraint manifest parsing for active hard constraints.
- Select active constraints deterministically by scope overlap and include global constraints for `*` or `/` scopes.
- Include selected constraint IDs, rule identifiers, validation commands, and source proposal provenance in compiler outputs.
- Support generated-rule outcome result types such as `violation_detected`, `false_positive`, `rule_suppressed`, and `rule_disabled`.

### Changed

- Clarify README behavior for compile-blocking conflicts, rejected-guidance contradictions, schema validation, invalid active rules, missing constraint validation commands, and invalid outcome references.
- Make `validation-plan.md` authoritative for selected constraints by listing required commands and rule identifiers.

## [0.0.2] - 2026-06-12

### Added

- Add strict compilation-blocking checks (RuntimeExceptions) for:
  - Selected active rules with status other than `approved` or `applied`.
  - Multiple active rules targeting the same codebase location (conflict checks).
  - Target contradictions matching any known rejected proposals in the repository history.
  - Rules of type `constraint` that do not define any validation commands.
  - Outcome records referencing unknown rule IDs.
- Add `schema_version` validation check (`"1.0"`) to task briefs, guidance files, and outcome logs.
- Add `selected` and `applied` rule fields in generated outcome logs to separate prompt selection from actual rule utilization.

### Changed

- Clarify README behavior for compile-blocking conflicts, rejected-guidance contradictions, schema validation, invalid active rules, missing constraint validation commands, and invalid outcome references.
- Make `validation-plan.md` authoritative for selected constraints by listing required commands and rule identifiers.

## [0.0.1] - 2026-06-12

### Added

- Initial release of L2 Meta-Prompt Compiler and Briefing Manager for coding agents.
- Deterministic scope matching for MEMORY.md and specific active skills/constraints.
- Rejection warnings to notify the agent of previously proposed and rejected designs.
- Outcome-driven warnings to flag rules marked as `HARMFUL` or `IRRELEVANT` in past sessions.
- Dynamic validation plan compiler that lists verification tests for loaded active rules.
- Draft outcome log generation to close the feedback loop.
