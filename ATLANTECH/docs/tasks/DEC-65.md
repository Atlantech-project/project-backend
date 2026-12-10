# DEC-65 · Part 3 model registry: `w_part3` registers versions, the Backend promotes

| | |
| --- | --- |
| Status | **In review** (2026-12-09) |
| Source | AI Team request on AI-070 (Rashwan, 2026-12-09): INT-B6 (grant), INT-B7 (`artifact_sha256`), promotion owner, OD-17 note |
| Sprint · feature | Sprint 4 · FT-01 (AI bridge), prerequisite of AI-070 (AI Team, Sprint 5) |
| Effort (plan) | 0.25 day |
| Branch | `feature/DEC-65-model-registry-grant` (from `origin/develop`) |
| Depends on | nothing |
| Unblocks | AI-070 (model registry write side), AI-101, AI-103, AI-105 (retraining can record a CHALLENGER) |

## 1. What is asked

The Part 3 worker must be able to register a newly trained model version. Promotion stays with the Backend (DEC-08 rule "workers insert new rows; the Backend retires old ones").

**Done when:**

- [x] `r_part3` holds a column-level INSERT on `ml_model_versions` (no `status`, `deployed_at`, `retired_at`, so every row is a CHALLENGER) and no UPDATE there; `retraining_runs` stays without worker writes.
- [x] `ml_model_versions.artifact_sha256` CHAR(64) NULL exists after `artifact_path`, with `chk_mlv_sha256` (lower-case hex, 64 characters, or NULL).
- [x] Tests: the DEC-08 matrix of `WorkerGrantsTest`, a Part 3 test (cannot promote, cannot write `retraining_runs`), the broken-row case of `chk_mlv_sha256`, 134 named CHECK constraints, `schema.sql` header and count.
- [x] DEC-65 recorded Closed; DEC-08 grants matrix, CT-15 v1.3 and `ai/table-ownership.md` updated (PortHub PR, then `docs/reference` sync in this PR).
- [x] `schema.sql` regenerated (PortHub PR).

**Out of scope:** the promote action itself (Backend, one transaction after a human review). It belongs to the retraining review (AIBD-027, FR-LM-06), which is post-MVP; until then the CHAMPION comes from the seed. Phase 1 rule-based methods get no version rows.

## 2. Sources read

| Source | What it says |
| --- | --- |
| `decisions/ATLANTECH_Decisions.md` DEC-08 (Final grants, "Not in the grants now") | Part 3 retraining tables out of the worker grants until retraining is built, added through CT-17 |
| `contracts/ai/table-ownership.md` §1, §3, §5, §6 | `ml_model_versions` read by all workers, written by none |
| `database/grants/workers.sql` (r_part3) | SELECT on `ml_model_versions`; INSERT on `evaluation_metrics`, `drift_measurements` only |
| `database/migrations/2026_10_28_100030_create_ml_model_versions_table.php` | `champion_key` unique per model, `chk_mlv_champion_deployed` |
| AI-070 request (AI Team, 2026-12-09) | INT-B6, Option B recommended, INT-B7 optional column, OD-17 mismatch |

## 3. Steps

| # | Step | Mode | State |
| --- | --- | --- | --- |
| 1 | Migration `2026_12_09_100000_alter_ml_model_versions_add_artifact_sha256` | A | Done |
| 2 | `workers.sql`: column-level `GRANT INSERT (…) ON ml_model_versions TO 'r_part3'`, without `status`, `deployed_at`, `retired_at` | A | Done |
| 3 | `MlModelVersion` fillable gets `artifact_sha256` | A | Done |
| 4 | Tests (grants, rules, schema) | A | Done |
| 5 | PortHub: DEC-65, DEC-08, CT-15 v1.3, table-ownership, `schema.sql` | C | Done (PR) |
| 6 | `docs/reference` sync and index rebuild | A | Done |

## 4. Answers

- Option B chosen by the Backend lead on 2026-12-09, as the AI Team recommended.
- INT-B7 accepted: the column is nullable, so seeded rows stay valid.
- OD-17: the Backend does not rely on version rows for Phase 1 methods (only model relations in `DriftMeasurement`, `EvaluationMetric`, `RetrainingRun`).

## 5. Progress log

- 2026-12-09: migration, grant, model and tests. `tests/Feature/Database` 121 tests, `ContractsSchemaTest` 3/3 after the pinned migration and count were updated, `AiSeedSpecSeederTest` 3/3, Pint clean. Full suite not run here.
- 2026-12-09: security review of the pushed branch: a table-level INSERT let `w_part3` insert a row already CHAMPION (or with `deployed_at` / `retired_at`), skipping the human review. The grant is now column-level; `WorkerGrantsTest` checks the columns and that a CHAMPION insert is denied. `WorkerGrantsTest` and `ContractsSchemaTest` 21/21, Pint clean.
