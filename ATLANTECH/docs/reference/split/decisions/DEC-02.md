<!-- Generated from docs/reference/decisions/ATLANTECH_Decisions.md lines 116-146 by build-index.mjs. Do not edit: edit the source and rebuild. -->
### DEC-02 · Who writes status transitions, history, audit and run rows

| | |
| --- | --- |
| Source | D-02 · OD-02 · AIBD-011 · AIBD-013 · AIBD-025 · INT-B11 (amendment) |
| Owner | Backend Team |
| Status | Closed |
| Closing task | DEC-02 · Sprint 1 |
| Affects | P3-I2 · P4-K1 · P4-K3 · AI-058 · AI-059 |
| Decision | Closed (2026-10-27), full text in CT-15 v1.0. Option 1: the Backend creates run rows, writes every request transition, history row and audit entry, and closes old rows (REPLACED, ACTIVE, CONFIRMED, REJECTED); workers insert new rows and complete only their own run (guarded by `status = 'RUNNING'`). `solver_version` is set by the Backend from `port_settings` and overwritten by the worker if different. The yard worker's `lifecycle_status` write is limited to GENERATED / GENERATION_FAILED. **Amended (2026-12-27, INT-B11, option (a), as the AI Team recommended; decided by the Backend lead, AI Team review and Leads Council notice pending):** one exception to "the Backend closes old rows". When `w_part2` writes a new `INITIAL` recommendation for a request that already has a current one, it first sets that one to `REPLACED`, in the same transaction. Only `PENDING_REVIEW` and `MODIFIED_BY_STAFF` may be replaced this way, never `CONFIRMED`. The audit entry stays with the Backend, on C-06. Rules in CT-10 v1.3 and CT-15 v1.4. |

<div dir="rtl">

**القصة.** لو الـ AI والـ Backend الاتنين بيغيّروا حالة الطلب، ممكن الاتنين يكتبوا في نفس اللحظة والحالة تبوظ، أو الـ history يتسجل مرتين، أو يتسجل من غير audit. لازم يبقى فيه "صاحب" واحد بس لحالة الطلب.

</div>

**Topic.** Request status (SM-4), its history and its audit need a single writer. `solver_runs.solver_version` is mandatory and only the worker knows it.

**Options:**

1. The Backend writes every request transition, history row and audit entry, and creates the run row as QUEUED before enqueueing. The AI writes run progress and result tables only.
2. The AI writes everything in its result transaction.

**Recommendation.** Option 1 (agreed). The Backend writes `solver_version` from `port_settings`; the worker overwrites it if different.

**Why the amendment (INT-B11).** `uq_rec_active` allows one current `INITIAL` recommendation per request (`PENDING_REVIEW`, `MODIFIED_BY_STAFF` or `CONFIRMED`). If the Backend replaced the old version only after C-06, the new row could never be inserted, so a regeneration always failed. Options considered:

- (a) `w_part2` replaces the previous version in its result transaction. **Chosen:** a failed or infeasible solve writes nothing, so the previous version stays current (FR-RC-15).
- (b) The Backend replaces it before it enqueues the solve. A failed solve would leave the request with no current version, against FR-RC-15.
- (c) A new status outside `active_key` until C-06 is handled. A schema and vocabulary change for the same result.
