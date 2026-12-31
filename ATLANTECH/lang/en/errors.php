<?php

/*
|--------------------------------------------------------------------------
| Error messages (English)
|--------------------------------------------------------------------------
|
| One message per stable error code (App\Modules\Shared\Errors\ErrorCode, CT-01
| contracts/error-codes.md), keyed by the code in lower snake case. The text is
| the RFC 9457 "detail" when the thrower gives none. Feature-specific keys go
| in an area group: errors.<area>.<name>, e.g. 'berth' => ['loa_exceeds_length' => ...].
| Keys never change after CT-01 is approved; lang/ar follows with FR-GL-09.
|
*/

return [
    'validation_failed' => 'Some of the data you sent is not valid. Check the listed fields and try again.',
    'version_conflict' => 'This record was changed by another user. Reload it and apply your changes again.',
    'unauthenticated' => 'You are not signed in, or your session has expired. Sign in and try again.',
    'session_expired' => 'Your session security token has expired. Reload the page and try again.',
    'forbidden' => 'You do not have permission to do this.',
    'not_found' => 'The requested item was not found. It may have been removed.',
    'method_not_allowed' => 'This action is not supported at this address.',
    'account_disabled' => 'Your account has been disabled. Contact your port administrator.',
    'password_change_required' => 'You must change your password before you continue.',
    'device_revoked' => 'This device has been revoked by your port administrator. Contact your port administrator to use it again.',
    'app_update_required' => 'This version of the app is no longer supported. Update the app to continue.',
    'license_read_only' => 'The port license is read-only: you can view data, but changes are blocked. Contact your port administrator.',
    'plan_limit_exceeded' => 'This would exceed a limit of the port plan. Contact your port administrator.',
    'too_many_attempts' => 'Too many attempts. Wait a moment and try again.',
    'idempotency_key_reused' => 'This request key was already used for a different request. Send the request again with a new key.',
    'service_unavailable' => 'The service is temporarily unavailable. Try again in a few minutes.',
    'server_error' => 'Something went wrong on our side. Try again; if the problem continues, contact support.',
    'bad_request' => 'The request could not be processed. Check what you sent and try again.',
    'conflict' => 'This change conflicts with the current state of the record.',
    'resource_unavailable' => 'A berth, tug or pilot is not available for the requested time.',
    'auth' => [
        'invalid_credentials' => 'The username or password is incorrect.',
    ],
    'users' => [
        'cannot_deactivate_self' => 'You cannot deactivate your own account.',
        'last_port_admin' => 'At least one active Port Admin must remain.',
    ],
    'tug_masters' => [
        'tug_taken' => 'This tug already has a tug master. Unassign that tug master first.',
    ],
    'port_shifts' => [
        'overlap' => 'This shift overlaps another active shift.',
        'in_use' => 'Schedules from today on use this shift, so its times cannot change and it cannot be deactivated.',
    ],
    'pilot_rank_limits' => [
        'order' => 'A more senior rank must be allowed at least the vessel length allowed to a more junior rank.',
    ],
    'schedules' => [
        'past_date' => 'A schedule date cannot be before today in port time.',
        'person_unavailable' => 'This person is not active in this role.',
        'shift_inactive' => 'This shift is not active.',
        'duplicate' => 'This person is already on this shift on this date.',
        'last_supervisor' => 'This is the only supervisor of a shift that has yard work. Add another supervisor to the shift first.',
    ],
    'terminals' => [
        'terminal_inactive' => 'This terminal is inactive. Its data can be viewed but not changed.',
    ],
    'navigation_channels' => [
        'datum_mismatch' => 'The channel depth datum must match the depth datum of every berth.',
        'tide_datum_mismatch' => 'The channel depth datum must match the datum of the active tide constituent set.',
    ],
    'safety_constraints' => [
        'overlap' => 'This period overlaps another constraint of the same type and scope.',
        'berth_terminal_mismatch' => 'The berth does not belong to this terminal.',
        'terminal_inactive' => 'A safety constraint cannot be added to an inactive terminal.',
        'closed' => 'This constraint has expired and can no longer be changed.',
        'not_in_force' => 'Only a constraint in force can be closed. Edit an upcoming constraint instead.',
        'period_invalid' => 'The end must be after the start.',
        'end_in_past' => 'A constraint in force cannot end in the past.',
        'close_extends' => 'Closing cannot move the end later. Edit the constraint to extend it.',
        'terminal_required' => 'A constraint for a berth also needs the terminal the berth belongs to.',
        'active_fields_only' => 'This constraint is in force: only its end time can be changed. Close it and add a new one.',
        'percent_range' => 'A percentage cannot be more than 100.',
        'degrees_range' => 'An angle must be less than 360 degrees.',
    ],
    'tide_sets' => [
        'datum_mismatch' => 'The tide set datum must match the depth datum of the active navigation channel and of every berth.',
        'empty' => 'This tide set has no constituents and cannot be activated.',
    ],
    'port_settings' => [
        'invalid_int' => 'This setting needs a whole number.',
        'invalid_decimal' => 'This setting needs a number with at most 6 decimal places.',
        'invalid_bool' => 'This setting needs true or false.',
        'invalid_string' => 'This setting needs some text.',
        'invalid_json' => 'This setting needs a JSON object or list.',
        'too_long' => 'The value is too long.',
        'below_min' => 'The value is lower than the smallest allowed.',
        'above_max' => 'The value is higher than the largest allowed.',
        'app_version_format' => 'The app version must look like 1.2.3.',
        'window_not_multiple_of_step' => 'The minimum window must be a multiple of the time step.',
        'ttl_not_greater_than_timeout' => 'The validation result lifetime must be longer than the validation timeout.',
    ],
    'productivity_profiles' => [
        'overlap' => 'This period overlaps another profile of the same vessel type at this terminal.',
        'period_invalid' => 'The end date cannot be before the start date.',
    ],
    'equipment' => [
        'units_exceed_quantity' => 'Units in maintenance and blocked units together cannot exceed the quantity.',
        'not_container_terminal' => 'Equipment can only be managed on a container terminal.',
    ],
    'yard' => [
        'not_container_terminal' => 'A container yard can only be managed on a container terminal.',
        'zone_has_blocks' => 'This zone still has blocks. Delete its blocks first.',
        'run_in_progress' => 'A yard recommendation is running for this terminal. Try again when it has finished.',
        'slots_in_use' => 'Some slots that would be removed hold a container, are used by a recommendation or are blocked.',
        'slot_occupied' => 'A slot that holds a container cannot be blocked.',
        'stack_not_found' => 'This block has no slots in that bay and row.',
        'layout_too_large' => 'A block cannot have more than 5000 slots.',
    ],
    'berths' => [
        'terminal_in_use' => 'This terminal cannot be removed from the berth because safety constraints or recommendations use the pair.',
        'terminal_inactive' => 'A berth cannot be linked to an inactive terminal.',
        'datum_mismatch' => 'The berth depth datum must match the depth datum of the navigation channel.',
        'tide_datum_mismatch' => 'The berth depth datum must match the datum of the active tide constituent set.',
        'loa_exceeds_length' => 'The maximum vessel length cannot be longer than the berth.',
    ],
    'vessels' => [
        'imo_check_digit' => 'The IMO number must be 7 digits with a correct check digit.',
        'already_set' => 'This value is already recorded for the vessel and cannot be changed.',
        'beam_not_below_loa' => 'The beam must be less than the length overall.',
    ],
    'berthing_requests' => [
        'tasks_open' => 'The departure cannot be recorded: at least one task of this plan is not done.',
        'yard_open' => 'The departure cannot be recorded: the yard work of this container ship is not finished.',
        'not_editable' => 'A request can be edited only before preliminary approval.',
        'net_tonnage_required' => 'Enter the net tonnage of the vessel before approving the request.',
        'moulded_depth_required' => 'Enter the moulded depth of the vessel before approving the request.',
        'terminal_inactive' => 'A berthing request cannot be created for an inactive terminal.',
        'trip_number_taken' => 'Another berthing request already uses this EGMSW trip number.',
        'cargo_required' => 'Add at least one cargo line for a vessel that is not a container ship.',
        'cargo_line_duplicate' => 'Each cargo type can appear only once for each operation.',
        'cargo_type_not_handled' => 'The requested terminal does not handle this cargo type.',
        'loading_count_not_container' => 'A loading container count is allowed only for a container ship.',
        'arrival_draft_exceeds_max' => 'The arrival draft cannot be deeper than the maximum draft of the vessel.',
        'eta_too_old' => 'The requested arrival time is too far in the past.',
        'vessel_has_open_request' => 'This vessel already has an open berthing request with an arrival time within :hours hours of this one.',
        'voyage_taken' => 'This vessel already has an open berthing request with this carrier voyage number.',
        'illegal_transition' => 'This action is not allowed while the berthing request is in its current status.',
        'reason_required' => 'A reason is required for this change.',
        'reason_too_long' => 'The reason cannot be longer than 500 characters.',
        'manifest_incomplete' => 'Customs approval is blocked: at least one container line in the BAPLIE manifest has no full or empty status, or no port of discharge. Correct the manifest first.',
    ],
    'entry_windows' => [
        'not_latest_result' => 'A newer entry-window calculation exists. Reload the latest result.',
        'not_open' => 'These entry windows are no longer open for a decision. Reload the result.',
        'window_passed' => 'This window has already ended. Recompute to get new windows.',
        'forecast_outdated' => 'The weather data behind this window is no longer the latest usable forecast. Recompute to get new windows.',
        'plan_confirmed' => 'The plan of this berthing request is already confirmed. Cancel the plan before reopening the entry window.',
        'solve_running' => 'A recommendation for this berthing request is being calculated. Wait for its result, then reopen the entry window.',
    ],
    'recommendations' => [
        'plan_confirmed' => 'The plan of this berthing request is already confirmed. Cancel the plan or use a delay re-plan.',
        'not_confirmable' => 'This recommendation can no longer be confirmed. Request a new one.',
        'not_reviewed' => 'Open and review this recommendation before you confirm it.',
        'option_not_in_version' => 'The chosen option does not belong to the current recommendation.',
        'option_incomplete' => 'This option has no pilot, so it cannot be confirmed. Choose another option or request a new recommendation.',
        'option_expired' => 'The start time of this option has passed. Choose another option or request a new recommendation.',
        'regeneration_pending' => 'A new recommendation for this berthing request is already on its way. Wait for its result.',
    ],
    'terminal_tasks' => [
        'supervisor_unavailable' => 'This person is not an active supervisor of this terminal.',
        'done' => 'The yard work of at least one ship is already done, so its supervisor cannot be changed.',
        'not_open' => 'The plan of at least one ship was cancelled or completed, so its supervisor cannot be changed.',
    ],
    'sync' => [
        'token' => 'This sync token cannot be read. Fetch again without it.',
        'period_order' => 'The end of the period must be after its start.',
        'period_length' => 'The period cannot be longer than :days days.',
    ],
    'baplie_files' => [
        'duplicate_file' => 'This file was already uploaded for this berthing request.',
        'parse_pending' => 'Another BAPLIE file of this berthing request is still waiting for its parse result.',
        'request_closed' => 'A BAPLIE file cannot be uploaded for a closed berthing request.',
        'already_withdrawn' => 'This file was already withdrawn.',
        'used_by_plan' => 'A confirmed plan used this file. Cancel the plan first.',
        'no_matching_request' => 'No open berthing request matches the vessel and voyage in this file. Choose the request.',
        'several_matching_requests' => 'More than one open berthing request matches the vessel and voyage in this file. Choose the request.',
    ],
];
