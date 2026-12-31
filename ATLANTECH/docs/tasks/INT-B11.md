# INT-B11 · Regeneration: `w_part2` replaces the previous recommendation

| | |
| --- | --- |
| Status | Done (PR #128 merged into `develop` 2026-12-27; contracts in PortHub PR #108, merged 2026-12-27) |
| Source | AI Team integration list, INT-B11 (project-ai `docs/tasks/INTEGRATION_TASKS.md`) · DEC-02 · CT-10 · CT-15 · FR-RC-15 |
| Sprint · feature | Sprint 5 · FT-08, prerequisite of P4-K3 |
| Branch | `feature/INT-B11-replace-previous-recommendation` (from `origin/develop`) |
| Depends on | nothing |
| Unblocks | P4-K3 · AI-058 and AI-059 (their regenerate path) |

## 1. What is asked

`uq_rec_active` allows one current `INITIAL` recommendation per request. The contracts said the Backend marks the old one `REPLACED` after C-06, so the worker could never insert the new one. The worker now replaces it in the transaction that inserts the new one.

**Done when:**

- [x] `r_part2` holds UPDATE on `recommendations.status` and on no other column of the table.
- [x] `Recommendation` has no fillable column, because `status` is now also written by a worker (`ModelLayerTest`, CT-15). The Backend sets it with `forceFill()`.
- [x] DEC-02 amended; DEC-06 and DEC-08 follow it; CT-10 v1.3, CT-14 v1.2, CT-15 v1.4, CT-19 v1.1 and `ai/table-ownership.md` updated (PortHub, then `docs/reference`).
- [x] `schema.sql` regenerated (PortHub).

The same documents change records DEC-07 as Closed (AI Team, 2026-12-09): CT-14 v1.2, CT-17 v1.0.1, CT-20 v1.1.

**Out of scope:** the regenerate endpoint and the same replacement in the mock's `Part2Writer` (P4-K3), the audit entry of the replaced version (P4-K1), and the `part1_runs.entry_window_proposal_id` comment (next migration batch).

## 2. Answers

- Option (a) chosen by the Backend lead on 2026-12-27, as the AI Team recommended. Options (b) and (c) are recorded in DEC-02.
- MySQL limits the column, not the value: the grant alone would let the worker write `CONFIRMED`. The guarded UPDATE of CT-10 v1.3 is what keeps it to `REPLACED`.

## 3. Waiting for

- AI Team review of the contract changes, then the removal of the `PRECONDITION_FAILED` refusal in `part2/persist.py`.
- Notice to the Leads Council (DEC-02 is amended).
- Frontend review of CT-20 v1.1.
- After the merge: run `php artisan atlantech:worker-accounts` on each server so the grant applies.

## 4. Progress log

- 2026-12-27: grant, model, tests and documents prepared locally on a throwaway MySQL 8.4.
- 2026-12-31: merged. PR #128 and PortHub PR #108. The mock follows it since P4-K3. Open on the AI side: the refusal in `part2/persist.py`.
