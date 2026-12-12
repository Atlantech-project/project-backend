<!-- Generated from docs/reference/decisions/ATLANTECH_Decisions.md lines 1949-1973 by build-index.mjs. Do not edit: edit the source and rebuild. -->
### DEC-61 · Yard zone type `EMPTY`

| | |
| --- | --- |
| Source | P2-F4 · FR-MD-12 |
| Owner | Backend Team |
| Status | Closed |
| Closing task | P2-F4 |
| Affects | P2-F4 · CT-18 · AI yard solver |
| Decision | Closed (2026-11-30): add the yard zone type `EMPTY` (name "Empty containers", `zone_detail = NONE`) to `reference-seed.json`, `spec_version` 1.1. Approved by the Backend lead; the AI Team review is pending and any change they ask for is made then. |

<div dir="rtl">

**القصة.** الـ yard محتاج zone للحاويات الفاضية، والأنواع المزروعة مافيهاش.

</div>

**Topic.** FR-MD-12 lists an "empty" zone; the seeded zone types have none and `zone_detail` has no EMPTY value.

**Options:**

1. A new zone type `EMPTY` with `zone_detail = NONE`.
2. Use a `GENERAL` zone for empty stacks and record a gap.

**Recommendation.** Option 1.
