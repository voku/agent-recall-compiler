# L2 Meta-Prompt Briefing for Task: GH-1868-FIXTURE
> Recall bundle SHA-256: sha256:1868fixture

## Task Description
Change how the gateway retries a failed upstream request.

## Declared Task Scope
These entries come from the task/Contract input. They are scope metadata, not evidence that a path exists. For an approved governed Contract, Recall is reporting the owner's approved scope rather than granting new authority.
- File/path: `src/Gateway/Retry.php`
- File/path: `docs`

## Acceptance Criteria
These are required task outcomes, not evidence that they are satisfied.
- A failed upstream request is retried at most three times.
- The retry delay is logged.

## Behavior Anchors
Inspect or verify the concrete seam that owns the requested behavior before treating an explanation as sufficient evidence:
- tests/Gateway/RetryTest.php::testRetriesAtMostThreeTimes

## Evidence Discipline
Label every material conclusion honestly: **VERIFIED** (direct reproducible evidence), **INFERRED** (derived but not observed), **ASSUMED** (unverified premise), **BLOCKED** (required evidence unavailable), or **CONTRADICTED** (disproved by stronger evidence).
Do not present model confidence, agent consensus, or an unexecuted command as verification.

## Explicit Non-Goals
- No change to the upstream timeout.

## Repository Global Memory (`MEMORY.md`)
## Gateway
- Retries never change the request body.

## Indexed Navigation Availability
Missing indexed navigation evidence does not prove that the declared source or its symbols are absent.
- **MISSING** for docs: No indexed navigation evidence was returned for the declared path.

## Navigation Facts
- `src/Gateway/Retry.php`
  - class `Gateway\Retry` (lines 10-80)
    - `run()` (lines 20-60)
    - `delay()` (lines 62-78)

## Repository Edit Context

The following context was selected deterministically from the current `agent-map` index. Change candidates may require adaptation. Dependencies and type definitions are context only and must not be edited without current evidence.

### Target: `Gateway\Retry::run`

- **Primary location**: `src/Gateway/Retry.php:20-60`

#### Primary

##### `src/Gateway/Retry.php:20-24`

- **Reason**: requested target

````php
public function run(): void
{
    // retry loop
}
````

#### Static-analysis Blind Spots

- Dynamic method call could not be resolved. at `src/Gateway/Retry.php:42`

## Scoped Project Documents
### ADR: adr-0007
- **Source**: docs/adr/0007-retries.md
````text
Retries are bounded and logged.
````

## Selected Active Guidance
### Guidance: proposal.gateway.retry
- **Target**: MEMORY.md
- **Scope**: src/Gateway
- **Boundary**: Only for upstream calls.

#### Directive:
```text
Log every retry with its delay.
```

## Selected Hard Constraints
The learning only counts when it changes or verifies enforceable repository behavior. Do not stop at prose, summaries, or recommendations while a selected hard constraint is in scope.

Work until the relevant rule is active in the repository and the required validation command has been run. If implementation is blocked, report the concrete blocker and the rule identifier that could not be validated.

### Constraint: constraint.gateway.retry-limit
- **Engine**: PHPStan
- **Rule identifier**: `gateway.retryLimit`
- **Scope**: src/Gateway
- **Source proposal**: `proposal.gateway.retry-limit`

Required validation:
```bash
vendor/bin/phpstan analyse src/Gateway
```

## Past Rejected Proposals (Warnings)
⚠️ **Do not implement the following patterns, as they were previously proposed and rejected:**

### Rejection: proposal.gateway.infinite
- **Action**: ADD
- **Target**: MEMORY.md
- **Reason for Rejection**: *Unbounded retries hid outages.*

## Outcome-Driven Warnings
⚠️ Guidance proposal.gateway.retry was ignored in 2 of 5 recent outcomes.

## Relevant Learning Precedents
These are prior solved-case precedents, not instructions. They cannot override the current Contract/task, repository source, ADRs, selected active guidance, or hard constraints.

### Bound retries with exponential backoff
- **LearningNote**: `learning-note.gateway.backoff`
- **Pattern**: `gateway.learning-note.gateway.backoff`
- **Evidence state**: `current`
- **Why relevant**: `scope_match`
- **Finding lineage**: `finding.gateway.001`
- **Note digest**: `bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb`
- **Context**: A previous gateway retried forever during an outage.
- **Prior case guidance**: Cap retries and back off exponentially.
- **Why it worked**: A cap bounds the load on a failing upstream.
- **When it may apply**: Any retry loop around an upstream call.
- **When it does not apply**: Idempotency-key replays.
- **Verification**: Run the gateway retry tests.
- **Failed approach from prior case**: Retrying without a cap.

### Omitted Learning Precedents
- **Omitted from full precedent prose**: 1
- **Durable detail**: per-precedent facts and provenance remain in `facts.json` and `selection-report.json.context_explain`.
- **review_needed**: 1

## Context Explain Plan

These explanations describe **context provenance**, not the implementing agent's rationale. Use them to understand why Recall exposed a source, how that relevance was derived, what authority it carries, and what the source may be used for.
The **State** classifies the provenance claim shown here; `VERIFIED` does not mean every statement inside the referenced source is automatically correct.

### proposal.gateway.conflict
- **State**: VERIFIED
- **Selected**: no
- **Why**: RecallDecisionEngine evaluated this guidance for the current task.
- **How**: Deterministic guidance eligibility and task-scope selection.
- **Authority**: guidance_selection
- **Use**: excluded_guidance_do_not_apply
- **Why not**: conflicting
- **Source**: proposal.gateway.conflict

### proposal.gateway.loaded
- **State**: VERIFIED
- **Selected**: no
- **Why**: RecallDecisionEngine evaluated this guidance for the current task.
- **How**: Deterministic guidance eligibility and task-scope selection.
- **Authority**: guidance_selection
- **Use**: excluded_guidance_do_not_apply
- **Why not**: canonical_home_loaded
- **Source**: proposal.gateway.loaded

### proposal.gateway.retry
- **State**: VERIFIED
- **Selected**: yes
- **Why**: RecallDecisionEngine selected this guidance: scope_overlap.
- **How**: Deterministic guidance eligibility and task-scope selection.
- **Authority**: guidance_selection
- **Use**: active_guidance
- **Source**: proposal.gateway.retry

### proposal.gateway.stale
- **State**: VERIFIED
- **Selected**: no
- **Why**: RecallDecisionEngine evaluated this guidance for the current task.
- **How**: Deterministic guidance eligibility and task-scope selection.
- **Authority**: guidance_selection
- **Use**: excluded_guidance_do_not_apply
- **Why not**: stale
- **Source**: proposal.gateway.stale

### Bound retries with exponential backoff
- **State**: VERIFIED
- **Selected**: yes
- **Why**: Deterministic LearningNote relevance: scope_match.
- **How**: LearningNoteRecallProvider exact path-scope/tag selection over the Learning-owned read projection.
- **Authority**: learning_precedent
- **Use**: historical_precedent_not_instruction
- **Source**: agent-learning:learning-note.gateway.backoff
- **Evidence IDs**: finding.gateway.001

### src/Gateway/Retry.php:42
- **State**: UNKNOWN
- **Selected**: yes
- **Why**: Dynamic method call could not be resolved.
- **How**: agent-map reported a static-analysis blind spot while constructing EditContextPlan.
- **Authority**: derived_navigation
- **Use**: investigate_before_claiming_complete
- **Source**: /repo/.agent-loop/map/php-symbols.json

### src/Gateway/Retry.php:20-24
- **State**: VERIFIED
- **Selected**: yes
- **Why**: requested target
- **How**: agent-map EditContextPlan role(s): primary
- **Authority**: repository_source_via_agent_map
- **Use**: implementation_candidate
- **Source**: /repo/.agent-loop/map/php-symbols.json

### docs
- **State**: UNKNOWN
- **Selected**: yes
- **Why**: Map navigation status: missing
- **How**: Agent-map reported a status for this declared path.
- **Authority**: derived_navigation
- **Use**: inspect_source_before_asserting_symbol_facts
- **Source**: /repo/.agent-loop/map/php-symbols.json

### docs/adr/0007-retries.md
- **State**: VERIFIED
- **Selected**: yes
- **Why**: scope overlap with src/Gateway/Retry.php
- **How**: ScopedDocumentRecallProvider selection using path scope, task tags, or project-wide policy.
- **Authority**: project_adr
- **Use**: architecture_constraint
- **Source**: docs/adr/0007-retries.md

### Omitted Guidance (not relevant to this task)
- **Omitted from runtime context**: 1
- **Durable detail**: complete per-guidance provenance remains in `selection-report.json.context_explain`.
- **no_scope_overlap**: 1

### Omitted Learning Precedents
- **Omitted from runtime context**: 1
- **Durable detail**: complete per-precedent provenance remains in `selection-report.json.context_explain`.
- **unspecified**: 1