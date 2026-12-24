# Upgrading

## The CLI refuses unknown options and arguments

`compile`, `log-outcome`, `prompt` and `review` now exit 1 for an option or argument they do not know, and for a second value of an option that takes one. `review` still accepts `--language` and `--tone` more than once and uses the first. Before, they ignored it and reported success. A script that fails after the upgrade passed something that never had an effect: remove it, or correct the name that the message suggests.

## Artifacts name project sources relative to the project root

`source_ref` and `source_path` in `facts.json` and `recall.bundle.json` hold a path relative to the project root for every source below it. Before, they repeated the absolute path that was passed to `compile`. Bundle hashes and map digests therefore change once for the same input. Code that opens such a path resolves it against the project root. With a learning root outside `.agent-loop/learning`, set `project_root` in its `config.json`; without it Recall does not know the project root and keeps absolute paths.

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
