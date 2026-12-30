<?php

namespace App\Modules\Access\Services;

use App\Modules\Access\Enums\Ability;
use App\Modules\Access\Enums\Role;

/**
 * The role-to-ability matrix (P2-D1). No inheritance between roles (a manager holds only the manager
 * functions). `MARINE_SAFETY_OFFICER` is port-wide (FRD v3, FR-MD-14): the port picture and the safety constraints,
 * environmental limits, UKC parameters and tide set activation (P2-D1 Q7 reversed, 2026-11-26).
 * A change here changes the expected table in `RolePermissionsTest` and `contracts/role-matrix.md`.
 */
final class RolePermissions
{
    /**
     * @return list<Ability>
     */
    public static function abilitiesFor(Role $role): array
    {
        return match ($role) {
            Role::PortGm => [
                Ability::PortStateRead,
                Ability::EventsRead,
                Ability::UsersManage,
                Ability::DevicesManage,
                Ability::AuditRead,
                Ability::LicenseManage,
                Ability::AiModelReview,
                Ability::PlansSafetyException,
                Ability::PortSetupManage,
            ],
            Role::PortStaff => [
                Ability::PortStateRead,
                Ability::EventsRead,
                Ability::BerthingRequestsManage,
                Ability::BaplieManage,
                Ability::EntryWindowDecide,
                Ability::EnvironmentManualEntry,
                Ability::RecommendationsReview,
                Ability::PlansConfirm,
                Ability::PlansCancel,
                Ability::DeviationsReview,
            ],
            Role::MarineSafetyOfficer => [
                Ability::PortStateRead,
                Ability::EventsRead,
                Ability::SafetyConstraintsManage,
            ],
            Role::PilotageManager => [
                Ability::PortStateRead,
                Ability::EventsRead,
                Ability::PilotRosterManage,
            ],
            Role::PilotageOfficer => [
                Ability::PortStateRead,
                Ability::EventsRead,
                Ability::PilotageAssign,
            ],
            Role::MarinePilot,
            Role::TugMaster => [
                Ability::TasksOwnRead,
                Ability::TasksOwnUpdate,
            ],
            Role::TugManager => [
                Ability::PortStateRead,
                Ability::EventsRead,
                Ability::TugFleetManage,
            ],
            Role::TugOfficer => [
                Ability::PortStateRead,
                Ability::EventsRead,
                Ability::TugAssign,
            ],
            Role::TerminalAdmin => [
                Ability::PortStateRead,
                Ability::EventsRead,
                Ability::EquipmentManage,
                Ability::YardManage,
                Ability::YardSlotStatusUpdate,
                Ability::SupervisorRosterManage,
            ],
            Role::TerminalOfficer => [
                Ability::PortStateRead,
                Ability::EventsRead,
                Ability::YardSlotStatusUpdate,
                Ability::YardRecommendationsDecide,
                Ability::TosExportRecord,
                Ability::TerminalOpsAssign,
            ],
            Role::TerminalSupervisor => [
                Ability::TasksOwnRead,
                Ability::TasksOwnUpdate,
                Ability::TerminalStatusUpdate,
            ],
        };
    }

    public static function allows(Role $role, Ability $ability): bool
    {
        return in_array($ability, self::abilitiesFor($role), true);
    }
}
