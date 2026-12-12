# BE-PK4 · API readiness pack for FRR 5

| | |
| --- | --- |
| Status | Done (PortHub PR #104 merged into `main` 2026-12-12; plan in PR #119) |
| Phase / package | Readiness packs |
| Sprint · feature | Sprint 4 · FT-13 Integration, quality and release |
| Effort (plan) | 0.5 |
| Owner | Marwan (taken over from Menna, 2026-12-12) |
| Branch | `feature/BE-PK4-frr5-readiness` here (plan only) · `feature/BE-PK4-frr5-readiness` in PortHub (the packs) |
| Depends on | BE-PK3 (FT-04, FT-05 packs on PortHub `main`, `970ecbc`) · the Sprint 4 FT-06 and FT-07 tasks (all merged, see section 2) |
| Blocked by | nothing |
| Unblocks | PL-FRR5 · BE-PK5 |

## 1. What is asked

"Prepare the API readiness pack for the features handed off at FRR 5: the endpoints, examples, demo data, live events and known gaps (CT-23). Done when the pack is ready before FRR 5" (`roadmap/roadmap-tasks.json:4880-4888`).

FRR 5 hands to Frontend and Mobile what the Backend built in Sprint 4: **FT-06 Berthing requests and BAPLIE** and the first part of **FT-07 Customs approval and entry window (AI Part 1)** (Q1).

**Done when:**

- [x] `contracts/readiness/FT-06.md` and `contracts/readiness/FT-07.md` follow the CT-23 template (`contracts/readiness/TEMPLATE.md`).
- [x] Every example is a real response from `develop` (captured from the feature tests), error bodies in the CT-01 shape.
- [x] Event names match CT-05 exactly; every AI-triggering endpoint names its mock scenario (CT-19).
- [x] Anything not yet true is under Known gaps.
- [x] `contract-checker`: no Blocker, or the mismatch is a Known gap.
- [x] The lead approved the packs and the PortHub PR is merged (#104, 2026-12-12) and the PortHub PR is merged, before FRR 5.

**Out of scope:** building the missing pieces listed under Known gaps (P3-H2 matching, seed data) · FT-07 entry-window results (Sprint 5) · the release itself (PL-REL4).

## 2. Sources read

| Source | What it says for this task |
| --- | --- |
| `docs/reference/split/contracts/CT-23.md`, PortHub `contracts/readiness/TEMPLATE.md` | The pack lines and the checklist |
| `.claude/skills/api-readiness-pack/SKILL.md` | How each line is collected |
| PortHub `contracts/readiness/FT-05.md` (BE-PK3) | Format and wording used last time |
| `roadmap/roadmap-tasks.json` (sprint 4, team BE) | FT-06: P3-G3, P3-G4, P3-H1 to P3-H5, P3-H7, P3-H8 · FT-07: P3-I2 to P3-I7 |
| Plan files on `develop` `45c8692` | Every Sprint 4 task Done or merged, except P3-H2 (header reader merged, matching not built) |
| `php artisan route:list` on `develop` | 18 FT-06 routes, 2 FT-07 routes (section 3) |
| PortHub `contracts/realtime-sse.md` (CT-05 v1.0) | The SSE events |
| PortHub `contracts/error-codes.md` (CT-01 v1.7) | 23 FT-06 message keys are not in the catalogue (Q3) |
| `database/seeders/` | No seeder creates berthing requests, BAPLIE files or manifest lines (Q4) |

## 3. Design

No endpoint, data or behaviour change in this repository. Two new PortHub files.

| Pack | Endpoints |
| --- | --- |
| FT-06 | `berthing-requests` list, create, show, edit, preliminary-approval, return, resubmit, reject, cancel, containers · `baplie-files` upload, list, show, issues, withdraw · `vessels/{vessel}` show, edit |
| FT-07 | `POST berthing-requests/{id}/customs-approval` (202, `part1_run`) · `GET /api/v1/events` (SSE) |

**Examples:** a temporary listener on `RequestHandled`, added in `tests/Pest.php` only for the capture run, writes each request and response of the FT-06 and FT-07 feature tests to a scratch file; one example per endpoint and status is kept. The listener is removed and never committed (same approach as BE-PK1).

## 4. Steps

| # | Step | Mode | Why this mode |
| --- | --- | --- | --- |
| 1 | Capture the examples from the feature tests on `develop` | A | Read-only run, nothing committed |
| 2 | Write `FT-06.md` and `FT-07.md` in PortHub | C | The skill sets mode C; the lead reviews before it is shared |
| 3 | `contract-checker` on both packs; fix or list as Known gaps | B | Mechanical comparison |
| 4 | After approval: PortHub PR, then `team-handoff` | B | Same as earlier packs |

### Tests

None: no code.

## 5. Other teams

**Needed from other teams:** nothing.

**This task changes something other teams use:**

| Team | What changes | Where it is published |
| --- | --- | --- |
| Frontend · Mobile · QA | What they review at FRR 5 | `contracts/readiness/FT-06.md`, `FT-07.md` |

## 6. Impact on other backend work

BE-PK5 starts from these packs' Known gaps.

## 7. Conflicts and risks

| Finding | Sources that disagree | Proposed resolution | Decided by |
| --- | --- | --- | --- |
| P3-H2 matching not built: `berthing_request_id` is still required on upload | FR-BQ-02 (DEC-64) vs `develop` | Known gap in FT-06; the pack documents the current required field | Q2 |
| 23 FT-06 message keys are not in the error catalogue | CT-01 catalogue vs `lang/en/errors.php` | Add them to `error-codes.md` (v1.8) in the same PortHub PR | Q3 |
| No demo seed for requests, BAPLIE files or manifest lines | CT-23 "Seed data" line vs `database/seeders/` | Known gap; examples come from the feature tests on a test database | Q4 |
| No dev server | CT-23 vs DEC-47 | Stated in the pack, as in FT-05 | Plan |

## 8. Open questions

| # | Question | Proposed answer | Answered by / date |
| --- | --- | --- | --- |
| Q1 | Which features does FRR 5 cover? | FT-06 in full (Sprint 3 G1/G2 and Sprint 4 G3/G4/H1-H8) and FT-07 as far as built (customs approval, SSE) | Marwan, 2026-12-12 (as proposed) |
| Q2 | P3-H2 matching: build it before the packs, or ship the packs with it as a Known gap? | Known gap now; the pack is updated when the matching merges | Marwan, 2026-12-12 (as proposed) |
| Q3 | Add the 23 missing FT-06 keys to `error-codes.md` in this task? | Yes, in the same PortHub PR (CT-01 v1.8) | Marwan, 2026-12-12 (as proposed) |
| Q4 | Demo seed for FT-06 (requests in each status, BAPLIE files) in this task? | No: Known gap, separate small task before the demo | Marwan, 2026-12-12 (as proposed) |

## 9. Progress log

- 2026-12-12 · Plan drafted by Marwan's session after the Sprint 4 review; questions Q1-Q4 open, proposed answers applied to the drafts.
- 2026-12-12 · Full suite on `develop` `45c8692`: 2187 passed.
- 2026-12-12 · Step 1: temporary `RequestHandled` listener in `tests/Pest.php` (removed, not committed); FT-06/FT-07 feature tests 370 passed; 456 request/response pairs captured.
- 2026-12-12 · Step 2: PortHub `contracts/readiness/FT-06.md`, `FT-07.md` written; `error-codes.md` v1.8 with the 23 FT-06 keys (Q3). Local commit on PortHub `feature/BE-PK4-frr5-readiness`, not pushed.
- 2026-12-12 · Step 3 (in place of `contract-checker`, not loaded in this session): the 89 endpoint and status pairs shown are all in OpenAPI 1.27.0; every `errors.*` key in the packs is in the catalogue; every event name is in CT-05 (`WINDOWS_FOUND` is in CT-19 and the C-06 schema). No mismatch.
- 2026-12-12 · The lead approved the packs and Q1-Q4 as proposed; both branches pushed, PRs opened.

## 10. Review
