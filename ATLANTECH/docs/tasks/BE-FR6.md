# BE-FR6 · Frontend requests for Sprint 6

| | |
| --- | --- |
| Status | In review |
| Sprint · feature | Sprint 6 · FT-08 (plans list), FT-03 (user filters), FT-09 (demo data) |
| Owner | Marwan |
| Branch | `feature/BE-FR6-frontend-requests` here · `contracts/BE-FR6` in PortHub |
| Depends on | P4-L1, P5-O4 (merged) |
| Unblocks | FE-062 (P-39), the P-36 departure button, P-23 |

## 1. What is asked

Frontend message "what we still need for Sprint 6" (2027-01-01), five items.

| # | Request | Decision (the lead, 2027-01-01) |
| --- | --- | --- |
| 1 | `GET /operational-plans`, with filters and paging | Built here. No roadmap task covered the list |
| 2 | Regenerate with the real AI worker | AI Team: project-ai PR #109. Nothing to build here |
| 3 | A seeded request whose departure succeeds | Built here |
| 4 | An endpoint that writes a terminal's cargo types | **Not built.** Only non-container ships need cargo lines, and non-container terminals are future work (FW-05) |
| 5 | `terminal_id` filter on `GET /users` | Built here, with `role`, which P-23 also asks for |

**Done when:**

- [x] P-39 can list plans by status, vessel, terminal and period; a terminal role sees only its terminal's plans.
- [x] On a fresh demo database one request departs at the first try.
- [x] `GET /users` filters by the role and the terminal of the active role.
- [x] OpenAPI 1.43.0; the drift test passes.

**Out of scope:** `GET /operational-plans/{id}` (P-40, FE-063, Sprint 7) · the progress of the tasks in the list.

## 2. Design

- **Ability:** `port-state.read`, as for the requests list. The screens name `PORT_STAFF`, `PORT_GM`, `TERMINAL_ADMIN` and `TERMINAL_OFFICER` for P-39; the other office roles can already read every request, so they can read the plans too.
- **Terminal** is the request's terminal. Its scope works as in P3-G4: own terminal only, 403 for another one.
- **Date filter:** `planned_from` and `planned_to` keep the plans whose time at the berth touches the period.
- **Berth and planned time** come from the newest `BERTH` component, so a re-plan (P5-O7) that adds one is shown without a change here.
- **Live updates:** `PLAN_CONFIRMED`, `PLAN_CANCELLED` (P4-L2) and `REQUEST_STATUS_CHANGED`. No new event.
- **Demo data:** Lotus Wave 221N, at DCT the day before, with its own pilot (`pilot.02`) and tug master (`tugmaster.02`), every task `DONE`. A departure can be recorded once: seed a fresh database to repeat it.

## 3. Progress log

- 2027-01-01: built; 94 tests of the affected files passed locally (list, users, demo plan, drift, module rules, cross-role access, plan confirmation). The full suite was not run locally: CI runs it on the PR.

## 4. Review

Not reviewed by a second person or agent.
