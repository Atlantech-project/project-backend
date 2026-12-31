<!-- Generated from docs/reference/decisions/ATLANTECH_Decisions.md lines 254-284 by build-index.mjs. Do not edit: edit the source and rebuild. -->
### DEC-07 · Storing a NO_FEASIBLE_WINDOW result

| | |
| --- | --- |
| Source | D-08 · OD-10 · PS-01 |
| Owner | AI Team |
| Status | Closed |
| Closing task | DEC-07 · Sprint 5 |
| Affects | P4-J1 · AI-048 |
| Decision | Closed (2026-12-09): Option 1. When Part 1 finds no feasible window, the worker still inserts one entry_window_proposals row (status PROPOSED, the same forecast_run_id and tide_prediction_run_id data versions, peak_congestion_score as computed or NULL) with its blocked_periods rows and no feasible_windows rows, in the same result transaction, and sets part1_runs.entry_window_proposal_id to it. The C-06 PART1_RUN message carries entry_window_proposal_id with both WINDOWS_FOUND and NO_FEASIBLE_WINDOW; it is null only with ENV_DATA_UNAVAILABLE and FAILED. A proposal with no windows can never be CONFIRMED (chk_ewp_confirmed needs confirmed_window_id); the Backend shows it as 'no feasible window' with its blocked periods and reasons. A rerun follows the normal rule: the Backend marks the earlier proposal REPLACED. The only schema change is the note on part1_runs.entry_window_proposal_id: 'set whenever a proposal is inserted' (PS-01). Approved by the AI Team (Rashwan), 2026-12-09. |

<div dir="rtl">

**القصة.** الطقس وحش طول الأيام الجاية، والـ AI مالقاش أي نافذة دخول. لازم يسجل "مفيش نافذة" ومعاها الفترات الممنوعة وسببها. بس الـ schema مايسمحش بفترة ممنوعة من غير proposal.

</div>

**Topic.** `blocked_periods.proposal_id` is mandatory, so a proposal must exist even when no window exists.

**Options:**

1. A proposal with no windows, linked from the run (schema note change only).
2. An unlinked proposal found by request and time.

**Recommendation.** Option 1 (agreed).

**Follow-ups (they don't reopen DEC-07):**

- Backend Team: P4-J1 returns the blocked periods of a `NO_FEASIBLE_WINDOW` proposal and never offers it for confirmation. The `part1_runs.entry_window_proposal_id` comment changes in the next migration batch (CT-17 §7).
- Frontend Team: the Part 1 result screen shows "no feasible window" with the blocked periods and their reasons, and no confirm action (CT-20 v1.1).
- AI Team: AI-048 writes the proposal and its blocked periods for `NO_FEASIBLE_WINDOW`.
