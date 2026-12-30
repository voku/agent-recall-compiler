# L2 code review prompt for ABC-123

## Presentation

Write the final review in language en. Translate explanatory headings and prose; preserve exact source text, identifiers, paths, citations, and required machine-readable status tokens.

## First-draft falsification lens

Treat the current implementation as a first draft, even if produced by you or paired with a confident rationale.

Review for falsification rather than confirmation. Try to prove concrete failures against requirements, acceptance criteria, constraints, non-goals, current source, tests, static analysis, and safe runtime evidence.

Acceptance criteria are required outcomes, not evidence they are satisfied. Prior reasoning, model confidence, reviewer consensus, prompt construction, and unexecuted commands are not verification.

Treat every LLM-produced statement as a candidate claim, not repository truth. Re-ground material claims against current authoritative artifacts or deterministic evidence before acting. A detailed patch is not evidence that the described classes, boundaries, bugs, or metrics actually exist. If model output conflicts with current authoritative artifacts, the artifacts win. Reproduce a finding before fixing it. Review findings are investigation candidates, not instructions to modify code.

Classify material conclusions as VERIFIED, INFERRED, ASSUMED, BLOCKED, or CONTRADICTED. If needed evidence is unavailable, keep it UNKNOWN or BLOCKED.

Separate required fixes from optional improvements. Do not manufacture findings. CLEAN is valid only after concrete attempts to falsify the implementation found no evidence-backed defect.

Review the complete implementation against the task/brief, recall briefing, validation plan, and real source artifacts below.
Use the guaranteed first-draft falsification review as the default correctness review; no optional engineering lens is required.
An installed `code-review-*` lens may deepen at most one dominant concern through HANDOFF, with observed `path:line` evidence; do not run a default review swarm.
An unavailable optional lens is not a blocker. Return `STATUS: blocked` only when required task or source evidence is unavailable, and name the exact gap.
Preserve the terminal `STATUS: findings|clean|blocked` result. Do not treat it as workflow approval or claim commands were run.

## Artifacts

### .agent-loop/recall/ABC-123/meta.json

```text
{"task_id":"ABC-123","task_files":["src/Foo.php"]}
```

### .agent-loop/recall/ABC-123/system.md

````text
# Brief

```php
echo 1;
```
````

### .agent-loop/tasks/ABC-123.md

```text
# ABC-123

Acceptance:
- returns 1
```

### src/Foo.php

```text
<?php echo 1;
```
