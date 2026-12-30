# Upgrading

## One kind of outcome record, and one output directory per task

There is no fallback for either change.

- **Session summaries.** `log-outcome` accepted a draft without a `compilation_id` and wrote a session summary (`outcome.*`) into `history/outcomes.jsonl`. It now refuses such a draft; `compile` always writes one with a `compilation_id`. A history that still holds a summary stops `compile` with a message that names the migration: `vendor/bin/agent-learning migrate` (needs `voku/agent-learning` 0.28), or `vendor/bin/agent-loop setup migrate` in an Agent Loop project. The migration names guidance that a summary called harmful, because `compile` no longer warns about it.
- **`violation_detected`** is gone from the usage line of a briefing and from `outcome_stats`. Only session summaries could set it.
- **The shared output directory.** `.agent-recall/current` and `<recall root>/current` are no longer looked up. If a task was compiled there, run `compile` again; it writes to `.agent-loop/recall/<task-id>`. Or name the old directory with `--output-dir`, which takes any directory.
- **PHP API.** `RecallPromptBuilder::buildRecallLogDraft()` and `OutcomeDraftRenderer::render()` require the compilation id, and `CodeReviewPromptBuilder::build()` the output directory.

## A directory finds the notes inside it, and a briefing shows validated Findings

Both need `voku/agent-learning` 0.27.3 or newer. With an older version, a directory finds only the notes inside it that share a tag with the task or come from the same task, and there are no Findings. Without it, nothing here applies.

A task that names a directory now gets the LearningNotes on paths inside it. If the evidence file of such a note is missing, `compile` stops, as it already did for a task that names the file. `agent-learning-note status` lists these notes as `source_missing`, and `agent-learning-note review <note-id>` names the file. If the file only moved and is unchanged, `reanchor` the note to its new path. Otherwise publish new evidence for the note and then remove the old path with `drop-evidence`. Retire the note only when its lesson no longer applies.

A briefing can have the section `Validated Findings on These Paths`, and `facts.json` the kinds `learning_finding` and `learning_finding_status`. The provider snapshot also names `agent-learning-findings`, so the bundle hash of a project with a learning root changes once.

## A task without files gets the project-wide rules

This holds with every version of `voku/agent-learning` and without it. The bundle hash of such a task changes when the project has project-wide guidance or constraints, and its validation plan can require commands.

`compile` now also stops for the problems that already stop a task with files: two project-wide rules with one target, a rejected or retired project-wide proposal with the target of an applied one, a superseded project-wide constraint, or a rule whose validation script is missing. Correct the record that the message names.

## The CLI refuses unknown options and arguments

`compile`, `log-outcome`, `prompt` and `review` now exit 1 for an option or argument they do not know, and for a second value of an option that takes one. `review` still accepts `--language` and `--tone` more than once and uses the first. Before, they ignored it and reported success. A script that fails after the upgrade passed something that never had an effect: remove it, or correct the name that the message suggests.

`compile --task-brief PATH` also refuses `--description`, `--file` and `--tag`, which it ignored, and a `--task` that names another task than the brief. Put the values into the brief.

PHP code that creates `Command\OptionParser` itself now passes the command name and its options.

## Artifacts name project sources relative to the project root

`source_ref` and `source_path` in `facts.json` and `recall.bundle.json` hold a path relative to the project root for every source below it. Before, they repeated the path that was passed to `compile`. Bundle hashes and map digests therefore change once for the same input. Code that opens such a path resolves it against the project root. Facts of a document manifest are unchanged: their `source_ref` is relative to the manifest, and `canonical_source_ref` in the payload is relative to the project root.

The project root is the directory that has `.agent-loop/learning`, or whose `.agent-loop/init.json` names the learning root. This also holds for a learning root that is a link or lies outside the project. If several projects share one, the project is the one that `--root` names, or the one of the working directory. For a learning root that neither finds, set `project_root` in its `config.json`; without it Recall takes the learning root itself for the project root.

## `compile` finds a configured learning root

Without `--root`, `compile` reads the learning root of the working directory, or of the nearest directory above it that has one, as `log-outcome` always did. A directory has a learning root if its `.agent-loop/init.json` names one, or if `.agent-loop/learning` exists. Before, `compile` only looked at `<cwd>/.agent-loop/learning`. In a nested project without a learning root, it now reads the one of the outer project, together with the `MEMORY.md` and `composer.json` there. To prevent that, create `.agent-loop/learning` in the nested project or pass `--root`.

The search takes the nearest learning root whatever it holds. Before, `log-outcome` and `RecallRootResolver` skipped one without `findings/`, `proposals/`, `history/` or `templates/`, and one that `init.json` names but that does not exist. An `init.json` that is not valid JSON is now an error, also in the working directory when `--root` names a learning root elsewhere, because either project may use it. `compile` prints the learning root that it read, or says that it does not exist.

`--root` names a project if its `.agent-loop/init.json` names a learning root. Otherwise it names a learning root if the directory has `findings/` or `proposals/`, and a project if not. A project with a `history/` or `templates/` directory of its own no longer counts as a learning root.

## `review --root` names the project

On the command line, relative paths of `review blindspots` and `review code` start from the project that `--root` names, by its directory or by its learning root. Before, they started from the learning root. A path below the learning root is still used if it has compiled output and the project has none there. For a learning root that no project names, the output that `compile` wrote below the working directory is used.

## Packaged skills and prompt assets move to `resources/skills/`

Skills and operating-prompt catalogs shipped by this package have moved from the repository root `skills/` to `resources/skills/`:

```text
skills/ -> resources/skills/
```

Runtime code can use `PackageResources` (e.g. `PackageResources::skillsRoot()`, `PackageResources::consumerOperatingPrompts()`) or `BundledOperatingPromptManifest::consumer()` rather than hardcoding internal paths.

## Default recall state moves below `.agent-loop/`

This release changes the standalone defaults used by `agent-recall-compiler`.

The canonical repository-local paths are now:

```text
.agent-loop/learning/
.agent-loop/recall/<task-id>/
```

The common historical layout was:

```text
infra/doc/agent-learning/
recall/
```

Migrate existing state explicitly:

```text
infra/doc/agent-learning/ -> .agent-loop/learning/
recall/                    -> .agent-loop/recall/
```

Automatic learning-root discovery now considers only `.agent-loop/learning/`.
Historical or custom roots remain usable only when selected explicitly with
`--root`. `compile` writes to `.agent-loop/recall/<task-id>/` when
`--output-dir` is not supplied.

Explicit `--root` and `--output-dir` values remain authoritative. There is no
automatic copy, symlink, fallback, merge, or dual-write between historical and
new roots.
