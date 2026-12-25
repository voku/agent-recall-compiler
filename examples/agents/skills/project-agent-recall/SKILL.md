---
name: project-agent-recall
description: Compile task-scoped recall before coding and log what the selected guidance did afterward.
---

# Project Agent Recall

Use this wrapper around `agent-recall-consumer` when your agent client needs a repo-local skill. If your repository already has an agent-learning or guidance-maintenance skill, call recall from that workflow instead of adding another wrapper.

## Fast Path

1. Before editing, compile recall with the task ID, short description, and known file paths.
2. Read `system.md` and `validation-plan.md`; treat compile blockers as safety issues.
3. Re-run recall if the task expands into a new file scope.
4. Before final response, run the validation plan.
5. If `compile` ended with a `log-outcome` command, look at `recall-log.draft.json`. Add a `guidance_outcomes` row only for selected guidance that actually changed, confirmed, or misled the work. Leave the list empty otherwise: an unjudged selection is neutral, and an invented `irrelevant` or `not_used` pushes a good rule towards retirement.
6. Append the outcome with `log-outcome`.

## Commands

```bash
vendor/bin/agent-recall-compiler compile --task PROJECT-123 --description "Update the auth service" --file src/Auth/UserService.php
vendor/bin/agent-recall-compiler log-outcome --draft .agent-loop/recall/PROJECT-123/recall-log.draft.json --by agent --commit working-tree
```

A row looks like this. `helpful` needs `attribution`: whether you read the guidance before the decision, and which other sources already prescribed it.

```json
{"guidance_id": "proposal.2026-06-17.001", "guidance_type": "skill", "selected": true, "applied": true, "outcome": "helpful", "comment": "Prevented direct session access in the service layer.", "attribution": {"seen_before_decision": true, "also_prescribed_by": []}}
```
