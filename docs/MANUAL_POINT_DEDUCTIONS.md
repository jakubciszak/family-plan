# Manual point deductions

An active administrator of a group can deduct 1–10,000 points from another
active member of the same group. The API requires a negative integer and a
non-blank reason of at most 255 characters. The entry is booked today using the
points calendar's date zone, never after the week is closed. Members can see
their own entries; only administrators of the issuing group can see a reason
when inspecting another member. A request ID makes resubmission of the same
entry safe. Neither a global admin role nor membership alone grants this action.

A deduction is an audited ledger entry, not a task execution. It reduces the
personal task points and total balance (both can become negative). It appears
alongside task history but has no task editing controls and cannot count towards
streaks or task completion. It affects the issuing group's standings and
allowance calculations, without withdrawing cash or changing prior settlements.
The existing personal wallet remains shared across the member's groups;
the correction does not change allowance calculations in other groups.

All point ledger mutations are serialized per member and commit the detailed
entry, account and summary together. Deploy the additive migration before
using the new endpoint. An older build cannot read the new source enum once
manual deductions have been booked; do not roll it back over live entries
without a compatible release or a recovery plan.
