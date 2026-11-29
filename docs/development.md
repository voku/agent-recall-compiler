# Development

How to work on `voku/agent-recall-compiler` itself. Contribution rules are in [CONTRIBUTING.md](../CONTRIBUTING.md); agent rules are in [AGENTS.md](../AGENTS.md).

## Where to work in this repository

Recall compiles bounded, explainable context from existing evidence. Use the owning implementation rather than treating generated briefing text as policy:

| Concern | Source of truth |
| --- | --- |
| Guidance selection and budgets | [`src/Selection/`](../src/Selection/) and [`src/RecallDecisionEngine.php`](../src/RecallDecisionEngine.php) |
| Context inputs and provenance | [`src/Context/`](../src/Context/) and [context explanation](context-explain.md) |
| Compilation and replay artifacts | [`src/Compilation/`](../src/Compilation/) and [`src/RecallCompiler.php`](../src/RecallCompiler.php) |
| Review presentations and identities | [`src/Review/`](../src/Review/) and [review presentation](review-presentation.md) |
| Operating prompt recipes | [`src/OperatingPromptCatalog.php`](../src/OperatingPromptCatalog.php) and [prompt docs](operating-prompts.md) |
| Tests and owner-level verification | [`tests/`](../tests/) and [`composer.json`](../composer.json) |

Selected guidance is context, not evidence that it helped; a review artifact hash is not acknowledgement or approval.

## Running checks

Repository-supported validation is defined in `composer.json`:

```bash
composer ci
```

Equivalent focused commands are:

```bash
composer validate --strict
composer test
composer phpstan
```

The CI script runs strict Composer validation, PHPUnit, and PHPStan.
