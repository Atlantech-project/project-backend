<!-- Generated from docs/reference/decisions/ATLANTECH_Decisions.md lines 1974-1998 by build-index.mjs. Do not edit: edit the source and rebuild. -->
### DEC-62 · Berthing request limits as Backend `port_settings` keys

| | |
| --- | --- |
| Source | P3-G1 (G1-Q13) · CT-18 |
| Owner | Backend Team |
| Status | Closed |
| Closing task | P3-G1 |
| Affects | P3-G1 · P3-G3 · P2-F1 · CT-18 |
| Decision | Closed (2026-11-29): Option 1. `berthing_same_call_window_hours` (INT, 48, min 1, max 168) and `berthing_eta_past_tolerance_hours` (INT, 6, min 0, max 72) are Backend `port_settings` keys; a missing or invalid row answers 503. Approved by the Backend lead; the AI Team review is pending (workers read only their own keys). |

<div dir="rtl">

**القصة.** حدود طلب الرسو (فترة الطلب المكرر لنفس السفينة، والسماح لـ ETA في الماضي) لازم تتغير من غير deploy.

</div>

**Topic.** The same-call window (48 h) and the past tolerance of the ETA (6 h) must be changeable without a deploy.

**Options:**

1. Two Backend `port_settings` keys; a missing or invalid row is 503.
2. Constants in the code.

**Recommendation.** Option 1.
