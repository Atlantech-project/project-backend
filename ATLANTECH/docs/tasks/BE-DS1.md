# BE-DS1 · Demo berthing requests and BAPLIE manifest

| | |
| --- | --- |
| Status | In review |
| Phase / package | Phase 3 · demo data (follow-up of P1-B6 and FT-06) |
| Sprint · feature | Sprint 4 · FT-06 Berthing request and BAPLIE |
| Effort (plan) | 0.5 day |
| Branch | `feature/BE-DS1-demo-berthing-seed` (on top of BE-ERR1, which is on top of BE-LK1) |
| Depends on | BE-LK1 (demo terminal cargo types) · P3-H8 (manifest gate, merged) |
| Blocked by | nothing |
| Unblocks | Frontend P-34, P-36, P-31, P-33 on a fresh demo backend |

## 1. What is asked

Frontend Sprint 5 note, item 4: the demo seeders create no berthing requests and no BAPLIE files, so P-34 (list), P-36
(details), P-31 (BAPLIE files) and P-33 (containers) show empty pages. Asked: requests in SUBMITTED, NEEDS_REVISION,
PRELIMINARY_APPROVED and CUSTOMS_APPROVED, one with a parsed ACTIVE BAPLIE file whose manifest has a line with no
full/empty value, so the manifest gate can be shown.

**Done when:**

- [ ] `DemoBerthingSeeder` (behind `SEED_DEMO_PORT`, run by `DatabaseSeeder` after the other demo seeders) writes four
      requests by `port.staff`, one per status, each with the status history of its path.
- [ ] The PRELIMINARY_APPROVED request has an ACTIVE, PARSED file, a DONE parse run and six manifest lines, one with
      `full_empty` null: its customs approval is refused with `errors.berthing_requests.manifest_incomplete`.
- [ ] The NEEDS_REVISION request is a bulk carrier with a dry bulk cargo line on the GRAIN terminal (uses the BE-LK1
      demo terminal cargo types) and a return reason.
- [ ] A second run adds nothing.

**Out of scope:** a Part 1 run for the CUSTOMS_APPROVED request (it shows as waiting for its entry window) · the stored
BAPLIE file itself (nothing reads it after the parse) · audit rows and SSE events for the seeded moves.

## 3. Design

| Request | Vessel (IMO) | Terminal | Voyage | Status path |
| --- | --- | --- | --- | --- |
| 1 | Delta Hope (9468293), container | DCT | 041E | SUBMITTED |
| 2 | Nile Grain (9317705), bulk carrier | GRAIN | 18N | SUBMITTED → NEEDS_REVISION (reason) |
| 3 | Med Star (9622150), container | DIPCO | 112W | SUBMITTED → PRELIMINARY_APPROVED; BAPLIE file of 6 containers, `CAIU5678902` without full/empty |
| 4 | Aurora Bay (9781011), container | DCHC | 07S | SUBMITTED → PRELIMINARY_APPROVED → CUSTOMS_APPROVED; no file (the gate passes) |

- Rows are written with the query builder: no model events, no audit, no AI jobs. ETAs count from the day of the run.
- IMO numbers and container numbers have valid check digits. A request already there for the same vessel and voyage
  is skipped.

### Tests

| Test | Covers |
| --- | --- |
| `tests/Feature/Seeders/DemoBerthingSeederTest.php` | Statuses and histories; list, file, containers and `MISSING` filter through the API; the gate refusal; second run |

## 8. Open questions

| # | Question | Answer | Answered by / date |
| --- | --- | --- | --- |
| Q1 | No Part 1 run for the CUSTOMS_APPROVED request? Recommended: none; a fake run would need AI result rows | As proposed | Marwan, 2026-12-12 |

## 9. Progress log

- 2026-12-12: built. The API checks in the test use a test PORT_STAFF user, because demo users must change their
  password first. Seeder tests: 4 passed.
