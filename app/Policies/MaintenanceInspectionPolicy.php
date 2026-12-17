<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\AppUser;
use App\Models\MaintenanceInspection;
use App\Models\MaintenanceInspectionAssignment;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User as AuthUser;

/**
 * Every ability is ticked per role in Roles & Permissions (a super admin can do all). On top of the tick:
 * technicians and verifiers act only on inspections they are assigned to, managers only on their own department's.
 * Inspections are never edited or deleted by hand.
 */
class MaintenanceInspectionPolicy
{
    use HandlesAuthorization;

    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser instanceof AppUser && MaintenanceInspection::allows($authUser, 'ViewAny');
    }

    public function view(AuthUser $authUser, MaintenanceInspection $maintenanceInspection): bool
    {
        return $authUser instanceof AppUser
            && MaintenanceInspection::allows($authUser, 'View')
            && $maintenanceInspection->isVisibleTo($authUser);
    }

    /** A manager of a maintenance department makes an inspection straight away, with its technicians. */
    public function create(AuthUser $authUser): bool
    {
        return $authUser instanceof AppUser
            && MaintenanceInspection::allows($authUser, 'Create')
            && ($authUser->hasRole('super_admin') || (bool) $authUser->department?->is_maintenance);
    }

    /** An asset admin or asset manager asks a department's manager for an inspection. */
    public function requestInspection(AuthUser $authUser): bool
    {
        return $authUser instanceof AppUser && MaintenanceInspection::allows($authUser, 'Request');
    }

    /** The manager of the department approves (and picks the people) or rejects a request. */
    public function approve(AuthUser $authUser, MaintenanceInspection $maintenanceInspection): bool
    {
        return $authUser instanceof AppUser
            && $maintenanceInspection->status_code === MaintenanceInspection::CODE_PENDING_MANAGER
            && MaintenanceInspection::allows($authUser, 'Approve')
            && $maintenanceInspection->isInDepartmentOf($authUser);
    }

    public function cancel(AuthUser $authUser, MaintenanceInspection $maintenanceInspection): bool
    {
        return $authUser instanceof AppUser
            && ! $maintenanceInspection->isClosed()
            && MaintenanceInspection::allows($authUser, 'Cancel')
            && $maintenanceInspection->isInDepartmentOf($authUser);
    }

    /** A technician of the inspection answers the checklist and submits it. */
    public function answer(AuthUser $authUser, MaintenanceInspection $maintenanceInspection): bool
    {
        return $authUser instanceof AppUser
            && $maintenanceInspection->status_code === MaintenanceInspection::CODE_PENDING_TECH
            && MaintenanceInspection::allows($authUser, 'Answer')
            && $maintenanceInspection->isAssignedTo($authUser, MaintenanceInspectionAssignment::TECHNICIAN);
    }

    /** A verifier of the inspection approves it, or sends it back to the technician. */
    public function verify(AuthUser $authUser, MaintenanceInspection $maintenanceInspection): bool
    {
        return $authUser instanceof AppUser
            && $maintenanceInspection->status_code === MaintenanceInspection::CODE_PENDING_VERIFIER
            && MaintenanceInspection::allows($authUser, 'Verify')
            && $maintenanceInspection->isAssignedTo($authUser, MaintenanceInspectionAssignment::VERIFIER);
    }

    public function update(AuthUser $authUser, MaintenanceInspection $maintenanceInspection): bool
    {
        return false;
    }

    public function delete(AuthUser $authUser, MaintenanceInspection $maintenanceInspection): bool
    {
        return false;
    }

    public function deleteAny(AuthUser $authUser): bool
    {
        return false;
    }

    public function restore(AuthUser $authUser, MaintenanceInspection $maintenanceInspection): bool
    {
        return false;
    }

    public function forceDelete(AuthUser $authUser, MaintenanceInspection $maintenanceInspection): bool
    {
        return false;
    }

    public function forceDeleteAny(AuthUser $authUser): bool
    {
        return false;
    }

    public function restoreAny(AuthUser $authUser): bool
    {
        return false;
    }

    public function replicate(AuthUser $authUser, MaintenanceInspection $maintenanceInspection): bool
    {
        return false;
    }

    public function reorder(AuthUser $authUser): bool
    {
        return false;
    }
}
