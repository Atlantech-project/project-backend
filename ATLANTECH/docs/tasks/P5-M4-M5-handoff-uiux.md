# Hand-off to UI/UX · Two new pages for the terminal's yard supervisors

**To:** UI/UX Team · **From:** Backend Team · **Tasks:** P5-M4, P5-M5 · **Draft, 2026-12-30**

## In short

- When the plan of a container ship is confirmed, the ship gets a yard task. A yard supervisor (`TERMINAL_SUPERVISOR`) must be on it, or the ship can never be recorded as departed.
- We need **two new web pages** in the Container terminal section. They are not in the Screens Specification.
- The tablet pages P-54 and P-55 do not change.
- The page numbers P-63 and P-64 are proposals: they follow P-62.

| Page | Purpose | Edits | Read-only | Closest existing page |
| --- | --- | --- | --- | --- |
| **P-63 Yard Supervisor Assignments** | Who is on each ship's yard work, and change it | CT Operation Planner (`TERMINAL_OFFICER`, R11) | CT Administrator (R10) | P-44, P-47 |
| **P-64 Supervisor Shifts** | Who works which shift | CT Administrator (`TERMINAL_ADMIN`, R10) | CT Operation Planner (R11) | Schedule tab of P-43 and P-46 |

## How it works

1. The CT Administrator fills the shifts on P-64.
2. **One supervisor on shift:** the system assigns the ship to them, and moves it at each shift change. Nobody clicks anything.
3. **Several on shift:** the officer chooses on P-63.
4. **Nobody on shift:** the ship stays with the last supervisor and is marked for the officer.
5. The officer can change any assignment at any time, until the work is executed.

So the main job of P-63 is to show quickly **which ships need the officer now**. The rest usually runs by itself.

## P-63 Yard Supervisor Assignments

**Content**

- A way to see first the ships that need the officer, with their number.
- List: vessel, berth, planned start and end, status, supervisor, how they were assigned ("Automatic", or the officer's name), attention mark.
- Filters: open or executed, supervisor, without a supervisor.
- Selection of several rows, at most 50, with "select all" on what is shown.

**Status:** Unassigned · Assigned · In progress · Executed. The last two are the labels of P-55.

**Attention marks** (proposed wording):

| Case | Text |
| --- | --- |
| No supervisor yet | Needs a supervisor |
| The supervisor's shift ended and nobody took over | Shift ended: choose a supervisor |
| The supervisor's account is off, or moved to another terminal | Supervisor not available |

**Actions**

- *Assign* or *Change supervisor* for one ship.
- *Hand over* for several ships to one supervisor.
- There is no "remove supervisor": a ship can only be given to somebody else.
- Executed ships cannot be changed.
- The officer's choice stands until the end of that shift (when a ship comes more than one shift early: until the end of the shift in which its work started); then the shifts decide again. To keep the same person for one more shift, the officer chooses them again.

**The supervisor picker**

- Name, on shift or not, and how many open ships they have now.
- People on shift come first. Somebody who is not on shift may be chosen, with a warning that does not block.
- One supervisor may have several ships. There is no limit.

**States to design**

| State | What the user should understand |
| --- | --- |
| Nothing needs attention | Everything is covered; this is the normal state |
| No yard tasks | No container ship has a confirmed plan at this terminal |
| No supervisors | The terminal has no active supervisor account; the Port Admin creates them |
| A ship changed meanwhile (409) | Nothing was saved. Show the new data, then try again |
| One of the selected ships was just executed (409) | Nothing was saved, for any of the selected ships |
| The chosen supervisor became unavailable (422) | Choose somebody else |
| Hand-over saved | How many ships, and to whom |
| Read-only role, terminal not active, licence read-only | The usual patterns |
| Loading and error | The usual patterns |

A ship that is already In progress can be handed over, and stays In progress. Please make that clear in the confirmation, so the officer does not think the work restarts.

## P-64 Supervisor Shifts

This is almost the Schedule tab of P-43. Please reuse it.

**Content:** the shifts by day: date, shift, supervisors. Filters: from, to, supervisor, shift.

**Actions:** add a supervisor to a shift for one or more days · remove an entry of today or later.

**What differs from P-43**

- **Empty shifts matter.** A shift with nobody means a ship may be left without a supervisor. Please show empty shifts of the coming days clearly.
- **Several people on one shift** is allowed, but then the officer must choose for each ship. A small hint is useful.
- **The last supervisor of a shift that has yard work cannot be removed.** Message: add the replacement first.
- Shift times come from the Port Admin (P-62) and are the same for the whole port. They cannot be edited here. The demo port has three: 00:00 to 08:00, 08:00 to 16:00, 16:00 to 00:00.

**States:** no shifts entered yet (say that the officer must assign every ship by hand) · past day, not editable · person already on that shift · person no longer active · read-only role · loading and error.

## Example to design with

A ship stays from 06:00 to 02:00 the next day.

| Time | On shift | P-63 shows |
| --- | --- | --- |
| Before arrival | Ali | Ali · Automatic · Assigned |
| 08:00 | Samir | Samir · Automatic · In progress |
| 16:00 | Mahmoud, Omar | Samir · **Shift ended: choose a supervisor** |
| 16:05 | The officer picks Omar | Omar · chosen by the officer · In progress |
| 00:00 | Ali | Ali · Automatic · In progress |

## Also touched

- **Menu, Container terminal section:** two new items, after P-49 or after P-50.
- **P-54 (tablet), nothing to change:** at a shift change the old supervisor sees the ship as "Overridden" for 24 hours. This can now happen every shift.

## What we need from you

1. The two pages, added to the Screens Specification with final numbers.
2. English and Arabic texts, right-to-left included.
3. The date you can deliver. The API is planned for Sprint 5 (built, not merged yet); the date of the screens is not set.

**Questions for you**

- Two pages, or one page with two tabs? We propose two, because different roles edit them. P-43 and P-44 are split the same way.
- Do you want a card for "ships that need a supervisor" on the home dashboard (P-17)? It is not planned now.

**Rules:** approved by the Backend lead on 2026-12-30. A message that reaches the officer without opening the page comes later, with notifications (P5-N1).
