<!-- Generated from docs/reference/decisions/ATLANTECH_Decisions.md lines 2028-2053 by build-index.mjs. Do not edit: edit the source and rebuild. -->
### DEC-64 · BAPLIE auto-match by vessel and carrier voyage

| | |
| --- | --- |
| Source | P3-H2 (FR-BQ-02) · Leads Council research, 2026-12-05: SMDG BAPLIE 2.2.1 and 3.1.1 user guides, 14 public BAPLIE samples · DEC-29 open item G-01 |
| Owner | Leads Council |
| Status | Closed |
| Closing task | P3-H2 |
| Affects | FR-BQ-02 · FR-BQ-05 · P3-H1 · P3-H2 · P3-G1 · P3-H7 · CT-11 · CT-12 · CT-15 · DEC-29 (G-01) · AI-030 · Frontend vessel and berthing request forms |
| Decision | Closed (2026-12-05): (1) When staff upload a BAPLIE without selecting a request, the file is matched to an open berthing request by the vessel and the carrier voyage number. The vessel is found by the IMO number in the header `TDT+20` or, when the file has none, by its call sign. The voyage must equal the discharge voyage in `TDT` (8028) or one of the `RFF+VON` values; a placeholder such as `UNKNOWN` is ignored. Exactly one match links the file; zero or several answer 422 and staff select the request. The ETA is not used. (2) `berthing_requests.carrier_voyage_number` is new: required when a request is created, nullable for rows created before it; two open requests of the same vessel cannot share it. (3) `vessels.call_sign` becomes required (NOT NULL) and is entered when the vessel is registered. The BAPLIE worker no longer fills it; a different call sign in the file is a WARNING. (4) DEC-29 G-01 is narrowed (see that item); CT-11 v1.3 drops `ONWARD_BAPLIE_ETA`, which can no longer occur. (5) BAPLIE versions (added 2026-12-06 on the AI Team's review): the EDI parser supports SMDG BAPLIE 2.2.1 (UN/EDIFACT D.95B) and 3.1.1 (D.13B) only, as CT-12 says; D.17A is not supported, and FR-BQ-05 is corrected to match. Approved by the Backend lead for the Leads Council; approved by the AI Team on 2026-12-06 (Rashwan, PortHub #89: CT-11 v1.3, CT-12 v1.2, CT-15 v1.2). |

<div dir="rtl">

**القصة.** FR-BQ-02 كان بيطابق ملف الـ BAPLIE بالطلب بالـ IMO والـ ETA في حدود 24 ساعة. البحث وضّح إن الـ ETA اختياري في الـ BAPLIE (من 13 رسالة: 3 بس فيها ETA صالح)، وإن الصناعة بتعرّف زيارة المركب بالمركب + رقم الرحلة بتاع الخط الملاحي. والـ IMO نفسه نادر في الملفات اللي شكلها حقيقي (واحدة من 13) والـ call sign هو الشائع (7 من 13)، أما رقم الرحلة فموجود في الـ 13 كلهم. الـ 24 ساعة كانت متنقولة من مطابقة إقرار EGMSW (Module 9 D-13)، اللي كان ليها مفتاح أساسي، واتنقل الـ fallback بس.

</div>

**Topic.** How an uploaded BAPLIE finds its berthing request when staff don't select one, given that the ETA is optional in BAPLIE and the IMO number is often absent.

**Options:**

1. Vessel (IMO, else call sign) + carrier voyage number; no ETA.
2. Keep IMO + ETA within 24 h (FR-BQ-02 as written).
3. Vessel + voyage, then ETA as a tie-breaker, then the vessel's only open request.

**Recommendation.** Option 1: the voyage is required in `TDT` and present in every sample, the ETA is optional and often empty, and terminal systems key a vessel call on vessel + voyage. Option 3 adds steps that only help when a vessel has two open requests with one voyage, which (2) forbids.
