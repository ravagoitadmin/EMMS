<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\AppUser;
use App\Models\InspectionChecklist;
use App\Models\MaintenanceInspection;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User as AuthUser;

/**
 * Inspection checklist templates are kept by whoever creates inspections: super admins (every department) and
 * managers of a maintenance department (their own department's templates only).
 */
class InspectionChecklistPolicy
{
    use HandlesAuthorization;

    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser instanceof AppUser && MaintenanceInspection::canManage($authUser);
    }

    public function view(AuthUser $authUser, InspectionChecklist $inspectionChecklist): bool
    {
        return $authUser instanceof AppUser && MaintenanceInspection::canManage($authUser, $inspectionChecklist->department_code);
    }

    public function create(AuthUser $authUser): bool
    {
        return $this->viewAny($authUser);
    }

    public function update(AuthUser $authUser, InspectionChecklist $inspectionChecklist): bool
    {
        return $this->view($authUser, $inspectionChecklist);
    }

    /** A template inspections were made from is kept, so their history still names it. */
    public function delete(AuthUser $authUser, InspectionChecklist $inspectionChecklist): bool
    {
        return $this->view($authUser, $inspectionChecklist) && ! $inspectionChecklist->isInUse();
    }

    public function deleteAny(AuthUser $authUser): bool
    {
        return false;
    }

    public function restore(AuthUser $authUser, InspectionChecklist $inspectionChecklist): bool
    {
        return false;
    }

    public function forceDelete(AuthUser $authUser, InspectionChecklist $inspectionChecklist): bool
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

    public function replicate(AuthUser $authUser, InspectionChecklist $inspectionChecklist): bool
    {
        return false;
    }

    public function reorder(AuthUser $authUser): bool
    {
        return false;
    }
}
