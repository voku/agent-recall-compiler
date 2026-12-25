# Operating prompt recipes

`agent-recall-compiler` can compile reusable prompt recipes together with task-specific recall context.

The important distinction is prompt level:

- **L2 recipe**: tells an agent how to build a project-specific L1 operational prompt from the current recall bundle.
- **L1 contract**: an already executable instruction that can be applied directly to the task.

Most reusable engineering advice belongs at L2. The reusable part is the method and quality bar; the concrete files, symbols, commands, architecture, risks, and invariants belong to the project context. Context is therefore resolved at compile time instead of hard-coded into a generic prompt library.

The caller selects prompt requests. The compiler validates and resolves the selected recipe, substitutes explicit parameters, records provenance, and renders the result beside the task-specific context in `system.md`. The manifest owns the reusable prompt semantics.

Recall ships its first-party tool-coupled recipe catalog beside the consumer skill at `resources/skills/agent-recall-consumer/operating-prompts.json`. Installed Composer consumers can reference `vendor/voku/agent-recall-compiler/resources/skills/agent-recall-consumer/operating-prompts.json`. Bundling that catalog does not make selection implicit: callers still select recipe IDs and supply every required argument explicitly.

## Presentation by purpose

Read `OperatingPromptRecipe::$presentation` for the selected purpose’s hint and
example. The catalog includes that pair once in the template before hashing
and substitution. Preview and compilation therefore share an identity. A
recipe with unspecified purpose keeps its original template and digest.

The example illustrates presentation only. The receiving tool’s output
contract takes precedence. Examples supply no task evidence or permission.
Hosts should render the preview as supplied and avoid appending the hint again.

## Optional bounded-choice candidate selection (since 0.26.0)

When a host already has a **source-verified, ordered set of recipe candidates**, it may use Recall's read-only PHP contract to construct a *selection prompt* and validate the model's response. This does not invoke an LLM or automatically select or execute a recipe.

```php
<?php

declare(strict_types=1);

use voku\AgentRecallCompiler\OperatingPromptCatalog;
use voku\AgentRecallCompiler\Selection\BoundedChoicePromptBuilder;
use voku\AgentRecallCompiler\Selection\BoundedChoiceValidator;

$recipe = OperatingPromptCatalog::bundled()->recipe('reproduce-before-fix');
$candidates = [[
    'id' => $recipe->id,
    'title' => $recipe->title,
    'description' => $recipe->description,
    'purpose' => $recipe->purpose,
]];

$prompt = (new BoundedChoicePromptBuilder())->build(
    'Reproduce the bug with a failing test before fixing it.',
    $candidates,
    enforceWorkflowApplicability: true, // opt-in experiment
);

// The host decides whether to call a model, and must handle model/CLI errors
// separately from an explicit none. This string is an illustrative response.
$untrustedModelOutput = '{"selected":"cand_0"}';

$selectedId = (new BoundedChoiceValidator())->validate(
    $untrustedModelOutput,
    [$recipe->id],
);

// $selectedId is 'reproduce-before-fix' here, or null for none/invalid input.
```

The task intent may have several lines. The builder then renders it in a code fence, so its text cannot add a candidate or an instruction to the prompt. A task of one line is rendered as it is.

**Authority boundary:** The input candidate list must be built from the canonical owner catalog, not from model-generated IDs. The builder rejects sparse lists, duplicate IDs, malformed fields, and invalid candidate identifiers. The validator accepts only one literal `selected` JSON key containing `none` or a canonical in-range `cand_N`; malformed/duplicate/escaped fields fail closed. `null` means **no verified selection**, not necessarily an explicit semantic abstention. Keep transport failures separate.

A selected ID is **context only**. It is neither a task approval nor authorization to modify files. Rendering or executing a selected recipe still requires the existing explicit `OperatingPromptRequest`, argument validation, and any applicable workflow-owner decisions. No production LLM adapter, implicit routing, or native memory service is bundled with this feature.

## The target shape

A project-specific L1 operational prompt should have exactly five parts:

```text
Goal         = measurable outcome / minimum floor
Context      = exact repository search anchors and known facts
Constraints  = invariants and scope boundaries
Verification = exact repository-supported measurement procedure
Done When    = observable result and stopping condition
```

`Verification` and `Done When` are deliberately separate. Verification answers **how reality is measured**. Done When answers **which observed result is sufficient to stop**.

An L2 recipe therefore does **not** say only "increase coverage" or "plan further ahead". It instructs the next agent to use current recall context to construct something like:

```text
Goal:
Increase coverage for src/Parser.php by at least 10 percentage points.

Context:
Use src/Parser.php, tests/ParserTest.php, the existing parser fixtures, and the repository's Infection configuration.
The exact coverage command is UNKNOWN; resolve it from repository scripts or CI before implementation.

Constraints:
Keep the public API unchanged. Do not weaken existing assertions. Do not add PHPStan ignores.

Verification:
Run `vendor/bin/phpunit tests/ParserTest.php`.
Run `vendor/bin/phpstan analyse -c phpstan.neon.dist`.
Run the repository-supported coverage command discovered from Context; do not invent one.
Run `vendor/bin/infection --threads=max` because that exact command was supplied by the selected recipe argument.

Done When:
The focused tests and PHPStan pass, measured coverage is at least 10 percentage points higher, and meaningful mutants are killed or explicitly reported as remaining risk.
```

That L1 prompt is intentionally project-specific. The reusable L2 recipe only defines how to derive it. A missing command remains `UNKNOWN`; descriptive phrases such as "run the project's tests" are not substitutes for executable Verification.

## Deterministic project capability evidence

When the configured or inferred project root contains supported repository evidence, recall adds a bounded `project.capabilities` fact. The provider does not crawl arbitrary source code or ask an LLM to guess the toolchain. It reads only supported project metadata such as:

- `composer.json`, including the PHP runtime constraint and exact Composer scripts;
- PHPUnit, Codeception, PHPStan, Infection, php-cs-fixer, and Rector configuration files when present;
- known development-tool package constraints from Composer;
- `.github/workflows/*.yml` and `*.yaml` file names as CI anchors.

Package presence proves that a tool exists; it does **not** prove an invocation command. Exact commands come from repository scripts, configured task validation, constraints, or other explicit project evidence. If the command cannot be resolved, the L2 prompt must keep it `UNKNOWN` and make discovery part of Context.

## Manifest schema

Every recipe explicitly declares whether it is L1 or L2:

```json
{
  "schema_version": "1.0",
  "prompts": [
    {
      "id": "plan-horizon",
      "level": 2,
      "template": "Create a project-specific planning prompt for the next {{horizon}}. Use the current repository architecture, task state, dependencies, validation capabilities, and unresolved unknowns from recall context."
    },
    {
      "id": "evidence-report",
      "level": 1,
      "template": "Do not claim success beyond observable evidence. Report exact verification commands, relevant results, skipped verification, and remaining risks."
    }
  ]
}
```

`level` is required and must be `1` or `2`. Placeholders use the exact `{{name}}` form. Every placeholder must receive one boolean, integer, or string argument. Unknown arguments, missing arguments, duplicate prompt IDs, unknown selected prompts, and malformed placeholder syntax fail compilation.

## L2 construction contract

When a selected recipe has `level: 2`, `system.md` receives an `L2 Operational Prompt Construction` section. It tells the consuming agent to synthesize a concrete L1 prompt with `Goal`, `Context`, `Constraints`, `Verification`, and `Done When`.

The L2 pass must:

- preserve numeric floors and explicit stopping conditions from the recipe;
- prefer exact repository facts over generic advice;
- use known files, symbols, callers, tests, project documents, task state, and constraints as context anchors;
- put exact repository-supported commands and probes in Verification;
- keep Verification separate from the acceptance result in Done When;
- avoid generic placeholders when recall already contains a concrete value;
- never invent repository commands, tools, APIs, or architectural rules;
- mark missing evidence as `UNKNOWN` or make evidence discovery part of the generated Context section;
- remove hedge language such as "maybe", "try to", "consider", and "if possible";
- stop after constructing the L1 prompt rather than implementing the task during the L2 pass.

`system.reviewer.md` lists the selected recipes without this contract, because a reviewer judges the finished change and constructs no prompt. It follows a recipe that describes a review, such as `adversarial-review`, and uses the floors of the others as criteria.

This is the point of putting the mechanism in recall rather than storing a pile of polished generic prompts: the reusable recipe stays small, while the generated L1 prompt gets shaped by the actual project.

## Completion reporting and host boundaries

When an L1 operating contract executes work, its final developer-facing report must stand on its own. It should identify the requested outcome, what actually changed, the verification and review evidence observed, unresolved risks or blockers, and the owner-backed next action. Previous chat updates or private model reasoning are not required reading, and a model's completion claim is never a substitute for repository or workflow evidence. Observed evidence keeps its source reference and stays separate from unverified claims; a failing, skipped or missing check is reported as such, and the report does not supply a motivation that no evidence records. Planning-only L2 construction does not claim execution.

Recall compiles task context and operating instructions. Model choice, reasoning effort, Responses API conversation-prefix handling, prompt caching, background processing, and transport settings belong to the invoking host/provider integration, not to Recall's generated L1/L2 content. Changing those settings does not grant new Contract/Run authority.

## Governed input

A governed Recall compile does not copy Session-private work-brief state. It receives a small envelope that binds one explicit `run_id` to one exact approved durable Contract revision and digest:

```json
{
  "schema_version": "1.0",
  "kind": "governed_recall_input",
  "run_id": "run:TEST-42:0123456789abcdef",
  "contract": {
    "path": "../../contracts/TEST-42/contract.json",
    "sha256": "sha256:0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef",
    "revision": 2
  }
}
```

The referenced Contract remains the durable task-policy owner. It contains the task goal/scope/validation policy and selected operating-prompt requests. The compiler resolves the reference relative to the envelope, verifies the SHA-256 digest, requires the Contract to be approved, and requires the exact revision to match before compiling governed Recall.

Changing only `run_id` changes lineage, not task semantics or prompt selection. A stale Contract digest/revision or a non-approved Contract fails closed.

The CLI option is still named `--task-brief` for compatibility with the standalone parser surface, but in a governed run it points to the governed Recall envelope rather than `.agent-session/work-brief.json`:

```bash
vendor/bin/agent-recall-compiler compile \
  --task-brief .agent-loop/runs/TEST-42/recall-input.json \
  --operating-prompt-manifest /path/to/operating-prompts.json
```

The path above uses the default `agent-loop` state root. A configured state root changes the location, not the envelope semantics.

## Through agent-loop

`voku/agent-loop` owns the governed orchestration around this compiler. The L2 flow is deliberately two-pass:

```text
PLAN -> APPROVE/PREPARE RUN -> CONTEXT -> CONTRACT -> IMPLEMENT
```

`workflow plan` records the prompt manifest source and selected recipe/arguments in the revisioned durable Task Contract. `workflow approve` approves the exact revision, prepares or resumes the governed Run, persists that Run's `recall-input.json`, and invokes Recall against the envelope. The agent then uses the L2 section plus current recall evidence to construct exactly one project-specific L1 document and persists it through the workflow contract gate:

```bash
vendor/bin/agent-loop workflow contract TEST-42 \
  --status ready \
  --from .agent-loop/tmp/TEST-42-l1.md \
  --by agent
```

For L2-selected tasks, `agent-loop` binds the persisted execution contract to the current Contract revision, recall bundle, prompt semantics, and content digest. Mutating edit runners remain blocked while that contract is `missing`, `stale`, `invalid`, `blocked`, or `rejected`. A re-plan or Recall change therefore cannot silently reuse an older L1.

The recall compiler itself still does not execute the generated prompt and does not own Contract, Run, or Session lifecycle state. Its job ends at deterministic context, recipe resolution, rendering, provenance, and outcome evidence.

## Standalone / ungoverned input

Standalone compilation remains available for independent exploration and tooling. It is intentionally **not** a governed Run merely because it accepts task fields:

```bash
vendor/bin/agent-recall-compiler compile \
  --task TEST-42 \
  --description "Raise the verification bar for the parser." \
  --file src/Parser.php \
  --file tests/ParserTest.php \
  --operating-prompt-manifest /path/to/operating-prompts.json \
  --operating-prompt '{"id":"coverage-mutation","arguments":{"minimum_percentage_points":10,"mutation_command":"vendor/bin/infection --threads=max"}}'
```

The selected request, recipe level, rendered content, source reference, template digest, and prior recipe outcome counts are included in recall facts and therefore in the canonical bundle digest.

## Recipe outcome evidence

Selection is not proof that a recipe helped. The recall outcome draft contains one `operating_prompt_outcomes` entry per selected recipe with the selected argument digest, `applied`, an outcome, evidence, and an optional comment.

Final `helpful`, `irrelevant`, or `harmful` classifications require concrete evidence. `helpful` and `harmful` additionally require `applied=true`. Finalized events are stored separately from normal guidance outcomes in:

```text
history/operating-prompt-outcomes.jsonl
```

Future compilations expose aggregate counts for the selected recipe. Those counts are evidence for later human review of the recipe catalog; they do not automatically rewrite, promote, weaken, or retire a recipe.

## Design boundaries

- No prompt selection by LLM or keyword heuristic.
- No hidden threshold defaults. The caller chooses measurable task policy.
- No project-specific paths or commands baked into reusable first-party recipes unless they are explicit parameters.
- No automatic assumption that an L2 recipe is executable task work. L2 constructs L1; L1 executes.
- No universal repository crawler; capability discovery is bounded and evidence-backed.
- No automatic recipe self-modification from outcome statistics.
- Tool-neutral engineering principles stay with their generic owner; Recall-specific commands, review primitives, manifest schema, and first-party recipe assets consumed by this compiler live with Recall so code and coding instructions are reviewed, tested, and released together. Consumers may install or reference those owned assets but must not maintain a second canonical copy.
- Changing a selected recipe, level, template, argument, relevant project capability evidence, or prior recipe outcome history changes replayable compilation evidence.
