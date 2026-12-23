<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\TechnicianWorkOrder;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User as AuthUser;

class TechnicianWorkOrderPolicy
{
    use HandlesAuthorization;

    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser->can('ViewAny:TechnicianWorkOrderResource');
    }

    public function view(AuthUser $authUser, TechnicianWorkOrder $technicianWorkOrder): bool
    {
        if ($authUser->hasRole('super_admin')) {
            return $authUser->can('View:TechnicianWorkOrderResource');
        }

        if (
            $authUser->user_dep_id === $technicianWorkOrder->wo_dep_id
        ) {
            return $authUser->can('View:TechnicianWorkOrderResource');
        }

        return false;
    }

    public function create(AuthUser $authUser): bool
    {
        return $authUser->can('Create:TechnicianWorkOrderResource');
    }

    public function update(AuthUser $authUser, TechnicianWorkOrder $technicianWorkOrder): bool
    {
        return $authUser->can('Update:TechnicianWorkOrderResource');
    }

    public function delete(AuthUser $authUser, TechnicianWorkOrder $technicianWorkOrder): bool
    {
        return $authUser->can('Delete:TechnicianWorkOrderResource');
    }

    public function deleteAny(AuthUser $authUser): bool
    {
        return $authUser->can('DeleteAny:TechnicianWorkOrderResource');
    }

    public function restore(AuthUser $authUser, TechnicianWorkOrder $technicianWorkOrder): bool
    {
        return $authUser->can('Restore:TechnicianWorkOrderResource');
    }

    public function forceDelete(AuthUser $authUser, TechnicianWorkOrder $technicianWorkOrder): bool
    {
        return $authUser->can('ForceDelete:TechnicianWorkOrderResource');
    }

    public function forceDeleteAny(AuthUser $authUser): bool
    {
        return $authUser->can('ForceDeleteAny:TechnicianWorkOrderResource');
    }

    public function restoreAny(AuthUser $authUser): bool
    {
        return $authUser->can('RestoreAny:TechnicianWorkOrderResource');
    }

    public function replicate(AuthUser $authUser, TechnicianWorkOrder $technicianWorkOrder): bool
    {
        return $authUser->can('Replicate:TechnicianWorkOrderResource');
    }

    public function reorder(AuthUser $authUser): bool
    {
        return $authUser->can('Reorder:TechnicianWorkOrderResource');
    }

    public function addUpdate(AuthUser $authUser, TechnicianWorkOrder $technicianWorkOrder): bool
    {
        return $this->isWorkingOn($authUser, $technicianWorkOrder)
            && $authUser->can('AddUpdate:TechnicianWorkOrderResource');
    }

    public function addReport(AuthUser $authUser, TechnicianWorkOrder $technicianWorkOrder): bool
    {
        return $this->isWorkingOn($authUser, $technicianWorkOrder)
            && $authUser->can('AddReport:TechnicianWorkOrderResource');
    }

    /** Sending the finished work in for the manager's approval: one of the assigned technicians, while it is open to them. */
    public function requestCompletion(AuthUser $authUser, TechnicianWorkOrder $technicianWorkOrder): bool
    {
        return $this->isWorkingOn($authUser, $technicianWorkOrder)
            && $authUser->can('RequestCompletion:TechnicianWorkOrderResource');
    }

    /** Reading the report of a completed work order on screen, with no file to download. */
    public function previewReport(AuthUser $authUser, TechnicianWorkOrder $technicianWorkOrder): bool
    {
        return $technicianWorkOrder->wo_status_id === 'cmp'
            && $this->view($authUser, $technicianWorkOrder)
            && $authUser->can('PreviewReport:TechnicianWorkOrderResource');
    }

    /** The work order is in progress (or sent back) and the user is one of its assigned technicians. */
    private function isWorkingOn(AuthUser $authUser, TechnicianWorkOrder $technicianWorkOrder): bool
    {
        return $technicianWorkOrder->isBeingWorkedOn()
            && $technicianWorkOrder->workers()->where('user_id', $authUser->getKey())->exists();
    }
}
