## Task
<!-- ID from docs/tasks/BACKLOG.md, e.g. W-001 -->

## What changed
-

## How it was verified (paste real command output, not a description)
```
make check
```

## Checklist
- [ ] One task per PR; diff stays inside the task's "Allowed paths"
- [ ] No protected path touched (or the task explicitly allows it)
- [ ] Tests added/updated; nothing skipped, deleted or weakened to get green
- [ ] No secrets, keys, real provider credentials or wallet files
- [ ] Money math is integer-only; unknown values are `null`, not `0`
- [ ] docs/tasks/HANDOFF.md updated (done / not done / open questions)
