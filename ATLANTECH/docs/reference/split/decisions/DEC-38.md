<!-- Generated from docs/reference/decisions/ATLANTECH_Decisions.md lines 1411-1435 by build-index.mjs. Do not edit: edit the source and rebuild. -->
### DEC-38 · Where to activate the tide constituent set

| | |
| --- | --- |
| Source | Screens P-59 · P2-F5 |
| Owner | UI/UX Team |
| Status | Closed |
| Closing task | DEC-38 · Sprint 3 |
| Affects | P2-F5 · FE-076 |
| Decision | Closed (recorded 2026-12-04; agreed with the UI/UX Team, reported by the Backend lead Marwan): Option 1. The tide constituent set is activated on P-59 by the Marine Safety Officer (ability `safety-constraints.manage`, role matrix on `develop`). The navigation channel and its `depth_datum` stay with the Port Admin on P-26 (FR-MD-02, P2-F1). Activation is refused with 422 when the set's `datum_reference` differs from an active navigation channel or any berth `depth_datum` (P2-F5); only one set is active. |

<div dir="rtl">

**القصة.** تفعيل ثوابت المد مع فحص المستوى المرجعي محتاج زرار في شاشة. ممكن يبقى عند الـ Marine Safety Officer أو عند الـ Port Admin، ومحدش قرر مين.

</div>

**Topic.** Activation with the datum check can live on P-59 or P-26.

**Options:**

1. P-59 (Marine Safety Officer).
2. P-26 (Port Admin, next to the chart datum).

**Recommendation.** Option 1, since it is the same Backend task (P2-F5) and the same decision owner.
