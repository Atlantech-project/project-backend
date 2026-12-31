<?php

/*
|--------------------------------------------------------------------------
| Port API routes
|--------------------------------------------------------------------------
|
| Served under /api/v1 with the "api" middleware group (bootstrap/app.php).
| Conventions every route follows: CT-01 (contracts/api-conventions.md).
|
*/

use App\Modules\Access\Http\Controllers\AuthController;
use App\Modules\Access\Http\Controllers\MobileAuthController;
use App\Modules\Access\Http\Controllers\UserController;
use App\Modules\Access\Http\Controllers\UserDeviceController;
use App\Modules\Access\Http\Controllers\UserRoleController;
use App\Modules\Access\Http\Middleware\EnsureMobileHeaders;
use App\Modules\Baplie\Http\Controllers\BaplieFileController;
use App\Modules\Baplie\Http\Controllers\BerthingRequestContainerController;
use App\Modules\Berthing\Http\Controllers\BerthingRequestController;
use App\Modules\Dispatch\Http\Controllers\SupervisorAssignmentController;
use App\Modules\Dispatch\Http\Controllers\SupervisorScheduleController;
use App\Modules\Dispatch\Http\Controllers\TerminalSupervisorController;
use App\Modules\Dispatch\Http\Controllers\YardTaskController;
use App\Modules\Environment\Http\Controllers\TideConstituentSetController;
use App\Modules\Execution\Http\Controllers\DepartureController;
use App\Modules\Execution\Http\Controllers\SyncChangesController;
use App\Modules\Execution\Http\Controllers\SyncEventsController;
use App\Modules\MasterData\Http\Controllers\BerthController;
use App\Modules\MasterData\Http\Controllers\ConstraintTypeController;
use App\Modules\MasterData\Http\Controllers\EquipmentController;
use App\Modules\MasterData\Http\Controllers\EquipmentReferenceController;
use App\Modules\MasterData\Http\Controllers\NavigationChannelController;
use App\Modules\MasterData\Http\Controllers\PilotController;
use App\Modules\MasterData\Http\Controllers\PilotRankLimitController;
use App\Modules\MasterData\Http\Controllers\PilotScheduleController;
use App\Modules\MasterData\Http\Controllers\PortProfileController;
use App\Modules\MasterData\Http\Controllers\PortSettingController;
use App\Modules\MasterData\Http\Controllers\PortShiftController;
use App\Modules\MasterData\Http\Controllers\ProductivityProfileController;
use App\Modules\MasterData\Http\Controllers\SafetyConstraintController;
use App\Modules\MasterData\Http\Controllers\SystemInfoController;
use App\Modules\MasterData\Http\Controllers\TerminalController;
use App\Modules\MasterData\Http\Controllers\TugboatController;
use App\Modules\MasterData\Http\Controllers\TugMasterController;
use App\Modules\MasterData\Http\Controllers\TugMasterScheduleController;
use App\Modules\MasterData\Http\Controllers\VesselController;
use App\Modules\MasterData\Http\Controllers\VesselLookupController;
use App\Modules\Plan\Http\Controllers\ConfirmPlanController;
use App\Modules\Plan\Http\Controllers\OperationalPlanController;
use App\Modules\Realtime\Http\Controllers\BroadcastingAuthController;
use App\Modules\Realtime\Http\Controllers\EventStreamController;
use App\Modules\Recommendation\Http\Controllers\ConfirmEntryWindowController;
use App\Modules\Recommendation\Http\Controllers\CustomsApprovalController;
use App\Modules\Recommendation\Http\Controllers\EntryWindowRunController;
use App\Modules\Recommendation\Http\Controllers\Part1ResultController;
use App\Modules\Recommendation\Http\Controllers\RecommendationController;
use App\Modules\Recommendation\Http\Controllers\RegenerateRecommendationController;
use App\Modules\Recommendation\Http\Controllers\RejectEntryWindowsController;
use App\Modules\Shared\Http\Controllers\AuditLogController;
use App\Modules\Yard\Http\Controllers\ContainerYardController;
use App\Modules\Yard\Http\Controllers\YardBlockController;
use App\Modules\Yard\Http\Controllers\YardReferenceController;
use App\Modules\Yard\Http\Controllers\YardSlotController;
use App\Modules\Yard\Http\Controllers\YardZoneController;
use Illuminate\Support\Facades\Route;

Route::post('auth/login', [AuthController::class, 'login'])->name('auth.login');
Route::post('auth/mobile/login', [MobileAuthController::class, 'login'])
    ->middleware([EnsureMobileHeaders::class, 'app.version'])
    ->name('auth.mobile.login');
Route::get('system/info', SystemInfoController::class)->name('system.info');

Route::middleware('port.api')->group(function () {
    Route::get('auth/me', [AuthController::class, 'me'])->name('auth.me');
    Route::post('auth/change-password', [AuthController::class, 'changePassword'])->middleware('throttle:5,1')->name('auth.change-password');
    Route::post('auth/logout', [AuthController::class, 'logout'])->name('auth.logout');

    Route::get('audit-logs', [AuditLogController::class, 'index'])->middleware('ability:audit.read')->name('audit-logs.index');

    // The dashboard's live update stream (CT-05, DEC-05, P3-I4).
    Route::get('events', EventStreamController::class)->middleware('ability:events.read')->name('events.stream');

    // The signature that lets a tablet join its user's Reverb channel (CT-06, P5-N2). Exempt from Idempotency-Key.
    Route::post('broadcasting/auth', BroadcastingAuthController::class)->middleware('ability:tasks.own.read')->name('broadcasting.auth');

    // The field user's tasks and notifications (CT-07 section 4, P5-O1).
    Route::get('sync/changes', SyncChangesController::class)->middleware('ability:tasks.own.read')->name('sync.changes');
    // Mobile Outbox events and their history (CT-07 sections 1-3 and 5, P5-O2). `client_event_id` replaces Idempotency-Key.
    Route::post('sync/events', [SyncEventsController::class, 'store'])->middleware('ability:tasks.own.update')->name('sync.events.store');
    Route::get('sync/events', [SyncEventsController::class, 'index'])->middleware('ability:tasks.own.read')->name('sync.events.index');

    Route::middleware('ability:users.manage')->group(function () {
        Route::get('users', [UserController::class, 'index'])->name('users.index');
        Route::post('users', [UserController::class, 'store'])->name('users.store');
        Route::get('users/{user}', [UserController::class, 'show'])->name('users.show');
        Route::post('users/{user}/deactivate', [UserController::class, 'deactivate'])->middleware('version.token:user')->name('users.deactivate');
        Route::post('users/{user}/activate', [UserController::class, 'activate'])->middleware('version.token:user')->name('users.activate');
        Route::post('users/{user}/roles', [UserRoleController::class, 'assign'])->middleware('version.token:user')->name('users.roles.assign');
        Route::post('users/{user}/roles/end', [UserRoleController::class, 'end'])->middleware('version.token:user')->name('users.roles.end');
    });

    Route::middleware('ability:port-state.read')->group(function () {
        Route::get('terminals', [TerminalController::class, 'index'])->name('terminals.index');
        Route::get('terminals/{terminal}', [TerminalController::class, 'show'])->middleware('terminal.scope')->name('terminals.show');
        Route::get('terminals/{terminal}/productivity-profiles', [ProductivityProfileController::class, 'index'])->middleware('terminal.scope')->name('terminals.productivity-profiles.index');
        Route::get('berths', [BerthController::class, 'index'])->name('berths.index');
        Route::get('berths/{berth}', [BerthController::class, 'show'])->name('berths.show');
        Route::get('vessels', [VesselLookupController::class, 'vessels'])->name('vessels.index');
        Route::get('vessels/{vessel}', [VesselController::class, 'show'])->name('vessels.show');
        Route::get('vessel-types', [VesselLookupController::class, 'vesselTypes'])->name('vessel-types.index');
        Route::get('cargo-types', [VesselLookupController::class, 'cargoTypes'])->name('cargo-types.index');
        Route::get('port-profile', [PortProfileController::class, 'show'])->name('port-profile.show');
        Route::get('navigation-channels', [NavigationChannelController::class, 'index'])->name('navigation-channels.index');
        Route::get('constraint-types', [ConstraintTypeController::class, 'index'])->name('constraint-types.index');
        Route::get('safety-constraints', [SafetyConstraintController::class, 'index'])->name('safety-constraints.index');
        Route::get('safety-constraints/{safetyConstraint}', [SafetyConstraintController::class, 'show'])->name('safety-constraints.show');
        Route::get('tide-constituent-sets', [TideConstituentSetController::class, 'index'])->name('tide-constituent-sets.index');

        Route::get('equipment-categories', [EquipmentReferenceController::class, 'categories'])->name('equipment-categories.index');
        Route::get('capability-types', [EquipmentReferenceController::class, 'capabilityTypes'])->name('capability-types.index');
        Route::get('terminals/{terminal}/equipment', [EquipmentController::class, 'index'])->middleware('terminal.scope')->name('terminals.equipment.index');
        Route::get('terminals/{terminal}/equipment/{equipment}', [EquipmentController::class, 'show'])->middleware('terminal.scope')->scopeBindings()->name('terminals.equipment.show');
    });

    Route::middleware('ability:port-state.read')->group(function () {
        Route::get('yard-zone-types', [YardReferenceController::class, 'zoneTypes'])->name('yard-zone-types.index');
        Route::get('imdg-classes', [YardReferenceController::class, 'imdgClasses'])->name('imdg-classes.index');

        Route::prefix('terminals/{terminal}')->middleware('terminal.scope')->name('terminals.')->group(function () {
            Route::get('yards', [ContainerYardController::class, 'index'])->name('yards.index');
            Route::get('yards/{containerYard}', [ContainerYardController::class, 'show'])->name('yards.show');
            Route::get('yards/{containerYard}/zones', [YardZoneController::class, 'index'])->name('yard-zones.index');
            Route::get('yard-zones/{yardZone}', [YardZoneController::class, 'show'])->name('yard-zones.show');
            Route::get('yard-zones/{yardZone}/blocks', [YardBlockController::class, 'index'])->name('yard-blocks.index');
            Route::get('yard-blocks/{yardBlock}', [YardBlockController::class, 'show'])->name('yard-blocks.show');
            Route::get('yard-blocks/{yardBlock}/slots', [YardSlotController::class, 'index'])->name('yard-slots.index');
        });
    });

    Route::middleware('ability:yard.manage')->prefix('terminals/{terminal}')->name('terminals.')->group(function () {
        Route::middleware('terminal.scope')->group(function () {
            Route::post('yards', [ContainerYardController::class, 'store'])->name('yards.store');
            Route::put('yards/{containerYard}', [ContainerYardController::class, 'update'])->middleware('version.token:containerYard')->name('yards.update');
            Route::post('yards/{containerYard}/zones', [YardZoneController::class, 'store'])->name('yard-zones.store');
            Route::put('yard-zones/{yardZone}', [YardZoneController::class, 'update'])->middleware('version.token:yardZone')->name('yard-zones.update');
            Route::delete('yard-zones/{yardZone}', [YardZoneController::class, 'destroy'])->middleware('version.token:yardZone')->name('yard-zones.destroy');
            Route::post('yard-zones/{yardZone}/blocks', [YardBlockController::class, 'store'])->name('yard-blocks.store');
            Route::put('yard-blocks/{yardBlock}', [YardBlockController::class, 'update'])->middleware('version.token:yardBlock')->name('yard-blocks.update');
            Route::delete('yard-blocks/{yardBlock}', [YardBlockController::class, 'destroy'])->middleware('version.token:yardBlock')->name('yard-blocks.destroy');
            Route::put('yard-blocks/{yardBlock}/layout', [YardBlockController::class, 'layout'])->middleware('version.token:yardBlock')->name('yard-blocks.layout');
        });
    });

    Route::middleware('ability:yard-slot-status.update')->prefix('terminals/{terminal}')->name('terminals.')->group(function () {
        Route::middleware('terminal.scope')->group(function () {
            Route::put('yard-slots/{yardSlot}', [YardSlotController::class, 'update'])->middleware('version.token:yardSlot')->name('yard-slots.update');
            Route::post('yard-blocks/{yardBlock}/stack-status', [YardSlotController::class, 'stack'])->name('yard-blocks.stack-status');
        });
    });

    // Who is on the yard work of each ship (P5-M4).
    Route::prefix('terminals/{terminal}')->name('terminals.')->group(function () {
        Route::get('operations-tasks', YardTaskController::class)->middleware(['ability:port-state.read', 'terminal.scope'])->name('operations-tasks.index');
        Route::get('supervisors', TerminalSupervisorController::class)->middleware(['ability:port-state.read', 'terminal.scope'])->name('supervisors.index');
        Route::post('supervisor-assignments', SupervisorAssignmentController::class)->middleware(['ability:terminal-ops.assign', 'terminal.scope'])->name('supervisor-assignments.store');

        // Which supervisor works which shift (P5-M5).
        Route::get('supervisor-schedules', [SupervisorScheduleController::class, 'index'])->middleware(['ability:port-state.read', 'terminal.scope'])->name('supervisor-schedules.index');
        Route::middleware(['ability:supervisor-roster.manage', 'terminal.scope'])->group(function () {
            Route::post('supervisor-schedules', [SupervisorScheduleController::class, 'store'])->name('supervisor-schedules.store');
            Route::delete('supervisor-schedules/{supervisorSchedule}', [SupervisorScheduleController::class, 'destroy'])->scopeBindings()->name('supervisor-schedules.destroy');
        });
    });

    Route::middleware('ability:equipment.manage')->group(function () {
        Route::post('terminals/{terminal}/equipment', [EquipmentController::class, 'store'])->middleware('terminal.scope')->name('terminals.equipment.store');
        Route::put('terminals/{terminal}/equipment/{equipment}', [EquipmentController::class, 'update'])->middleware(['terminal.scope', 'version.token:equipment'])->scopeBindings()->name('terminals.equipment.update');
    });

    Route::middleware('ability:port-setup.manage')->group(function () {
        Route::post('terminals', [TerminalController::class, 'store'])->name('terminals.store');
        Route::put('terminals/{terminal}', [TerminalController::class, 'update'])->middleware(['terminal.scope', 'version.token:terminal'])->name('terminals.update');
        Route::post('terminals/{terminal}/deactivate', [TerminalController::class, 'deactivate'])->middleware(['terminal.scope', 'version.token:terminal'])->name('terminals.deactivate');
        Route::post('terminals/{terminal}/activate', [TerminalController::class, 'activate'])->middleware(['terminal.scope', 'version.token:terminal'])->name('terminals.activate');
        Route::post('berths', [BerthController::class, 'store'])->name('berths.store');
        Route::put('berths/{berth}', [BerthController::class, 'update'])->middleware('version.token:berth')->name('berths.update');
        Route::post('berths/{berth}/deactivate', [BerthController::class, 'deactivate'])->middleware('version.token:berth')->name('berths.deactivate');
        Route::post('berths/{berth}/activate', [BerthController::class, 'activate'])->middleware('version.token:berth')->name('berths.activate');
        Route::post('berths/{berth}/maintenance', [BerthController::class, 'maintenance'])->middleware('version.token:berth')->name('berths.maintenance');
        Route::get('port-settings', [PortSettingController::class, 'index'])->name('port-settings.index');
        Route::put('port-settings/{setting:setting_key}', [PortSettingController::class, 'update'])->middleware('version.token:setting')->name('port-settings.update');
        Route::put('port-profile/{portProfile}', [PortProfileController::class, 'update'])->middleware('version.token:portProfile')->name('port-profile.update');
        Route::post('navigation-channels', [NavigationChannelController::class, 'store'])->name('navigation-channels.store');
        Route::put('navigation-channels/{channel}', [NavigationChannelController::class, 'update'])->middleware('version.token:channel')->name('navigation-channels.update');
        Route::post('navigation-channels/{channel}/deactivate', [NavigationChannelController::class, 'deactivate'])->middleware('version.token:channel')->name('navigation-channels.deactivate');
        Route::post('navigation-channels/{channel}/activate', [NavigationChannelController::class, 'activate'])->middleware('version.token:channel')->name('navigation-channels.activate');
        Route::put('navigation-channels/{channel}/waypoints', [NavigationChannelController::class, 'replaceWaypoints'])->middleware('version.token:channel')->name('navigation-channels.waypoints.replace');
    });

    Route::put('vessels/{vessel}', [VesselController::class, 'update'])->middleware(['ability:baplie.manage', 'version.token:vessel'])->name('vessels.update');
    Route::middleware(['ability:equipment.manage', 'terminal.scope'])->scopeBindings()->group(function () {
        Route::post('terminals/{terminal}/productivity-profiles', [ProductivityProfileController::class, 'store'])->name('terminals.productivity-profiles.store');
        Route::put('terminals/{terminal}/productivity-profiles/{terminalProductivityProfile}', [ProductivityProfileController::class, 'update'])->middleware('version.token:terminalProductivityProfile')->name('terminals.productivity-profiles.update');
    });
    Route::middleware('ability:safety-constraints.manage')->group(function () {
        Route::post('safety-constraints', [SafetyConstraintController::class, 'store'])->name('safety-constraints.store');
        Route::put('safety-constraints/{safetyConstraint}', [SafetyConstraintController::class, 'update'])->middleware('version.token:safetyConstraint')->name('safety-constraints.update');
        Route::post('safety-constraints/{safetyConstraint}/close', [SafetyConstraintController::class, 'close'])->middleware('version.token:safetyConstraint')->name('safety-constraints.close');
        Route::post('tide-constituent-sets/{tideConstituentSet}/activate', [TideConstituentSetController::class, 'activate'])->name('tide-constituent-sets.activate');
    });
    Route::post('berthing-requests', [BerthingRequestController::class, 'store'])->middleware('ability:berthing-requests.manage')->name('berthing-requests.store');
    Route::get('berthing-requests', [BerthingRequestController::class, 'index'])->middleware('ability:port-state.read')->name('berthing-requests.index');
    Route::get('berthing-requests/{berthingRequest}', [BerthingRequestController::class, 'show'])->middleware('ability:port-state.read')->name('berthing-requests.show');
    Route::put('berthing-requests/{berthingRequest}', [BerthingRequestController::class, 'update'])->middleware(['ability:berthing-requests.manage', 'version.token:berthingRequest'])->name('berthing-requests.update');
    Route::post('berthing-requests/{berthingRequest}/preliminary-approval', [BerthingRequestController::class, 'approve'])->middleware(['ability:berthing-requests.manage', 'version.token:berthingRequest'])->name('berthing-requests.preliminary-approval');
    Route::post('berthing-requests/{berthingRequest}/customs-approval', CustomsApprovalController::class)->middleware(['ability:berthing-requests.manage', 'version.token:berthingRequest'])->name('berthing-requests.customs-approval');
    Route::post('berthing-requests/{berthingRequest}/return', [BerthingRequestController::class, 'returnForRevision'])->middleware(['ability:berthing-requests.manage', 'version.token:berthingRequest'])->name('berthing-requests.return');
    Route::post('berthing-requests/{berthingRequest}/resubmit', [BerthingRequestController::class, 'resubmit'])->middleware(['ability:berthing-requests.manage', 'version.token:berthingRequest'])->name('berthing-requests.resubmit');
    Route::post('berthing-requests/{berthingRequest}/reject', [BerthingRequestController::class, 'reject'])->middleware(['ability:berthing-requests.manage', 'version.token:berthingRequest'])->name('berthing-requests.reject');
    Route::post('berthing-requests/{berthingRequest}/cancel', [BerthingRequestController::class, 'cancel'])->middleware(['ability:berthing-requests.manage', 'version.token:berthingRequest'])->name('berthing-requests.cancel');
    // Port Staff record that the vessel left: the plan and the request are completed (P5-O4).
    Route::post('berthing-requests/{berthingRequest}/departure', DepartureController::class)->middleware(['ability:berthing-requests.manage', 'version.token:berthingRequest'])->name('berthing-requests.departure');
    Route::get('operational-plans', [OperationalPlanController::class, 'index'])->middleware('ability:port-state.read')->name('operational-plans.index');
    Route::post('baplie-files', [BaplieFileController::class, 'store'])->middleware('ability:baplie.manage')->name('baplie-files.store');
    Route::get('baplie-files', [BaplieFileController::class, 'index'])->middleware('ability:baplie.manage')->name('baplie-files.index');
    Route::get('baplie-files/{baplieFile}', [BaplieFileController::class, 'show'])->middleware('ability:baplie.manage')->name('baplie-files.show');
    Route::get('baplie-files/{baplieFile}/issues', [BaplieFileController::class, 'issues'])->middleware('ability:baplie.manage')->name('baplie-files.issues');
    Route::get('berthing-requests/{berthingRequest}/containers', [BerthingRequestContainerController::class, 'index'])->middleware('ability:port-state.read')->name('berthing-requests.containers.index');
    Route::get('berthing-requests/{berthingRequest}/part1-result', Part1ResultController::class)->middleware('ability:entry-window.decide')->name('berthing-requests.part1-result');
    Route::post('entry-window-proposals/{entryWindowProposal}/reject', RejectEntryWindowsController::class)->middleware(['ability:entry-window.decide', 'version.token:entryWindowProposal'])->name('entry-window-proposals.reject');
    Route::post('berthing-requests/{berthingRequest}/recompute-windows', [EntryWindowRunController::class, 'recompute'])->middleware(['ability:entry-window.decide', 'version.token:berthingRequest'])->name('berthing-requests.recompute-windows');
    Route::post('berthing-requests/{berthingRequest}/reopen-window', [EntryWindowRunController::class, 'reopen'])->middleware(['ability:entry-window.decide', 'version.token:berthingRequest'])->name('berthing-requests.reopen-window');
    Route::post('entry-window-proposals/{entryWindowProposal}/confirm', ConfirmEntryWindowController::class)->middleware(['ability:entry-window.decide', 'version.token:entryWindowProposal'])->name('entry-window-proposals.confirm');
    Route::get('berthing-requests/{berthingRequest}/recommendation', RecommendationController::class)->middleware('ability:recommendations.review')->name('berthing-requests.recommendation');
    Route::post('berthing-requests/{berthingRequest}/recommendation/confirm', ConfirmPlanController::class)->middleware('ability:plans.confirm')->name('berthing-requests.recommendation.confirm');
    Route::post('berthing-requests/{berthingRequest}/recommendation/regenerate', RegenerateRecommendationController::class)->middleware('ability:recommendations.review')->name('berthing-requests.recommendation.regenerate');
    Route::post('baplie-files/{baplieFile}/withdraw', [BaplieFileController::class, 'withdraw'])->middleware(['ability:baplie.manage', 'version.token:baplieFile'])->name('baplie-files.withdraw');

    Route::middleware('ability:devices.manage')->scopeBindings()->group(function () {
        Route::get('users/{user}/devices', [UserDeviceController::class, 'index'])->name('users.devices.index');
        Route::post('users/{user}/devices/revoke-all', [UserDeviceController::class, 'revokeAll'])->name('users.devices.revoke-all');
        Route::post('users/{user}/devices/{device}/revoke', [UserDeviceController::class, 'revoke'])->name('users.devices.revoke');
        Route::post('users/{user}/devices/{device}/restore', [UserDeviceController::class, 'restore'])->name('users.devices.restore');
    });

    Route::middleware('ability:port-state.read')->group(function () {
        Route::get('tugboats', [TugboatController::class, 'index'])->name('tugboats.index');
        Route::get('tugboats/{tugboat}', [TugboatController::class, 'show'])->name('tugboats.show');
        Route::get('tug-masters', [TugMasterController::class, 'index'])->name('tug-masters.index');
        Route::get('tug-masters/{tugMaster}', [TugMasterController::class, 'show'])->name('tug-masters.show');
        Route::get('tug-master-schedules', [TugMasterScheduleController::class, 'index'])->name('tug-master-schedules.index');
        Route::get('pilots', [PilotController::class, 'index'])->name('pilots.index');
        Route::get('pilots/{pilot}', [PilotController::class, 'show'])->name('pilots.show');
        Route::get('pilot-schedules', [PilotScheduleController::class, 'index'])->name('pilot-schedules.index');
        Route::get('pilot-rank-limits', [PilotRankLimitController::class, 'index'])->name('pilot-rank-limits.index');
        Route::get('port-shifts', [PortShiftController::class, 'index'])->name('port-shifts.index');
    });

    Route::middleware('ability:tug-fleet.manage')->group(function () {
        Route::post('tugboats', [TugboatController::class, 'store'])->name('tugboats.store');
        Route::patch('tugboats/{tugboat}', [TugboatController::class, 'update'])->middleware('version.token:tugboat')->name('tugboats.update');
        Route::post('tug-masters', [TugMasterController::class, 'store'])->name('tug-masters.store');
        Route::patch('tug-masters/{tugMaster}', [TugMasterController::class, 'update'])->middleware('version.token:tugMaster')->name('tug-masters.update');
        Route::put('tug-masters/{tugMaster}/tugboat', [TugMasterController::class, 'assignTugboat'])->middleware('version.token:tugMaster')->name('tug-masters.tugboat');
        Route::post('tug-masters/{tugMaster}/deactivate', [TugMasterController::class, 'deactivate'])->middleware('version.token:tugMaster')->name('tug-masters.deactivate');
        Route::post('tug-masters/{tugMaster}/activate', [TugMasterController::class, 'activate'])->middleware('version.token:tugMaster')->name('tug-masters.activate');
        Route::post('tug-master-schedules', [TugMasterScheduleController::class, 'store'])->name('tug-master-schedules.store');
        Route::delete('tug-master-schedules/{tugMasterSchedule}', [TugMasterScheduleController::class, 'destroy'])->name('tug-master-schedules.destroy');
    });

    Route::middleware('ability:pilot-roster.manage')->group(function () {
        Route::post('pilots', [PilotController::class, 'store'])->name('pilots.store');
        Route::patch('pilots/{pilot}', [PilotController::class, 'update'])->middleware('version.token:pilot')->name('pilots.update');
        Route::post('pilots/{pilot}/deactivate', [PilotController::class, 'deactivate'])->middleware('version.token:pilot')->name('pilots.deactivate');
        Route::post('pilots/{pilot}/activate', [PilotController::class, 'activate'])->middleware('version.token:pilot')->name('pilots.activate');
        Route::post('pilot-schedules', [PilotScheduleController::class, 'store'])->name('pilot-schedules.store');
        Route::delete('pilot-schedules/{pilotSchedule}', [PilotScheduleController::class, 'destroy'])->name('pilot-schedules.destroy');
        Route::patch('pilot-rank-limits/{pilotRankLimit}', [PilotRankLimitController::class, 'update'])->middleware('version.token:pilotRankLimit')->name('pilot-rank-limits.update');
    });

    Route::middleware('ability:port-setup.manage')->group(function () {
        Route::post('port-shifts', [PortShiftController::class, 'store'])->name('port-shifts.store');
        Route::patch('port-shifts/{portShift}', [PortShiftController::class, 'update'])->middleware('version.token:portShift')->name('port-shifts.update');
    });

});
