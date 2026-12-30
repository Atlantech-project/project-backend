# Hand-off to Frontend · Yard supervisor assignments and shifts

**To:** Frontend Team · **From:** Backend Team · **Tasks:** P5-M4, P5-M5 · **Draft, 2026-12-30**

> **Not published yet.** Both parts are built on Backend branches and wait for their merge: first P5-M4, then P5-M5 (shifts, `SHIFT_ENDED`, `at` and `on_shift`). Names may still change in review. Once merged, the OpenAPI file in PortHub is the contract, and this page is not.

## In short

- Two new pages in the Container terminal section, designed by UI/UX: **P-63 Yard Supervisor Assignments** and **P-64 Supervisor Shifts** (proposed numbers).
- Both need new FE tasks in the roadmap.
- P-64 can reuse `PilotSchedulePanel.vue`, as the Tug Masters page does.
- `ASSIGNMENT_CHANGED` will reach the terminal roles, and must refresh the new paths.
- Nothing breaks if you do nothing. Until P-63 exists, though, no office user can assign a yard supervisor from the web.

## Why

A container ship gets a yard task when its plan is confirmed. The ship cannot be recorded as departed until a supervisor reports that task as executed. With one supervisor on shift the system assigns; with several the officer chooses.

## Pages and access

| Page | Proposed path | Edits | Read-only |
| --- | --- | --- | --- |
| P-63 | `/terminal/supervisor-assignments` | `TERMINAL_OFFICER` | `TERMINAL_ADMIN` |
| P-64 | `/terminal/supervisor-shifts` | `TERMINAL_ADMIN` | `TERMINAL_OFFICER` |

New abilities in the role matrix: `terminal-ops.assign` (officer) and `supervisor-roster.manage` (admin). Both roles read with `port-state.read`. The `{terminal}` in every path is the user's own terminal; another one answers 403.

## Endpoints

| Method and path (under `/api/v1/terminals/{terminal}`) | Page | From |
| --- | --- | --- |
| `GET /operations-tasks` | P-63 | P5-M4 |
| `GET /supervisors` | P-63 and P-64 | P5-M4 |
| `POST /supervisor-assignments` | P-63 | P5-M4 |
| `GET /supervisor-schedules` | P-64 | P5-M5 |
| `POST /supervisor-schedules` | P-64 | P5-M5 |
| `DELETE /supervisor-schedules/{schedule}` | P-64 | P5-M5 |

Shifts come from the existing `GET /api/v1/port-shifts`. Lists use the usual `page`, `per_page` and `meta`.

### List of yard tasks

`GET /operations-tasks?state=open&supervisor_user_id=41&page=1`. `state` is `open` (default) or `done`. `unassigned` is `1` (nobody on the task) or `0`. **Leave out a filter that is not set:** an empty one (`supervisor_user_id=`) is refused with 422.

```json
{
  "id": 5012,
  "version": "2026-12-29T18:20:00.123456Z",
  "status": "STARTED",
  "vessel": { "id": 310, "name": "MSC Aurora" },
  "berth": { "id": 12, "code": "B12" },
  "planned_start": "2026-12-30T04:00:00.000000Z",
  "planned_end": "2026-12-31T00:00:00.000000Z",
  "berthing_request_id": 1550,
  "operational_plan_id": 77,
  "supervisor": { "id": 41, "name": "Ali Fathy", "is_available": true },
  "assigned_by": null,
  "assigned_at": "2026-12-29T18:20:00.000000Z",
  "attention": null
}
```

- `status`: `UNASSIGNED` · `ASSIGNED` · `STARTED` · `DONE`.
- `supervisor` is null when nobody is assigned.
- `supervisor` set and `assigned_by` null: the system assigned them. Otherwise `assigned_by` is `{ id, name }` of the officer.
- `attention`: null · `UNASSIGNED` · `SUPERVISOR_UNAVAILABLE` · `SHIFT_ENDED` (the last one comes with P5-M5). Treat an unknown value as "needs attention".

### Supervisors to choose from

`GET /supervisors` returns `id`, `name`, `is_active`, `open_tasks`.

With P5-M5 it also takes `at=<time>` (default now) and returns `on_shift` for that time. For a ship that has not started and whose start is ahead, send its `planned_start` as `at`.

Somebody with `on_shift: false` may be chosen. Show a warning and do not block.

### Assign, change, hand over

One call for all three:

```json
POST /supervisor-assignments
{
  "supervisor_user_id": 42,
  "tasks": [
    { "id": 5012, "version": "2026-12-29T18:20:00.123456Z" },
    { "id": 5020, "version": "2026-12-30T07:41:10.000001Z" }
  ]
}
```

- 1 to 50 tasks. 200 returns every task you sent, in the same order and in the list shape, with its current version.
- **All or nothing.** If one task is refused, none is saved.
- Hand over a whole shift: filter by the old supervisor, select all, send the list. More than 50 needs more than one call.
- A `STARTED` task can be moved and stays `STARTED`.
- With P5-M5, the officer's choice stands until the end of the shift it was made for (a ship that comes more than one shift early: until the end of the shift in which its work started); then the shifts decide again. To keep the present supervisor for one more shift, the officer chooses them again, so let the picker accept the same person.
- There is no call to remove a supervisor.

| Answer | When | What to do |
| --- | --- | --- |
| 409 `VERSION_CONFLICT` | A task changed meanwhile. `current` names the first one | Reload the list, keep the chosen supervisor, let the user retry |
| 409 `errors.terminal_tasks.done` | A task was just executed | Reload the list |
| 409 `errors.terminal_tasks.not_open` | The plan was cancelled or completed | Reload the list |
| 409 `errors.terminals.terminal_inactive` | The terminal is not active | Show the message |
| 422 on `supervisor_user_id`: `errors.terminal_tasks.supervisor_unavailable` | The account is off, has another role, or is of another terminal | Reload the picker |
| 422 on `tasks.N.id` | Not a yard task of this terminal | Reload the list |

The status can change without a new `version`: a report from the tablet does not touch it. So a task shown as `STARTED` may already be `DONE` on the server.

`Idempotency-Key` is not needed: the web uses a session. A second click with the old versions answers 409 and changes nothing.

### Shifts

The same shapes and rules as `pilot-schedules`:

- `GET`: `from` and `to` required, at most 62 days; `user_id`, `port_shift_id` optional.
- `POST`: `{ "entries": [ { "user_id", "shift_date", "port_shift_id" } ] }`, 1 to 100, all or none. Errors are on `entries.N.*` with the existing keys `errors.schedules.past_date`, `person_unavailable`, `shift_inactive`, `duplicate`.
- `DELETE`: 204. **New:** 409 `errors.schedules.last_supervisor` when it is the last supervisor of a shift that has yard work.

What the existing panel does not cover, as we read `develop`:

- The paths contain the terminal id.
- The list of people is `GET /supervisors`.
- It does not show empty shifts, which this page needs. Work them out from the active shifts and the entries of the chosen days.
- It handles 422 on remove; the new refusal is a 409.

## Live updates

- `ASSIGNMENT_CHANGED` (CT-05) will also go to `TERMINAL_ADMIN` and `TERMINAL_OFFICER`, for their own terminal. `entity` is `plan_component`; extra fields `operational_plan_id` and `component_type` (`TERMINAL_OPS`).
- In `src/api/events.js` it refreshes `/operational-plans` and `/plan-components` today. The new data is under `/terminals/{id}/…`, so those paths must be added. The same goes for `PLAN_CONFIRMED` and `PLAN_CANCELLED`, which add and end yard tasks.
- **No event** tells that a task was started or executed, that a shift ended, or that the shifts were edited. Refetch P-63 when it opens and gets the focus again. While it stays open, a refresh every minute or so is enough: the server checks the shifts once a minute.

## Time

`planned_start`, `planned_end` and `assigned_at` are UTC. `shift_date` and the shift times are port-local; do not convert them. A shift with `ends_next_day` belongs to the day it starts on.

## Order

1. P5-M4: the list, the picker and the assignment. P-63 can be built on it, without `SHIFT_ENDED` and `on_shift`.
2. P5-M5: the shifts, then those two additions. It is merged after P5-M4.

Both are planned for Sprint 5. Both are built and neither is merged.

## What we need from you

1. FE tasks and a sprint for P-63 and P-64, after the UI/UX design.
2. **Question:** does one call per hand-over, all or nothing, with at most 50 ships fit your table selection?
3. **Question:** is a refresh on focus plus once a minute acceptable, or do you need an event for started and executed? That would be a change to CT-05.

**Rules:** approved by the Backend lead on 2026-12-30. The names and shapes above are final only when the OpenAPI file is published.
