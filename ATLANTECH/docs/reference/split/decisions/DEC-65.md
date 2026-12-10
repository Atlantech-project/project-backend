<!-- Generated from docs/reference/decisions/ATLANTECH_Decisions.md lines 2055-2079 by build-index.mjs. Do not edit: edit the source and rebuild. -->
### DEC-65 · Part 3 model registry: `w_part3` registers versions, the Backend promotes

| | |
| --- | --- |
| Source | AI Team request on AI-070 (Rashwan, 2026-12-09): INT-B6, INT-B7 · DEC-08 · CT-15 · CT-17 |
| Owner | Backend Team |
| Status | Closed |
| Closing task | DEC-65 (backend) |
| Affects | DEC-08 (grants) · CT-15 (v1.3) · CT-17 (`ml_model_versions.artifact_sha256`) · AI-070 · AI-101 · AI-103 · AI-105 · AIBD-027 · FR-LM-06 |
| Decision | Closed (2026-12-09): Option B, as the AI Team recommended. (1) `w_part3` gets a column-level INSERT on `ml_model_versions` (`ml_model_id`, `version_no`, `hyperparameters`, `training_window_start`, `training_window_end`, `training_row_count`, `artifact_path`, `artifact_sha256`, `trained_at`) and registers a new trained version, which always takes the default status `CHALLENGER`. It cannot set `status`, `deployed_at` or `retired_at` and gets no UPDATE there, so it cannot insert or make a CHAMPION. (2) The Backend promotes a version to `CHAMPION` and archives the previous one (`ARCHIVED`, `retired_at`) in one transaction, after a human review. This is built with the retraining review (AIBD-027, FR-LM-06, post-MVP); until then the CHAMPION comes from the seed. (3) New nullable column `ml_model_versions.artifact_sha256` CHAR(64), lower-case hex (`chk_mlv_sha256`), written by the worker on INSERT. (4) Phase 1 rule-based methods get no version rows; the Backend does not rely on them. `retraining_runs` stays out of the worker grants until retraining is built. |

<div dir="rtl">

**القصة.** فريق الـ AI خلّص تحميل الموديل الشغّال (CHAMPION) في AI-070. لكن بعد إعادة التدريب، مفيش طريقة يسجّلوا بيها نسخة جديدة، لأن `w_part3` ملوش أي صلاحية كتابة على `ml_model_versions` (DEC-08 أجّلها لحد ما إعادة التدريب تتبني). وكمان محتاجين نحدد مين اللي يرقّي النسخة لـ CHAMPION.

</div>

**Topic.** Retraining (AI-101, AI-103, AI-105) must record new model versions, and someone must promote one to CHAMPION. DEC-08 left Part 3 retraining tables out of the worker grants until retraining is built. Promotion must archive the old CHAMPION and set the new one in one transaction (`champion_key` is unique per model; `chk_mlv_champion_deployed` needs `deployed_at`).

**Options:**

1. Option A: `w_part3` inserts and promotes (INSERT plus UPDATE on `status`, `deployed_at`, `retired_at`). Needs a written exception to DEC-08, and the human review must be enforced in the worker.
2. Option B: `w_part3` inserts CHALLENGER rows only; the Backend promotes after a human review. Fits DEC-08 ("workers insert new rows; the Backend retires old ones").

**Recommendation.** Option B (AI Team and Backend), plus the optional `artifact_sha256` column so the artefact hash lives in the database instead of a sidecar file only.
