# Workflow event catalog

The editor lists product facts by category, not by PHP class or HTTP request.
The API owns the stable IDs in `WorkflowEventCatalog`. The two existing IDs
(`task_execution.completed`, `points.awarded`) are unchanged. Existing drafts
continue to load. Reuse an ID across the web, mobile and any other entry point.

The catalog supports drafting and simulation, **not live event delivery**.
Publication still only accepts the supported scheduled SMS graph. A simulation
does not emit the event or use actual account data.

## Semantics to preserve when adding live sources

- Taking, reserving, assigning, completing, approving and rejecting a task are
  distinct. Do not equate taking a task with every creation of an execution.
  Emit only for the explicit transition, not parent bookkeeping, a no-op, or
  backfilled history. Keep effective date separate from occurrence time.
- A payout offer, confirmation and cancellation are distinct; confirmation is
  the settlement recorded by Family Plan, not proof of a bank transfer.
- Successful sign-in does not include failures, refreshes or API requests.
  Never expose tokens, passwords, phone numbers, or personal account activity
  to unrelated groups. Account-wide facts cannot be blindly broadcast to teams.
- A segment is state, not an event. For example, “streak at risk at 17:00” is
  evaluated by the scheduler; selecting “Task completed” does not stand for
  absence of task completion.

A live event must have an explicit and tested source, allowed team/recipient
scope, a stable occurrence ID, and transaction-safe recording and deduplication.
Transport eligibility and rate limits must remain enforced independently of the
workflow. Publication, notification read and similar triggers need loop
prevention before live use.
