# Agent Recall Compiler (`voku/agent-recall-compiler`)

[![Build Status](https://github.com/voku/agent-recall-compiler/actions/workflows/ci.yml/badge.svg)](https://github.com/voku/agent-recall-compiler/actions)
[![Latest Stable Version](https://poser.pugx.org/voku/agent-recall-compiler/v/stable)](https://packagist.org/packages/voku/agent-recall-compiler)
[![Total Downloads](https://poser.pugx.org/voku/agent-recall-compiler/downloads)](https://packagist.org/packages/voku/agent-recall-compiler)
[![Monthly Downloads](https://poser.pugx.org/voku/agent-recall-compiler/d/monthly)](https://packagist.org/packages/voku/agent-recall-compiler)
[![License](https://poser.pugx.org/voku/agent-recall-compiler/license)](https://packagist.org/packages/voku/agent-recall-compiler)
[![PHP Version Require](https://poser.pugx.org/voku/agent-recall-compiler/require/php)](https://packagist.org/packages/voku/agent-recall-compiler)
[![GitHub Stars](https://img.shields.io/github/stars/voku/agent-recall-compiler?style=flat-square)](https://github.com/voku/agent-recall-compiler/stargazers)
[![GitHub Forks](https://img.shields.io/github/forks/voku/agent-recall-compiler?style=flat-square)](https://github.com/voku/agent-recall-compiler/network/members)

**Stop pasting "context" into your coding agent and hoping: compile the task plus bounded repository evidence into a replayable briefing, so the same input always gives the agent the same instructions.**

You get:

- **Replayable briefings.** Identical inputs produce an identical `recall.bundle.json`, `system.md` names that bundle's SHA-256, and `meta.json` records the SHA-256 of `system.md` and every other immutable artifact, so you can tell exactly which briefing was compiled (proving an agent actually received it needs host evidence).
- **No invented confidence.** Every briefing makes the agent label each material conclusion `VERIFIED`, `INFERRED`, `ASSUMED`, `BLOCKED` or `CONTRADICTED`; every exposed source carries provenance, and missing evidence stays `UNKNOWN`.
- **Fail closed, never filler.** Conflicting guidance or invalid constraints abort the compile instead of emitting a misleading briefing; with no learning root at all, Recall selects no guidance instead of inventing any.

> Part of [Agent Loop](https://github.com/voku/agent-loop) — a deterministic, local-first workflow for coding agents: approved Contracts, explicit next actions, evidence before "done". This package owns bounded task context (Recall) and operating-prompt recipes.

## Quickstart

Requires PHP `^8.3`.

```bash
composer require --dev voku/agent-recall-compiler
```

Compile a briefing from inside your repository. By default Recall reads the learning root at `.agent-loop/learning`, or the one that `paths.learning_root` in `.agent-loop/init.json` names, and writes to `.agent-loop/recall/<task-id>/`. An empty or missing learning root is valid.

```bash
vendor/bin/agent-recall-compiler compile \
  --task DEMO-1 \
  --description "Make the greeting configurable" \
  --file src/Greeter.php \
  --file tests/GreeterTest.php
```

```text
Briefing compiled successfully under: /path/to/project/.agent-loop/recall/DEMO-1/
- compilation ID: compilation.DEMO-1.<timestamp>.<suffix>
- system.md (selected guidance: 0, selected constraints: 0)
- no guidance was read: the learning root .agent-loop/learning does not exist
- system.reviewer.md (reviewer rendering of the same compilation)
- recall.bundle.json (canonical, replayable)
- facts.json and selection-report.json
- validation-plan.md
- recall-log.draft.json (nothing to log)
```

Hand `system.md` and `validation-plan.md` to the coding agent. `system.reviewer.md` is a shorter rendering of the same compilation for a reader that judges the finished change; see [Reviewer briefing](docs/cli-reference.md#reviewer-briefing). The builder briefing opens like this:

```markdown
# L2 Meta-Prompt Briefing for Task: DEMO-1
> Recall bundle SHA-256: d5984584eafd23ce6d98f9ae8efbb35f6e31857f1a7012ac327535169f7109da

## Evidence Discipline
Label every material conclusion honestly: **VERIFIED** (direct reproducible evidence), **INFERRED** ...
```

When guidance from the learning root or an operating prompt applies, `compile` ends with the command that records its outcome. Complete the generated draft before close-out and log it:

```bash
vendor/bin/agent-recall-compiler log-outcome \
  --root .agent-loop/learning \
  --draft .agent-loop/recall/DEMO-1/recall-log.draft.json \
  --by "<agent-or-human>" \
  --commit "<commit-or-working-tree>"
```

The draft starts with no outcome rows. Add a row only for selected guidance that actually changed, confirmed, or misled the work; unjudged selections are neutral and still recorded as selection events.

Next steps: for a learning root elsewhere, set `paths.learning_root` in `.agent-loop/init.json`, or pass the same `--root` (for example `--root infra/doc/agent-learning`) to `compile`, `log-outcome` and `review`, add `--target "App\\Service\\UserService::save" --map-index .agent-map/php-symbols.json` for exact agent-map context, or generate review artifacts with `review blindspots <task-id>` (it reads `.agent-loop/recall/<task-id>`, where `compile` writes by default; pass the same `--output-dir` to both for another place). Run `vendor/bin/agent-recall-compiler help` for every command and option.

## How it works

```text
task (inline, JSON, or a governed approved-Contract envelope)
  + bounded evidence: guidance, constraints, project documents, agent-map facts, prior outcomes
        ↓  deterministic selection, with WHAT / WHY / HOW / AUTHORITY / USE / STATE provenance
system.md + validation-plan.md + recall.bundle.json (hash-identified) + recall-log.draft.json
        ↓
your coding agent implements; verification, review and close-out stay with their owners
```

Recall compiles context and prompt recipes only: it does not execute edits, approve work, acknowledge review, or change durable guidance. The full model is in [Concepts](docs/concepts.md).

## Documentation

| I want to… | Read |
| --- | --- |
| Understand why Recall exists, the core contracts and what it does not own | [Concepts](docs/concepts.md) |
| See every artifact a compile writes and when it fails closed | [Concepts: generated artifacts](docs/concepts.md#generated-artifacts) |
| Look up compile, target/map, manifest, outcome, review and prompt commands | [CLI reference](docs/cli-reference.md) |
| Learn the rules behind bounded context, evidence states and authority | [Design principles](docs/design-principles.md) |
| Use L2/L1 operating-prompt recipes or run Recall under `agent-loop` | [Operating prompt recipes](docs/operating-prompts.md) |
| Pick the right prompt primitive (first-draft review, reflection, exploration) | [Prompt primitives](docs/prompt-primitives.md) |
| Re-ground a stale task before handing it to a fresh agent | [Discovery-first handoff](docs/discovery-production-handoff.md) |
| Understand provider boundaries, fact precedence and source digests | [Recall provider architecture](docs/recall-provider-architecture.md) · [Context Explain](docs/context-explain.md) |
| Record whether selected guidance helped | [Guidance event history](docs/guidance-events.md) · [LearningNote precedents](docs/learning-note-precedents.md) |
| Embed Recall from PHP or resolve shipped assets via `PackageResources` | [Embedding Recall](docs/embedding.md) · [Public PHP API](docs/public-api.md) |
| Tell dependency readiness apart from a defect under review | [Dependency readiness](docs/dependency-readiness.md) |
| Give my agent a ready-made skill | [`agent-recall-consumer`](resources/skills/agent-recall-consumer/SKILL.md) · [maintainer skill](resources/skills/agent-recall-compiler-maintainer/SKILL.md) |
| Browse all docs | [Documentation index](docs/README.md) |
| See what changed or upgrade | [CHANGELOG](CHANGELOG.md) · [UPGRADING](UPGRADING.md) |

## Part of the Agent Loop toolchain

Each package owns one concern and can be used on its own. [`voku/agent-loop`](https://github.com/voku/agent-loop) composes them into one governed workflow.

| Package | Owns |
| --- | --- |
| [agent-loop](https://github.com/voku/agent-loop) | Task Contracts, lifecycle, next actions, validation and review gates |
| [agent-kanban](https://github.com/voku/agent-kanban) | Git-native Markdown board and card semantics |
| [agent-session](https://github.com/voku/agent-session) | Per-task working memory, decisions and checkpoints |
| [agent-map](https://github.com/voku/agent-map) | Read-only repository symbol maps and typed edit plans |
| [agent-edit](https://github.com/voku/agent-edit) | Transactional, verified application of edit plans |
| [agent-graph](https://github.com/voku/agent-graph) | Deterministic SQLite graph index and runtime |
| **[agent-recall-compiler](https://github.com/voku/agent-recall-compiler)** | Bounded task context (Recall) and prompt recipes |
| [agent-learning](https://github.com/voku/agent-learning) | Reviewable findings, proposals and durable guidance |
| [agent-skills](https://github.com/voku/agent-skills) | Portable engineering skills for coding agents |
| [agent-ui](https://github.com/voku/agent-ui) | Local server-rendered control plane for humans |
| [agent-decision](https://github.com/voku/agent-decision) | Experimental bounded, advisory-only decision helper |
| [agent-dotfiles](https://github.com/voku/agent-dotfiles) | Shell dotfiles for non-interactive agent shells |

## Development

```bash
composer ci
```

`composer ci` runs strict Composer validation, PHPUnit, and PHPStan. Where to change what, and the focused commands, are in [docs/development.md](docs/development.md); contribution rules are in [CONTRIBUTING.md](CONTRIBUTING.md) and agent rules in [AGENTS.md](AGENTS.md).

## License

MIT. See [LICENSE](LICENSE).
