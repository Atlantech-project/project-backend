# BE-LK1 · Lookups for the berthing request form (P-35)

| | |
| --- | --- |
| Status | In review |
| Phase / package | Phase 3 · G Berthing requests (follow-up of P3-G1) |
| Sprint · feature | Sprint 4 · FT-06 Berthing request and BAPLIE |
| Effort (plan) | 0.5 day |
| Branch | `feature/BE-LK1-request-form-lookups` |
| Depends on | P3-G1 (merged) · P3-H7 (merged) |
| Blocked by | nothing |
| Unblocks | Frontend FE-055 (P-35 create and edit) |

## 1. What is asked

The Frontend request "lookups for P-35 Berthing Request Form" (2026-12-12, OpenAPI 1.28.0). `POST /berthing-requests`
needs `vessel.vessel_type_id`, `cargo[].cargo_type_id` and the vessel's particulars, and the API has no way to list
vessel types or cargo types, or to find a stored vessel. The form cannot offer valid choices without guessing ids.

**Done when:**

- [ ] `GET /vessel-types` lists the vessel types ordered by code.
- [ ] `GET /cargo-types` lists the cargo types ordered by code, each with `terminal_ids` (the terminals that handle it)
      and `is_dangerous`; filter `terminal_id`.
- [ ] `GET /vessels` lists stored vessels, filtered by `imo_number` (exact) or `q` (start of the IMO number, or part of
      the name or call sign), each row the `Vessel` schema.
- [ ] The demo port seeds `terminal_cargo_types`, so a non-container request can be created on the demo data.
- [ ] OpenAPI 1.29.0 has the three paths; the drift test and Spectral pass.

**Out of scope:** an endpoint that writes a terminal's cargo types (P-27 terminal form; a gap, section 7) ·
`equipment_cargo_compatibilities` (P2-F4 Q3 gap) · the Vue page (FE-055).

## 2. Sources read

| Source | Section / ID | What it says for this task |
| --- | --- | --- |
| Frontend request (Telegram, 2026-12-12) | P-35 lookups | The three endpoints and their shapes |
| `routes/api.php` | port-state.read group | Only `GET /vessels/{vessel}` exists; no type lists |
| `StoreBerthingRequestRequest` | rules | `vessel` block required in full even for a known IMO (P3-G1 Q2); `vessel_type_id` exists-checked |
| `BerthingRequestService::assertFitsVesselAndTerminal` | | Non-container vessel: `cargo` required; each cargo type must be in `terminal_cargo_types` of the terminal |
| `docs/tasks/P2-F4.md` | Q3 | "Gap: nothing writes `terminal_cargo_types`" |
| `RolePermissions` | | `berthing-requests.manage` is held only by PORT_STAFF, which also holds `port-state.read` |
| `EnsureLicenseAllowsWrite` | | Reads always pass in every licence mode |
| `ReferenceListRequest`, `PageRequest` | | Every reference list is paged (CT-01), `per_page` up to 100 |
| PortHub `contracts/db/reference-seed.json` | vessel_types, cargo_types | 6 vessel types, 7 cargo types; no terminal cargo types (they are per port) |

## 3. Design

### Endpoints

| Method and path | Role(s) and scope | Request | Success | Errors (code) |
| --- | --- | --- | --- | --- |
| `GET /api/v1/vessel-types` | `port-state.read` | `page`, `per_page` | 200 page of `{id, code, name}` ordered by code | 401 · 403 · 422 |
| `GET /api/v1/cargo-types` | `port-state.read` | `page`, `per_page` | 200 page of `{id, code, name, category, imdg_class, terminal_ids}` ordered by code | 401 · 403 · 422 |
| `GET /api/v1/vessels` | `port-state.read` | `page`, `per_page`, `imo_number`, `q` | 200 page of `Vessel` ordered by name, then id | 401 · 403 · 422 |

### Data

- Read only: `vessel_types`, `cargo_types`, `terminal_cargo_types`, `vessels`. No migration.
- Demo seed: `damietta-demo-port.json` gets a top-level `terminal_cargo_types` map (terminal code → cargo type codes);
  `DemoPortSeeder` inserts the missing pairs.

### Behaviour

- Reads: no version token, no audit row, allowed in every licence mode. No terminal scope (vessels and types belong
  to no terminal).

## 4. Steps

| # | Step | Mode | Why this mode |
| --- | --- | --- | --- |
| 1 | Controllers, resources, request, routes | B | Same pattern as the other reference lists |
| 2 | Demo seed of terminal cargo types | B | Demo data only |
| 3 | Tests, OpenAPI 1.29.0, PortHub copy | B | |

### Tests

| Test | Covers |
| --- | --- |
| `tests/Feature/MasterData/RequestFormLookupsTest.php` | The three lists, filters, `terminal_ids`, 401/403/422, every licence mode |
| `tests/Feature/Seeders/DemoPortStructureTest.php` | Demo terminal cargo types |

## 5. Other teams

**This task changes something other teams use:**

| Team | What changes | Where it is published |
| --- | --- | --- |
| Frontend | Three new read endpoints | OpenAPI 1.29.0, FT-06 pack |

## 6. Impact on other backend work

None; reads only.

## 7. Conflicts and risks

| Finding | Sources that disagree | Proposed resolution | Decided by |
| --- | --- | --- | --- |
| The Frontend asks for unpaged type lists | Request vs CT-01 and every other reference list | Paged like the others; `per_page=100` returns all rows in one call | Q1 |
| Nothing writes `terminal_cargo_types`, so outside the tests every cargo line is refused with `cargo_type_not_handled` and a non-container request cannot be created | P2-F4 Q3 gap vs P3-G1 rule | Seed the demo terminals now (Q4); the write endpoint is its own task | Q4, Q5 |
| The request says the API ignores the sent particulars of a stored vessel | Request vs `StoreBerthingRequestRequest` | They are ignored but still required and validated: the form sends the stored values it read | Told to the Frontend |

## 8. Open questions

| # | Question | Answer | Answered by / date |
| --- | --- | --- | --- |
| Q1 | Paged or not? Recommended: paged, as every reference list | As proposed | Marwan, 2026-12-12 |
| Q2 | Ability? Recommended: `port-state.read` only; every holder of `berthing-requests.manage` already has it | As proposed | Marwan, 2026-12-12 |
| Q3 | `terminal_ids` on cargo types or `cargo_type_ids` on terminals? Recommended: on cargo types, as the Frontend prefers; all terminals, active or not (the form already knows `is_active`) | As proposed | Marwan, 2026-12-12 |
| Q4 | Demo terminal cargo types? Recommended: DCT, DIPCO: CONTAINERS · DCHC: CONTAINERS, GENERAL, BREAK_BULK · GENCARGO: GENERAL, BREAK_BULK · DRYBULK, GRAIN: DRY_BULK · LIQBULK: LIQUID_BULK, LNG · RORO: RO_RO | As proposed | Marwan, 2026-12-12 |
| Q5 | Who adds the endpoint that writes a terminal's cargo types? Recommended: a separate task on the P-27 terminal form | As proposed | Marwan, 2026-12-12 |

## 9. Progress log

- 2026-12-12: plan written from the Frontend request; analysis found the `terminal_cargo_types` gap.
- 2026-12-12: built as proposed. `VesselLookupController` (three reads), `VesselIndexRequest`, five resources;
  `DemoPortSeeder` now loads the reference rows first and seeds 12 terminal cargo type pairs. OpenAPI 1.29.0, Spectral
  clean. `RequestFormLookupsTest` and the demo seeder tests: 72 passed. PortHub: OpenAPI copy and the FT-06 pack
  (rows, real examples from the demo seed, two known gaps). `--parallel` cannot run this suite: every process runs
  `migrate:fresh` on the one `atlantech_testing` database.
- 2026-12-12: Frontend Sprint 5 note, item 1b: `GET /cargo-types` filter `terminal_id` (only the types that terminal
  handles; an unknown terminal is 422) and `is_dangerous` (true when `imdg_class` is set). OpenAPI stays 1.29.0.
  Lookup tests: 15 passed.

## 10. Review
