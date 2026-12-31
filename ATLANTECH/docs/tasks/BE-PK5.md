# BE-PK5 · API readiness pack for FRR 6

| | |
| --- | --- |
| Status | Done (PortHub PR #113 merged into `main` and PR #145 here, 2026-12-31) |
| Phase / package | Readiness packs |
| Sprint · feature | Sprint 5 · FT-13 Integration, quality and release |
| Owner | Marwan |
| Branch | `docs/sprint5-close` here · `contracts/sprint5-readiness` in PortHub (the packs) |
| Depends on | BE-PK4 (Done) · every Sprint 5 backend task (all merged, `5755a46`) |
| Blocked by | nothing |
| Unblocks | PL-FRR6 · BE-PK6 |

## 1. What is asked

The endpoints, examples, demo data, live events and known gaps of what the Backend built in Sprint 5, for FRR 6 (CT-23, `roadmap/roadmap-tasks.json`).

**Done when:**

- [x] `contracts/readiness/FT-07.md` covers the entry window (P4-J1 to P4-J4); `FT-08.md` and `FT-09.md` are new.
- [x] Every example is a real response from `develop` `5755a46`, error bodies in the CT-01 shape.
- [x] Event names match CT-05 and CT-06; every AI-triggering endpoint names its mock scenario (CT-19).
- [x] Anything not yet true is under Known gaps.
- [x] Endpoints, message keys, events, scenarios and abilities compared with the contracts by a script. The `contract-checker` agent was not run.
- [x] The lead approved the packs and the PortHub PR is merged.

**Out of scope:** the features of Sprint 6 listed under Known gaps · the release (PL-REL5).

## 2. How it was made

- The examples were recorded as in BE-PK4: a temporary listener on `RequestHandled` in `tests/TestCase.php` wrote 602 requests and responses of 318 feature tests to a scratch folder. The listener was removed and is not committed.
- The same PRs close the sprint: the contract copies (OpenAPI 1.41.0, `error-codes.md` v1.13, CT-05 v1.2, CT-17 v1.0.3 with `schema.sql`, CT-20 v1.2, role matrix v1.5), DEC-66, the requirements and state machines, and the status of every Sprint 5 task file.

## 3. Open points for the lead

| # | Point | Proposed |
| --- | --- | --- |
| 1 | CT-20 v1.2 (P4-K2: `versions[]`, `factors[]`, `run.reason_code`, `?version_no=`) and CT-05 v1.2 (terminal roles receive `ASSIGNMENT_CHANGED`) describe what is already merged | Approved by the lead, 2026-12-31 |
| 2 | `confirmed_window_id` in `part1-result` (P4-J3 Q5) | Done 2026-12-31: CT-20 v1.3, OpenAPI 1.42.0 |
| 3 | The seeded plan of Nile Pearl has no yard task, so its departure is always refused with `yard_open` | Done 2026-12-31: `DemoPlanSeeder` adds a `TERMINAL_OPS` component without a supervisor. A database seeded before keeps its old plan |

## 4. Progress log

- 2026-12-31: packs and closing documents written.
- 2026-12-31: approved by the lead; PortHub #113 and PR #145 merged. Points 2 and 3 of section 3 built the same day; packs updated.

## 5. Review

Not reviewed by a second person or agent.
