<!-- Generated from docs/reference/decisions/ATLANTECH_Decisions.md lines 2096-2127 by build-index.mjs. Do not edit: edit the source and rebuild. -->
### DEC-66 · Who works on the yard task of a ship: officer and supervisor roster

| | |
| --- | --- |
| Source | P4-L1 (finding F3) · FR-PL-03 · FR-EX-07 · P5-M1 to P5-M3 cover the pilot, the tug master and the tug only |
| Owner | Backend Team |
| Status | Closed |
| Closing task | P5-M4 · P5-M5 |
| Affects | FR-PL-03 · FR-DP-11 · FR-MD-19 · SM-5 · CT-05 (v1.2) · CT-17 (v1.0.3) · role matrix (v1.5) · P5-O4 · P5-O8 |
| Decision | Closed (2026-12-31) by Marwan (Backend lead): Option 3. The confirmed plan of a container ship at a container terminal has a yard task (`TERMINAL_OPS`), and one supervisor of that terminal is responsible for it. The CT Administrator keeps the supervisors' shift roster. With one supervisor on the shift the system assigns them; with several, or none, the terminal officer chooses. The rules are below. |

**Topic.** The departure of a ship waits for its yard task (P5-O4). A field user sees and reports only the tasks assigned to them, and no task of the plan let anybody assign a supervisor. So a container ship could never be completed.

**Options:**

1. The terminal officer assigns a supervisor by hand, and hands the open tasks over at a shift change.
2. Every supervisor of the terminal sees and finishes every yard task. No screen is needed, but nobody is responsible before the work starts, and CT-07 changes.
3. Option 1, plus a shift roster from which the system assigns when there is one supervisor to choose.

**Recommendation.** Option 3, built as option 1 first (P5-M4) and the roster on top of it (P5-M5).

**Decision detail:**

1. No new role: `TERMINAL_SUPERVISOR` is the yard supervisor. A supervisor may have several ships.
2. Only the `TERMINAL_OFFICER` of the terminal assigns (`terminal-ops.assign`). Only its `TERMINAL_ADMIN` keeps the roster (`supervisor-roster.manage`).
3. A task that has started may be handed over and stays `STARTED`. A task is never left with nobody once it has a supervisor.
4. The officer's choice stands until the end of the shift it was made for, then the roster decides again. If the ship comes more than one shift early, it ends with the shift in which the work started.
5. A supervisor chosen by the system who starts some minutes before their shift keeps the ship until that shift ends.
6. With nobody on the new shift, the previous supervisor stays on the task and the officer sees `SHIFT_ENDED`.
7. The last supervisor of a shift that has yard work cannot be removed from the roster.
8. A report that arrives after the handover is refused with `NOT_ASSIGNED`, as CT-07 says today.
9. The availability rule of DEC-32 does not apply to supervisors: a yard task lasts as long as the berth stay.
