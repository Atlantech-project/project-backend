<!-- Generated from docs/reference/decisions/ATLANTECH_Decisions.md lines 1307-1331 by build-index.mjs. Do not edit: edit the source and rebuild. -->
### DEC-34 · Building A4 rules on synthetic data

| | |
| --- | --- |
| Source | Plan decision |
| Owner | AI Team |
| Status | Closed |
| Closing task | DEC-34 · Sprint 3 |
| Affects | AI-044 · AI-051 |
| Decision | Closed (2026-11-20): Option 1. AI-044 (A4) is built and tested on labelled synthetic forecast, tide and surge series behind the same input interface the real pipeline will use (same fields, units, datum and gap handling as `environment_forecast_points`), so AI-044 no longer waits for AI-043; its prerequisites become AI-009 and AI-014, with synthetic fixtures from AI-015 (extended to environmental series if needed). AI-051 consumes AI-044 in Sprint 3 so Part 2 starts CP-SAT (AI-055) in Sprint 4. The real feed (AI-040 → AI-041 → AI-043) connects later through that interface with no change to the rules. Gate: AI-048 is not marked Done until the AI-044 table-driven tests pass on real recorded provider payloads (AI-020) and the real tide (AI-042). Hard limits (wind, wave, visibility, UKC) are never loosened by any data. Every synthetic dataset is labelled synthetic in file names and metadata, and no result on synthetic data is reported as operational performance. Affected teams informed: AI Team (task order), QA Team (labelling and real-data re-test), Backend Team (for information, no contract change). |

<div dir="rtl">

**القصة.** الـ Part 2 (أهم جزء) محتاج قواعد الأمان بتاعة الـ Part 1 عشان يبدأ. لو استنينا الـ Part 1 يخلص كله بالداتا الحقيقية، الـ Part 2 هيتأخر كذا sprint. الحل إننا نبني القواعد على داتا تجريبية الأول.

</div>

**Topic.** The documented critical path is AI-040 → 041 → 043 → 044, but Part 2 needs AI-044 early.

**Options:**

1. A4 is built and tested on synthetic series; the real surge feed joins later.
2. Wait for the full Part 1 chain.

**Recommendation.** Option 1, so Part 2 starts CP-SAT in Sprint 4.
