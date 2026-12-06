# DEC-64 · Vessel call sign required and carrier voyage number on berthing requests

| | |
| --- | --- |
| Status | **Done** (merged in PR #104, 2026-12-06; AI Team approval in PortHub #89) |
| Phase / package | Phase 3 Berthing and BAPLIE · G/H (prerequisite of P3-H2) |
| Sprint · feature | Sprint 4 · FT-06 BAPLIE (prerequisite) |
| Effort (plan) | 1 day |
| Branch | `feature/DEC-64-call-sign-voyage` (from `docs/DEC-64-baplie-voyage-match`, which carries the synced references) |
| Depends on | DEC-64 record: PortHub #85 (open) · references sync: backend #99 (open) · P3-G1 (merged) · P3-H7 (merged) · P3-H1 (merged, #98) |
| Blocked by | nothing (PortHub #85 and backend #99 should merge first or together) |
| Unblocks | P3-H2 (Menna: auto-match by vessel + voyage) · DEC-29 G-01 onward-vessel lookup (later) · Frontend vessel and berthing request forms |

## 1. What is asked

DEC-64 changes how a BAPLIE file finds its berthing request: by the vessel (IMO number, else call sign) and the carrier voyage number, not by IMO and ETA. This task builds the data the match needs; the match itself is P3-H2.

**Done when:**

- [ ] `vessels.call_sign` is NOT NULL and indexed; a vessel cannot be created without it (`POST /berthing-requests` with a new IMO answers 422 on `vessel.call_sign` when it is missing).
- [ ] `berthing_requests.carrier_voyage_number` exists (VARCHAR(17), nullable for rows created before this task), with an index on (`vessel_id`, `carrier_voyage_number`).
- [ ] `POST /berthing-requests` requires `carrier_voyage_number`; it is stored trimmed and upper-case (Q3) and returned by the resource.
- [ ] Two open requests of the same vessel cannot have the same voyage, on create and on edit: 409 `CONFLICT` with detail `voyage_taken` and a `REJECTED_ATTEMPT` audit row (Q5); a closed request (COMPLETED, REJECTED, CANCELLED, PLAN_CANCELLED) does not count.
- [ ] `PATCH /berthing-requests/{id}` can change the voyage while the request is editable (Q4).
- [ ] The BAPLIE worker account `r_edi` can no longer update `vessels.call_sign` (it keeps `flag_state`).
- [ ] Staff who can edit vessels can correct the call sign via `PATCH /vessels/{id}`; it can never be emptied (Q2).
- [ ] OpenAPI, `schema.sql`, CT-12, CT-15 and `ai/table-ownership.md` match the code (PortHub PR).
- [ ] Full suite green, Pint clean.

**Out of scope:** reading the BAPLIE header and matching (P3-H2, Menna); the onward-vessel columns of DEC-29 G-01 (wait for a real BAPLIE); EXTERNAL (EGMSW) intake of the voyage (future adapter); the Frontend form fields (Frontend Team).

## 2. Sources read

| Source | Section / ID | What it says for this task |
| --- | --- | --- |
| `decisions/ATLANTECH_Decisions.md:2027-2052` | DEC-64 (Closed) | Match by vessel (IMO, else call sign) + carrier voyage; `carrier_voyage_number` required on create, nullable for old rows, unique among a vessel's open requests; `vessels.call_sign` NOT NULL, the worker no longer fills it, a different call sign in the file is a WARNING |
| `decisions/ATLANTECH_Decisions.md:1100` | DEC-29 G-01 (narrowed) | No onward ETA column; onward vessel from 3.1.1 `TDT+30` later |
| `decisions/ATLANTECH_Decisions.md:305` | DEC-08 grants | `w_edi` may update `vessels.call_sign`, `flag_state` only when NULL — changes with this task |
| `requirements/Functional Requirements.md:211` | FR-BQ-02 | Auto-match by vessel + voyage (updated) |
| `requirements/Functional Requirements.md:237,251` | FR-BR-02, FR-BQ-13 | Vessel found or created by IMO; vessel particulars edited by staff |
| `backend/atlantech_backend_tasks.md:118` | P3-H2 | Auto-match by vessel (IMO, else call sign) and carrier voyage number |
| `contracts/ATLANTECH_Contracts.md:797,810,839` | CT-12 | `vessel_fields_filled: ["call_sign"]`; `staged_payload.vessel` has IMO, name, call sign; worker fills only NULL `call_sign` and `flag_state` — to change |
| `contracts/ATLANTECH_Contracts.md:1056` | CT-15 | `vessels`: AI fills NULL `call_sign`, `flag_state` — to change |
| `contracts/ai/table-ownership.md:64,152` | CT-15 table | Same rule — to change |
| `database/migrations/2026_10_28_100022_create_vessels_table.php:25` | `vessels.call_sign` | `string(10)->nullable()` |
| `database/grants/workers.sql:406` | `r_edi` grant | `GRANT UPDATE (call_sign, flag_state) ON vessels` |
| `app/Modules/Berthing/Services/BerthingRequestService.php:71-95,107-160` | create / update | Writes run with the vessel locked (`VesselRegistry::transactionWithVessel`, `lockForUpdate`), so a per-vessel uniqueness check there is race-free |
| `app/Modules/Baplie/Services/BaplieUploadService.php:30-35` | P3-H1 | Same closed-status list (COMPLETED, REJECTED, CANCELLED, PLAN_CANCELLED) as "open" |
| `reports/BAPLIE matching with sample files.md` (outside the app) | Research | Voyage in all 13 sample messages, IMO in 1, call sign in 7; EDIFACT voyage is an..17 |

## 3. Design

### Endpoints

| Method and path | Role(s) and scope | Request | Success | Errors (code) |
| --- | --- | --- | --- | --- |
| `POST /api/v1/berthing-requests` (changed) | as today (P3-G1) | + `carrier_voyage_number` required (string, 1–17); `vessel.call_sign` required (string, 1–10) | 201, resource has `carrier_voyage_number` | 422 `VALIDATION_FAILED` on `carrier_voyage_number` (missing, too long) and `vessel.call_sign` (missing); 409 `CONFLICT` `voyage_taken` |
| `PATCH /api/v1/berthing-requests/{id}` (changed) | as today | `carrier_voyage_number` optional (`sometimes`, not nullable) | 200 | 409 `CONFLICT` `voyage_taken`; 409 as today after approval |
| `GET /api/v1/berthing-requests[/{id}]` (changed) | as today | optional filter `carrier_voyage_number` (Q6) | resource has `carrier_voyage_number` | — |
| `PATCH /api/v1/vessels/{id}` (changed) | as today (P3-H7) | `call_sign` changeable, not nullable (Q2) | 200 | 422 |

### Data

- `vessels.call_sign`: VARCHAR(10) NOT NULL, new index `idx_vessel_call_sign`. Owner Backend; the AI no longer writes it (CT-15 change, AI review pending).
- `berthing_requests.carrier_voyage_number`: VARCHAR(17) NULL, index `idx_br_vessel_voyage` (`vessel_id`, `carrier_voyage_number`). Owner Backend.
- Migrations: one new migration (no edit of the old ones). If any vessel has a NULL call sign, the migration behaves as Q1 decides.
- Enums: none.
- Rule in code (the database cannot express "unique among open requests"): under the vessel lock, refuse a second open request with the same voyage.

### Behaviour

- Write chain unchanged (P3-G1, P3-H7).
- The voyage check runs inside the existing transaction, after the vessel lock (create: `transactionWithVessel`; update: `lockForUpdate` on the vessel), so two parallel creates for one vessel cannot both pass.
- Audit: the new column is part of the request's created/updated rows. A taken voyage is refused after rollback with a `REJECTED_ATTEMPT` row (`voyage_taken`), like `vessel_has_open_request`.
- Licence mode: unchanged.
- Events: none.

## 4. Steps

| # | Step | Mode | Why this mode |
| --- | --- | --- | --- |
| 1 | Migration: `call_sign` NOT NULL + index (stops with the list of vessels without one, Q1), `carrier_voyage_number` + index; factories (`VesselFactory` call sign, `BerthingRequestFactory` voyage) | C | Schema change; you approve before it runs |
| 2 | `workers.sql`: drop `call_sign` from the `r_edi` grant; `WorkerGrantsTest` | C | Changes an AI worker's rights (AI review pending) |
| 3 | Vessel rules: `vessel.call_sign` required on create; `VesselRules` (not nullable) and `VesselService` (call sign leaves `FILLED_ONCE`, Q2); `VesselRegistry` comment (call sign set only by the Backend) | B | Rule text, small |
| 4 | Berthing request: `carrier_voyage_number` in `BerthingRequestRules::perCall()` (required on create, `sometimes` on update), trim + upper-case (Q3), model fillable, resource, list filter `carrier_voyage_number` (Q6), lang key `voyage_taken` | B | Mechanical |
| 5 | `BerthingRequestService`: the open-request voyage check on create and update | E | Core rule under the lock you must be able to explain |
| 6 | Tests: update the existing tests that create vessels without a call sign; new tests below | B | Mechanical plus listed cases |
| 7 | OpenAPI (`openapi-sync`), version bump | B | Generated from the code |
| 8 | PortHub PR: `schema.sql` (generator), OpenAPI publish, CT-12 (no call-sign fill; mismatch WARNING; `staged_payload` carries `voyage_number` and `loading_voyage_numbers`), CT-15 and `table-ownership.md` | C | Approved contracts change (`contract-change`) |
| 9 | Handoffs: Menna (P3-H2), Mariam (H1 note), AI, Frontend, QA | C | You send them |

### Tests

| Test | Covers |
| --- | --- |
| Create with a new IMO and no `vessel.call_sign` → 422 | call sign required |
| Create without `carrier_voyage_number` → 422; with 18 characters → 422 | voyage required, length |
| Create stores ` 123e45 ` as `123E45` and returns it | normalisation (Q3) |
| Second open request, same vessel, same voyage → 409 `voyage_taken` + `REJECTED_ATTEMPT` row; same voyage after the first is CANCELLED → 201 | uniqueness among open requests |
| Same voyage on another vessel → 201 | scope of uniqueness |
| PATCH to a voyage taken by another open request of the vessel → 409; to a free one → 200 | update path |
| `r_edi` cannot `UPDATE vessels SET call_sign` | grant |
| Vessel PATCH changes a set call sign → 200; `call_sign: null` → 422 | edit rule (Q2) |
| List filter `carrier_voyage_number` returns only that voyage | Q6 |
| Migration with a NULL call sign stops and names the vessel | migration (Q1) |

## 5. Other teams

**Needed from other teams:**

| Team | What | Contract / task | Status |
| --- | --- | --- | --- |
| AI Team | Review: the worker stops filling `call_sign`, reads the voyage into `staged_payload` | CT-12, CT-15, AI-030 | Approved by the AI Team, PortHub #89 (2026-12-06): CT-11 v1.3, CT-12 v1.2, CT-15 v1.2 |

**This task changes something other teams use:**

| Team | What changes | Where it is published |
| --- | --- | --- |
| Frontend | Berthing request form: new required "Voyage number"; vessel block: call sign required; vessel edit per Q2 | OpenAPI (CT-02) |
| AI | `r_edi` loses UPDATE on `vessels.call_sign`; CT-12 fill rule removed | `schema.sql` (CT-17), CT-12, CT-15 |
| QA | New 422 cases; seed vessels need call signs | OpenAPI, readiness pack later |
| Backend (Menna, P3-H2) | Columns and index to match on | this PR |

Contract artefacts in the PortHub PR: OpenAPI (CT-02) · `schema.sql` (CT-17). No SSE, status or mock changes.

## 6. Impact on other backend work

- P3-H2 builds on `vessels.call_sign` and `berthing_requests.carrier_voyage_number` and their indexes.
- P3-H1 needs no change: it still takes a selected request; P3-H2 makes the request optional.
- P3-H7 vessel edit: the fill-once rule for `call_sign` changes (Q2).
- Every test or seeder that creates a vessel must give a call sign.

## 7. Conflicts and risks

| Finding | Sources that disagree | Proposed resolution | Decided by |
| --- | --- | --- | --- |
| CT-12 and CT-15 still say the worker fills NULL `call_sign` | DEC-64 vs `ATLANTECH_Contracts.md:797,839,1056`, `table-ownership.md:64,152` | Update both in the PortHub PR (step 8) | DEC-64 |
| Fill-once makes a mistyped call sign permanent once it is required | `VesselService.php:19` vs DEC-64 (3) | Call sign becomes editable (Q2) | Lead, 2026-12-05 |
| Existing databases (demo, testing) may hold vessels with NULL call sign | migration `…100022…:25` | Migration stops and names them (Q1) | Lead, 2026-12-05 |
| The decisions copy and the docs branch include PortHub #84 (CT-07 v1.2, Proposed) | `Code Notes` ahead of PortHub `main` | Leave; it lands with #84 | — |

## 8. Open questions

| # | Question | Answer | Answered by / date |
| --- | --- | --- | --- |
| Q1 | A vessel with a NULL call sign when the migration runs: stop the migration with a clear message (recommended: no production data yet), or fill a placeholder? | Stop the migration with a clear message naming the vessels. | Marwan · 2026-12-05 |
| Q2 | Editing the call sign after creation: allow staff who can edit vessels to correct it (recommended: the worker no longer writes it, so no clash), or keep fill-once? | Allow corrections by staff who can edit vessels; never empty. | Marwan · 2026-12-05 |
| Q3 | Voyage format: trim and upper-case, 1–17 characters, no other limit (recommended)? | Trim and upper-case, 1–17 characters, no other rule. | Marwan · 2026-12-05 |
| Q4 | Voyage editable only while the request is editable (SUBMITTED, NEEDS_REVISION), like the other per-call fields (recommended)? | Editable only in SUBMITTED and NEEDS_REVISION. | Marwan · 2026-12-05 |
| Q5 | A taken voyage: 422 on the field, `voyage_taken` (recommended, like `trip_number_taken`), or 409 CONFLICT? | 409 CONFLICT with detail `voyage_taken` and a REJECTED_ATTEMPT audit row, like `vessel_has_open_request`. | Marwan · 2026-12-05 |
| Q6 | Add a `carrier_voyage_number` filter to the request list (recommended: staff search by voyage, and it helps P3-H2's manual selection)? | Yes, add the list filter. | Marwan · 2026-12-05 |
| Q7 | Anything you know about this task that the documents don't say? | Nothing to add. | Marwan · 2026-12-05 |

## 9. Progress log

- 2026-12-06 · Step 1 (C, approved): migration `2026_12_06_100000_alter_vessels_and_berthing_requests_for_baplie_match` (call sign NOT NULL + `idx_vessel_call_sign`, stops on a NULL call sign; `carrier_voyage_number` + `idx_br_vessel_voyage`), factories fill both, `ContractsSchemaTest` last-migration name. Full suite 1861/1882: the 15 expected failures are API creates and a database rule case that send a vessel without a call sign (steps 3 and 6), plus `VesselApiTest` fill-once (step 3, Q2); `ReferenceDataSeederTest` (vessel_types 7) passes alone, a leftover of the failing runs.
- 2026-12-06 · Step 2 (C, approved): `r_edi` keeps UPDATE on `vessels.flag_state` only; `WorkerGrantsTest` expects that, its version-token case updates `flag_state`, and a new case proves `call_sign` is denied. 17/17. AI review pending (CT-15).
- 2026-12-06 · Step 3 (B): `vessel.call_sign` required on `POST /berthing-requests`; `call_sign` fillable and written only by the Backend (`Vessel`, `VesselRegistry`), editable but never empty on `PUT /vessels/{id}` (`VesselRules`, `VesselService`: only `flag_state` stays fill-once, Q2). Tests: `VesselApiTest` follows the new rule; the create body and the database-rule vessel row carry a call sign. Vessel, berthing and database-rule tests 261/261.
- 2026-12-06 · Step 4 (B): `carrier_voyage_number` required (max 17) on create, optional on `PUT`, upper-cased before validation (`BerthingRequestRules::normaliseVoyage`, Q3); fillable, a per-call attribute, in `BerthingRequestResource`, and an exact `carrier_voyage_number` list filter (any case).
- 2026-12-06 · Step 5 (E → done in this session at the lead's word "finish all steps back to back"): under the vessel lock, create and edit refuse with 409 CONFLICT `voyage_taken` when another open request of the vessel holds the voyage number (closed statuses free it), audited as REJECTED_ATTEMPT after the rollback; the service also takes `carrier_voyage_number` as a per-call attribute. Lang key `errors.berthing_requests.voyage_taken`.
- 2026-12-06 · Step 6 (B): create tests (missing or long call sign and voyage → 422, normalisation, 409 `voyage_taken` with its audit row, freed after CANCELLED, another vessel allowed; each body gets its own voyage number), edit test (409, upper case, freed by a closed request, 422), list test (filter, field, 422). Berthing and MasterData 581/581.
- 2026-12-06 · Step 7 (B): OpenAPI 1.23.0: `carrier_voyage_number` in `BerthingRequest` and both bodies (required on create), `vessel.call_sign` required, `Vessel.call_sign` not nullable, list filter, 409 `voyage_taken` on create and edit, vessel edit text (call sign corrected, never emptied). API tests 154/154.
- 2026-12-06 · Step 8 (C, at the lead's word to finish all steps; awaiting the lead's review): PortHub `feature/DEC-64-contracts` (on `docs/DEC-64-baplie-voyage-match`, PR #85), commit 9c984b6, local only: `schema.sql` regenerated, OpenAPI 1.23.0 published, CT-12 v1.2 (no `call_sign` fill, mismatch WARNING, `staged_payload.vessel.voyage_number` and `loading_voyage_numbers`), CT-15 v1.2, `ai/table-ownership.md` and the DEC grant table. AI review pending.
- 2026-12-06 · Step 9 (C): handoffs to Menna, Mariam, the AI, Frontend and QA teams finalised (`PUT` for both edits, OpenAPI 1.23.0, the contracts branch); not sent yet, the lead sends them.
- 2026-12-06 · Full suite after steps 1–7: 1892/1892, Pint clean.
- 2026-12-06 · Merged: #99, #104 (backend), PortHub #85, #88. AI Team review answered in PortHub #89 (C222 rule, placeholders, `CALL_SIGN_MISMATCH`, example `[]`, CT-11 v1.3, DEC-64 point 5 for D.17A, FR-BQ-05 corrected); Rashwan merged it, so CT-11 v1.3, CT-12 v1.2 and CT-15 v1.2 are Approved. Open: the unused `r_edi` grant on `vessels.flag_state` (raised separately). Status Done.

## 10. Review
