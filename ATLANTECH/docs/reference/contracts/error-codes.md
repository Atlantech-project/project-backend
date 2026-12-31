# CT-01 · Error code catalogue

| | |
| --- | --- |
| Version | v1.13 |
| Status | Approved |
| Owner | Backend Team |
| Reviewers | Frontend Team · Mobile Team, critical changes only ([README](README.md)) |
| Approved by | Marwan (Backend lead), 2026-10-30. Adopted without team review (DEC-57) |
| Rules | [`api-conventions.md`](api-conventions.md), section 6 |

Every stable error code the port API returns. A code, its HTTP status and its `message_key` never change once approved.

A new code is added in the PR of the task that introduces it, with a minor version bump ([`README.md`](README.md)).

## Codes

- `code` is UPPER_SNAKE.
- `message_key` is `errors.<lower_snake code>`.
- `type` is `https://atlantech.io/errors/<kebab-code>`.
- A reserved code is defined but not returned yet.

| `code` | `message_key` | Status | Meaning | Introduced by |
| --- | --- | --- | --- | --- |
| `BAD_REQUEST` | `errors.bad_request` | 400 | Any other client error the framework raises (for example 413, 415), or a web sign-in from an origin that is not allowed | P1-A2 |
| `UNAUTHENTICATED` | `errors.unauthenticated` | 401 | Not signed in, session ended, or wrong credentials | P1-A2 |
| `FORBIDDEN` | `errors.forbidden` | 403 | Signed in, but the role or terminal scope does not allow this | P1-A2 |
| `ACCOUNT_DISABLED` | `errors.account_disabled` | 403 | The account is deactivated | P1-A2 |
| `DEVICE_REVOKED` | `errors.device_revoked` | 403 | Mobile sign-in from a device the Port Admin revoked; no token is issued (DEC-60) | P1-C3 |
| `PASSWORD_CHANGE_REQUIRED` | `errors.password_change_required` | 403 | The user must change their password before anything else | P1-A2 |
| `NOT_FOUND` | `errors.not_found` | 404 | The record or address does not exist | P1-A2 |
| `METHOD_NOT_ALLOWED` | `errors.method_not_allowed` | 405 | Wrong method; the `Allow` header lists the valid ones | P1-A2 |
| `VERSION_CONFLICT` | `errors.version_conflict` | 409 | The version token is stale; the body carries `current` | P1-A2 |
| `CONFLICT` | `errors.conflict` | 409 | A business rule refuses the change in the record's current state; `message_key` is then the feature key that says which (below), and `errors.conflict` only for a write that lost a race | P2-E1, BE-ERR1 |
| `RESOURCE_UNAVAILABLE` | `errors.resource_unavailable` | 409 | A berth, tug or pilot is not available for the job (DEC-32). The body lists each one in `resources`, as `{ "type": "BERTH" \| "TUG" \| "PILOT", "id" }`, and never names the vessel that holds it | P4-L1 |
| `SESSION_EXPIRED` | `errors.session_expired` | 419 | CSRF token missing or stale on a web request; fetch a new CSRF cookie and retry | P1-C1 |
| `VALIDATION_FAILED` | `errors.validation_failed` | 422 | The data is not valid; the body carries `errors` | P1-A2 |
| `IDEMPOTENCY_KEY_REUSED` | `errors.idempotency_key_reused` | 422 | The `Idempotency-Key` was already used with a different request (body, path or method) | P1-A2 |
| `PLAN_LIMIT_EXCEEDED` | `errors.plan_limit_exceeded` | 422 | The write would exceed a plan limit: active users (P2-E1, FR-AC-09); terminals and berths stay reserved until P2-D5 (DEC-54) | P1-A2 |
| `LICENSE_READ_ONLY` | `errors.license_read_only` | 423 | Reserved: the licence is read-only, so writes are blocked (DEC-54) | P1-A2 |
| `APP_UPDATE_REQUIRED` | `errors.app_update_required` | 426 | The mobile app is older than the port's minimum; the body carries `min_app_version` | P1-A2 |
| `TOO_MANY_ATTEMPTS` | `errors.too_many_attempts` | 429 | Sign-in and password-change throttling; carries `Retry-After` | P1-A2 |
| `SERVER_ERROR` | `errors.server_error` | 500 | Unexpected failure, with no details | P1-A2 |
| `SERVICE_UNAVAILABLE` | `errors.service_unavailable` | 503 | Temporarily unavailable; may carry `Retry-After` | P1-A2 |

## Feature-specific keys

These are message keys, not codes. They give a more specific message under one of the codes above, in the form `errors.<area>.<name>`.

| Key | Used under | Meaning | Introduced by |
| --- | --- | --- | --- |
| `errors.auth.invalid_credentials` | `UNAUTHENTICATED`, as the text of `detail` | The username or password is incorrect | P1-C1 |
| `errors.users.cannot_deactivate_self` | `CONFLICT`, as the text of `detail` | A user cannot deactivate their own account | P2-E1 |
| `errors.users.last_port_admin` | `CONFLICT`, as the text of `detail` | At least one active Port Admin must remain (FR-AC-12) | P2-E1 |
| `errors.terminals.terminal_inactive` | `CONFLICT`, as the text of `detail` | A terminal-scoped user cannot change an inactive terminal's data | P2-F2 |
| `errors.berths.terminal_in_use` | `CONFLICT`, as the text of `detail` | A terminal cannot be removed from a berth while safety constraints or recommendations use the pair | P2-F2 |
| `errors.berths.terminal_inactive` | `VALIDATION_FAILED`, in `errors` | A berth cannot get a new link to an inactive terminal | P2-F2 |
| `errors.berths.datum_mismatch` | `VALIDATION_FAILED`, in `errors` | The berth depth datum must match the navigation channel's | P2-F2 |
| `errors.berths.loa_exceeds_length` | `VALIDATION_FAILED`, in `errors` | The maximum vessel LOA cannot be longer than the berth | P2-F2 |
| `errors.tug_masters.tug_taken` | `VALIDATION_FAILED`, in `errors.tugboat_id` | The tug already has a tug master; one tug master per tug (FR-MD-08) | P2-F3 |
| `errors.port_shifts.overlap` | `VALIDATION_FAILED`, in `errors.start_time` | The shift overlaps another active shift (back-to-back is allowed) | P2-F3 |
| `errors.port_shifts.in_use` | `CONFLICT`, as the text of `detail` | Schedule entries dated today or later (port time) use the shift, so its times cannot change and it cannot be deactivated | P2-F3 |
| `errors.pilot_rank_limits.order` | `VALIDATION_FAILED`, in `errors.max_vessel_loa` | A more senior rank must be allowed at least the LOA of a more junior rank (FIRST ≥ SECOND ≥ THIRD, null = no limit) | P2-F3 |
| `errors.schedules.past_date` | `VALIDATION_FAILED`, in `errors` (`entries.N.shift_date`, or `shift_date` on delete) | A schedule date before today in port time | P2-F3 |
| `errors.schedules.person_unavailable` | `VALIDATION_FAILED`, in `errors.entries.N.user_id` | The person is inactive or no longer holds the role: pilot, tug master, or supervisor of this terminal | P2-F3, P5-M5 |
| `errors.schedules.shift_inactive` | `VALIDATION_FAILED`, in `errors.entries.N.port_shift_id` | The shift is not active | P2-F3 |
| `errors.schedules.duplicate` | `VALIDATION_FAILED`, in `errors.entries.N.shift_date` | The person is already on this shift on this date, or the entry repeats in the batch | P2-F3 |
| `errors.schedules.last_supervisor` | `CONFLICT`, as `message_key` | The only supervisor of a shift that has yard work cannot be removed; add another one first | P5-M5 |
| `errors.berthing_requests.illegal_transition` | `CONFLICT`, as the text of `detail` | The request's status does not allow this action (SM-4), for example customs approval of a request that is not `PRELIMINARY_APPROVED` | P3-G2, P3-I7 |
| `errors.berthing_requests.manifest_incomplete` | `VALIDATION_FAILED`, in `errors.manifest` | Customs approval is refused while a line of the request's ACTIVE BAPLIE file has no full or empty status or no port of discharge (AIBD-035, CT-12) | P3-H8, P3-I7 |
| `errors.vessels.imo_check_digit` | `VALIDATION_FAILED`, in `errors.vessel.imo_number` | The IMO number must be 7 digits with a correct check digit | P3-G1 |
| `errors.vessels.already_set` | `VALIDATION_FAILED`, in `errors.<field>` | A vessel value already recorded (for example `flag_state`) cannot be changed | P3-H7 |
| `errors.vessels.beam_not_below_loa` | `VALIDATION_FAILED`, in `errors.beam` | The beam must be less than the length overall | P3-H7 |
| `errors.berthing_requests.not_editable` | `CONFLICT`, as the text of `detail` | A request can be edited only before preliminary approval | P3-G3 |
| `errors.berthing_requests.net_tonnage_required` | `VALIDATION_FAILED`, in `errors.vessel.net_tonnage` | Preliminary approval needs the vessel net tonnage | P3-G3 |
| `errors.berthing_requests.moulded_depth_required` | `VALIDATION_FAILED`, in `errors.vessel.moulded_depth` | Preliminary approval needs the vessel moulded depth | P3-G3 |
| `errors.berthing_requests.terminal_inactive` | `VALIDATION_FAILED`, in `errors.requested_terminal_id` | A request cannot be created for, or moved to, an inactive terminal | P3-G1, P3-G3 |
| `errors.berthing_requests.trip_number_taken` | `VALIDATION_FAILED`, in `errors.egmsw_trip_number` | Another request already uses this EGMSW trip number | P3-G1, P3-G3 |
| `errors.berthing_requests.cargo_required` | `VALIDATION_FAILED`, in `errors.cargo` | A vessel that is not a container ship needs at least one cargo line | P3-G1 |
| `errors.berthing_requests.cargo_line_duplicate` | `VALIDATION_FAILED`, in `errors.cargo.*.cargo_type_id` | Each cargo type appears once per operation | P3-G1 |
| `errors.berthing_requests.cargo_type_not_handled` | `VALIDATION_FAILED`, in `errors.cargo.*.cargo_type_id` | The requested terminal does not handle this cargo type | P3-G1 |
| `errors.berthing_requests.loading_count_not_container` | `VALIDATION_FAILED`, in `errors.loading_container_count` | A loading container count is only for a container ship | P3-G1 |
| `errors.berthing_requests.arrival_draft_exceeds_max` | `VALIDATION_FAILED`, in `errors.arrival_draft` | The arrival draft cannot be deeper than the vessel maximum draft | P3-G1 |
| `errors.berthing_requests.eta_too_old` | `VALIDATION_FAILED`, in `errors.requested_eta` | The requested arrival time is too far in the past | P3-G1, P3-G3 |
| `errors.berthing_requests.vessel_has_open_request` | `CONFLICT`, as the text of `detail` | The vessel already has an open request with an arrival time within `:hours` hours (a port setting) of this one | P3-G1, P3-G3 |
| `errors.berthing_requests.voyage_taken` | `CONFLICT`, as the text of `detail` | The vessel already has an open request with this carrier voyage number (DEC-64) | DEC-64 |
| `errors.berthing_requests.reason_required` | `VALIDATION_FAILED`, in `errors.reason` | Return, reject and cancel need a reason | P3-G2, P3-G3 |
| `errors.berthing_requests.reason_too_long` | `VALIDATION_FAILED`, in `errors.reason` | The reason cannot be longer than 500 characters | P3-G2, P3-G3 |
| `errors.berthing_requests.tasks_open` | `CONFLICT`, as `message_key` | The departure is refused: at least one task of the plan is not `DONE` | P5-O4 |
| `errors.berthing_requests.yard_open` | `CONFLICT`, as `message_key` | The departure is refused: the yard work of a container ship at a container terminal is not finished | P5-O4 |
| `errors.entry_windows.not_latest_result` | `CONFLICT`, as `message_key` | The window or the proposal is not from the latest Part 1 run of the request | P4-J3, P4-J4 |
| `errors.entry_windows.not_open` | `CONFLICT`, as `message_key` | The proposal is no longer `PROPOSED` | P4-J3, P4-J4 |
| `errors.entry_windows.window_passed` | `CONFLICT`, as `message_key` | The window has already ended; recompute | P4-J3 |
| `errors.entry_windows.forecast_outdated` | `CONFLICT`, as `message_key` | A newer usable forecast exists, or the one behind the window is too old; recompute (DEC-03) | P4-J3 |
| `errors.entry_windows.plan_confirmed` | `CONFLICT`, as `message_key` | The entry window cannot be reopened while a plan is confirmed | P4-J4 |
| `errors.entry_windows.solve_running` | `CONFLICT`, as `message_key` | The entry window cannot be reopened while a solve of this request is queued or running | P4-J4 |
| `errors.recommendations.plan_confirmed` | `CONFLICT`, as `message_key` | The plan is already confirmed, so no new recommendation can be asked for and no second plan confirmed. Cancel the plan or use a delay re-plan | P4-K3, P4-L1 |
| `errors.recommendations.regeneration_pending` | `CONFLICT`, as `message_key` | A solve for this request is already waiting or running | P4-K3 |
| `errors.recommendations.not_confirmable` | `CONFLICT`, as `message_key` | The newest version was invalidated or rejected, so there is nothing to confirm; ask for a new recommendation | P4-L1 |
| `errors.recommendations.not_reviewed` | `CONFLICT`, as `message_key` | This user has not read the current version yet. Reading the recommendation records it (FR-PL-01, FR-RC-12) | P4-L1 |
| `errors.recommendations.option_incomplete` | `CONFLICT`, as `message_key` | The option has no pilot | P4-L1 |
| `errors.recommendations.option_expired` | `CONFLICT`, as `message_key` | The option starts in the past | P4-L1 |
| `errors.recommendations.option_not_in_version` | `VALIDATION_FAILED`, in `errors.recommendation_option_id` | The option is not one of the current version | P4-L1 |
| `errors.terminal_tasks.supervisor_unavailable` | `VALIDATION_FAILED`, in `errors.supervisor_user_id` | The person is not an active supervisor of this terminal | P5-M4 |
| `errors.terminal_tasks.done` | `CONFLICT`, as `message_key` | The yard work of at least one listed ship is `DONE`, so its supervisor cannot be changed | P5-M4 |
| `errors.terminal_tasks.not_open` | `CONFLICT`, as `message_key` | The plan of at least one listed ship was cancelled or completed | P5-M4 |
| `errors.baplie_files.duplicate_file` | `CONFLICT`, as the text of `detail` | The same file was already uploaded for this request | P3-H1 |
| `errors.baplie_files.parse_pending` | `CONFLICT`, as the text of `detail` | Another file of this request still waits for its parse result | P3-H1 |
| `errors.baplie_files.request_closed` | `VALIDATION_FAILED`, in `errors.berthing_request_id` | A file cannot be uploaded for a closed request | P3-H1 |
| `errors.baplie_files.already_withdrawn` | `VALIDATION_FAILED`, in `errors.status` | The file was already withdrawn | P3-H5 |
| `errors.baplie_files.used_by_plan` | `CONFLICT`, as the text of `detail` | A confirmed plan used this file; cancel the plan first | P3-H5 |
| `errors.baplie_files.no_matching_request` | `VALIDATION_FAILED`, in `errors.berthing_request_id` | An upload without a request id: no open request of the file's vessel (IMO number, else call sign) has one of the file's voyages (FR-BQ-02, DEC-64) | P3-H2 |
| `errors.baplie_files.several_matching_requests` | `VALIDATION_FAILED`, in `errors.berthing_request_id` | An upload without a request id: more than one open request matches; staff choose the request | P3-H2 |

## Change log

| Version | Date | Change |
| --- | --- | --- |
| v1.13 | 2026-12-31 | Added 12 feature keys in use on `develop`: `errors.berthing_requests.tasks_open` and `yard_open` (P5-O4), six `errors.entry_windows.*` (P4-J3, P4-J4), three `errors.terminal_tasks.*` (P5-M4) and `errors.schedules.last_supervisor` (P5-M5). No code, status or existing key changes |
| v1.12 | 2026-12-30 | Added `RESOURCE_UNAVAILABLE` 409 with `resources[]` (DEC-32), and five feature keys `errors.recommendations.*`, returned when a plan is confirmed (P4-L1). `plan_confirmed` is now returned there too. No existing code, status or key changes |
| v1.11 | 2026-12-29 | Added the feature keys `errors.recommendations.plan_confirmed` and `errors.recommendations.regeneration_pending`, returned by the regenerate endpoint (P4-K3). No code, status or existing key changes |
| v1.10 | 2026-12-12 | `CONFLICT` sends the feature key of the refusing rule as `message_key`; the row said `detail` held it, while the code sent English text (BE-ERR1). No key added or renamed |
| v1.9 | 2026-12-12 | Added `errors.baplie_files.no_matching_request` and `errors.baplie_files.several_matching_requests`, returned by the BAPLIE auto-match (P3-H2). No code, status or existing key changes |
| v1.8 | 2026-12-12 | Added the 23 feature keys of FT-06 already in use on `develop` (`errors.vessels.*`, `errors.berthing_requests.*`, `errors.baplie_files.*`; P3-G1, P3-G2, P3-G3, P3-H1, P3-H5, P3-H7, DEC-64), for the FT-06 readiness pack (BE-PK4). No code, status or existing key changes |
| v1.7 | 2026-12-12 | Added the feature keys `errors.berthing_requests.illegal_transition` and `errors.berthing_requests.manifest_incomplete`, returned by customs approval (P3-I7; P3-G2, P3-H8). No code, status or existing key changes |
| v1.6 | 2026-11-26 | Added the feature keys of P2-F2 (`errors.terminals.*`, `errors.berths.*`, in use on `develop` since PR #76) and P2-F3 (`errors.tug_masters.*`, `errors.port_shifts.*`, `errors.pilot_rank_limits.*`, `errors.schedules.*`). No code, status or existing key changes |
| v1.5 | 2026-11-21 | Added `CONFLICT` 409 and the keys `errors.users.cannot_deactivate_self`, `errors.users.last_port_admin` (P2-E1). `PLAN_LIMIT_EXCEEDED` is now returned for the active-user limit; the other plan limits stay reserved |
| v1.4 | 2026-11-06 | `IDEMPOTENCY_KEY_REUSED` also covers another path or method under the same key (IDEMP-01). `SERVICE_UNAVAILABLE` (503, `Retry-After`) is now also returned while the first request with the same key still runs; its row already allowed `Retry-After`. Wording only, code, status and key unchanged |
| v1.3 | 2026-11-06 | Added `DEVICE_REVOKED` 403, introduced by P1-C3 (DEC-60, CT-04 v1.2) |
| v1.2 | 2026-10-30 | 429 also covers password-change throttling (P1-C2) |
| v1.1 | 2026-10-30 | Review rule: Frontend and Mobile review critical changes only; QA tests and does not review |
| v1.0 | 2026-10-30 | First version: 17 codes, matching `ErrorCode` on `develop` (P1-A2, P1-C1) |
