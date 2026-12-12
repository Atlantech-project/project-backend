<!-- Generated from docs/reference/decisions/ATLANTECH_Decisions.md lines 2001-2026 by build-index.mjs. Do not edit: edit the source and rebuild. -->
### DEC-63 · Server log of mobile sync events and event history by period

| | |
| --- | --- |
| Source | CT-07 · FR-MB-02 · FR-EX-06 · Mobile Team request (MB-F4A, MB-P56), 2026-12-04 |
| Owner | Backend Team |
| Status | Closed |
| Closing task | P5-O2 |
| Affects | CT-07 (v1.2) · CT-17 (new table `sync_event_logs`) · P5-O2 · MB-P56 · FR-MB-02 |
| Decision | Closed (2026-12-06): Option 1, approved by the Backend lead and the Mobile Team (Farouk) on PortHub PR #84. Every event answered by `POST /api/v1/sync/events` is kept 12 months in `sync_event_logs` (one row per `client_event_id`, first result), and `GET /api/v1/sync/events?from=&to=` returns the caller's own events for at most 31 days. Built in P5-O2; detail in CT-07 v1.2 section 5. |

<div dir="rtl">

**القصة.** التابلت بيمسح الأحداث اللي خلصت أو اترفضت بعد 30 يوم (FR-MB-02). شاشة P-56 هيبقى فيها فلتر بالشهر، والشهور القديمة لازم تيجي من السيرفر. بس السيرفر بيحفظ الـ status update اللي اتطبق بس في `actual_status_updates`. الـ acknowledgement والحدث المرفوض مالهمش أي صف، مع إن FR-EX-06 بيقول إن الرفض "is logged". ومفيش endpoint بيقرا أحداث قديمة.

</div>

**Topic.** The tablet purges `DONE` and `REJECTED` events after 30 days, and the Mobile Team wants older months from the server. Today the server keeps only applied status updates (`actual_status_updates`); acknowledgements and rejected events leave no row, although FR-EX-06 says a rejection is logged. CT-07 v1.1 has no read endpoint for past events.

**Options:**

1. A Backend-only table `sync_event_logs`: one row per `client_event_id`, written by `POST /api/v1/sync/events` (P5-O2) in the same transaction as the event's effect, holding the first result (`APPLIED`, `DUPLICATE` or `REJECTED`) and `reason_code`. A read endpoint `GET /api/v1/sync/events?from=&to=` returns the caller's own rows. Range at most 31 days, rows kept 12 months, then purged by a scheduled command.
2. Read history from the existing tables only (`actual_status_updates` and the notification's `acknowledged_at`). No new table, but no rejected events and no `DUPLICATE` rows, so FR-EX-06 is still not met.
3. No server history: the tablet keeps the 30-day window only.

**Recommendation.** Option 1, with `from` and `to` (the device works out its own month in UTC, so month boundaries follow the device's time zone), CT-01 page pagination, newest first, and a `task` display copy taken from the plan component when the server still has it. CT-07 v1.2 is minor (additive). P5-O2 builds the table, the log write and the read endpoint, and adds the table to CT-17 with its migration. The 12-month retention is the Backend lead's call.
