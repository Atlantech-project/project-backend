<!-- Generated from docs/reference/decisions/ATLANTECH_Decisions.md lines 1490-1514 by build-index.mjs. Do not edit: edit the source and rebuild. -->
### DEC-41 · Automatic sync right after saving an event while online

| | |
| --- | --- |
| Source | Flutter F4 (suggested) |
| Owner | Mobile Team |
| Status | Closed |
| Closing task | DEC-41 · Sprint 4 |
| Affects | MB-F4A |
| Decision | Closed (2026-12-04, Mobile Team): Option 1. When the app is online, it starts a sync cycle right after an event is saved in the Outbox. Pending events are also sent when the connection comes back, at app start, and every 30 s while any are left. Built in MB-F4A (mobile commit 44b7693). |

<div dir="rtl">

**القصة.** المرشد داس "بدأت" والنت شغال. هل التحديث يتبعت على طول؟ ولا يستنى لحد ما يدوس زرار sync؟ لو استنى، المكتب هيشوف الحالة متأخرة.

</div>

**Topic.** Should the app sync immediately after saving an event when it is online?

**Options:**

1. Yes, immediate sync.
2. Only on triggers (connection restored, sync button).

**Recommendation.** Option 1 so updates reach the office quickly.
