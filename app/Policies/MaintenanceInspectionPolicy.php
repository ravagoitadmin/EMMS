<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\AppUser;
use App\Models\MaintenanceInspection;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User as AuthUser;

/**
 * Maintenance inspections are created and cancelled in EMS (sent to AppSheet); the rest happens in AppSheet and
 * comes back every minute, so they are never edited or deleted in EMS.
 *
 * Super admins see everything. A manager of a maintenance department (Mechanical, Electrical or Preventive) sees
 * that department's inspections. Any other role needs the Shield permission and is also limited to its own department.
 */
class MaintenanceInspectionPolicy
{
    use HandlesAuthorization;

    public function viewAny(AuthUser $authUser): bool
    {
        return MaintenanceInspection::roleGrantsAccess($authUser)
            || $authUser->can('ViewAny:MaintenanceInspectionResource');
    }

    public function view(AuthUser $authUser, MaintenanceInspection $maintenanceInspection): bool
    {
        if ($authUser->hasRole('super_admin')) {
            return true;
        }

        $allowed = MaintenanceInspection::roleGrantsAccess($authUser)
            || $authUser->can('View:MaintenanceInspectionResource');

        return $allowed && $authUser->department?->dep_code === $maintenanceInspection->department_code;
    }

    /**
     * Super admins, and managers of a maintenance department (for their own department). Technicians and
     * verifiers do their part in AppSheet.
     */
    public function create(AuthUser $authUser): bool
    {
        return $authUser instanceof AppUser && MaintenanceInspection::canManage($authUser);
    }

    /** Only while it is still open; AppSheet keeps the row, marked Cancelled. */
    public function cancel(AuthUser $authUser, MaintenanceInspection $maintenanceInspection): bool
    {
        return $authUser instanceof AppUser
            && ! $maintenanceInspection->isClosed()
            && MaintenanceInspection::canManage($authUser, $maintenanceInspection->department_code);
    }

    /** Sending a created or cancelled inspection to AppSheet again after it failed. */
    public function resend(AuthUser $authUser, MaintenanceInspection $maintenanceInspection): bool
    {
        return $authUser instanceof AppUser
            && $maintenanceInspection->isFromEms()
            && MaintenanceInspection::canManage($authUser, $maintenanceInspection->department_code);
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
