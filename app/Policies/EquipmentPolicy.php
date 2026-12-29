<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\LifecycleStatus;
use App\Models\Equipment;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User as AuthUser;

class EquipmentPolicy
{
    use HandlesAuthorization;

    public function viewAny(AuthUser $authUser): bool
    {
        if ($authUser->hasRole('super_admin')) {
            return true;
        }

        return $authUser->can('ViewAny:EquipmentResource');
    }

    public function viewAssetList(AuthUser $authUser): bool
    {
        return $authUser->hasRole('super_admin') || $authUser->can('ViewAssetList:EquipmentResource');
    }

    public function viewEquipmentList(AuthUser $authUser): bool
    {
        return $authUser->hasRole('super_admin') || $authUser->can('ViewEquipmentList:EquipmentResource');
    }

    public function viewAccessoryList(AuthUser $authUser): bool
    {
        return $authUser->hasRole('super_admin') || $authUser->can('ViewAccessoryList:EquipmentResource');
    }

    public function viewServiceVehicleList(AuthUser $authUser): bool
    {
        return $authUser->hasRole('super_admin') || $authUser->can('ViewServiceVehicleList:EquipmentResource');
    }

    /*
     * What the asset lists and pages show. Each is ticked per role in Shield.
     */

    public function viewLocation(AuthUser $authUser): bool
    {
        return $authUser->hasRole('super_admin') || $authUser->can('ViewLocation:EquipmentResource');
    }

    public function viewLifecycleLogs(AuthUser $authUser): bool
    {
        return $authUser->hasRole('super_admin') || $authUser->can('ViewLifecycleLogs:EquipmentResource');
    }

    /** The Inspections tab. Which inspections it lists still follows the inspection rules. */
    public function viewInspections(AuthUser $authUser): bool
    {
        return $authUser->hasRole('super_admin') || $authUser->can('ViewInspections:EquipmentResource');
    }

    /**
     * Opening or editing an asset needs the permission of the Assets page (every asset) or of the page
     * its asset type belongs to.
     */
    protected function canViewTypePage(AuthUser $authUser, Equipment $equipment): bool
    {
        return $this->viewAssetList($authUser) || match (true) {
            $equipment->isEquipmentAsset() => $this->viewEquipmentList($authUser),
            $equipment->isAccessory() => $this->viewAccessoryList($authUser),
            $equipment->isServiceVehicle() => $this->viewServiceVehicleList($authUser),
            default => true,
        };
    }

    public function view(AuthUser $authUser, Equipment $equipment): bool
    {
        if ($authUser->hasRole('super_admin')) {
            return true;
        }

        return $authUser->can('View:EquipmentResource') && $this->canViewTypePage($authUser, $equipment);
    }

    public function create(AuthUser $authUser): bool
    {
        if ($authUser->hasRole('super_admin')) {
            return true;
        }

        return $authUser->can('Create:EquipmentResource');
    }

    /** A Disposed asset is final: its record stays as it was, for everyone. */
    public function update(AuthUser $authUser, Equipment $equipment): bool
    {
        if ($equipment->isDisposed()) {
            return false;
        }

        if ($authUser->hasRole('super_admin')) {
            return true;
        }

        return $authUser->can('Update:EquipmentResource') && $this->canViewTypePage($authUser, $equipment);
    }

    public function delete(AuthUser $authUser, Equipment $equipment): bool
    {
        if ($authUser->hasRole('super_admin')) {
            return true;
        }

        return $authUser->can('Delete:EquipmentResource');
    }

    public function deleteAny(AuthUser $authUser): bool
    {
        if ($authUser->hasRole('super_admin')) {
            return true;
        }

        return $authUser->can('DeleteAny:EquipmentResource');
    }

    public function restore(AuthUser $authUser, Equipment $equipment): bool
    {
        if ($authUser->hasRole('super_admin')) {
            return true;
        }

        return $authUser->can('Restore:EquipmentResource');
    }

    public function forceDelete(AuthUser $authUser, Equipment $equipment): bool
    {
        if ($authUser->hasRole('super_admin')) {
            return true;
        }

        return $authUser->can('ForceDelete:EquipmentResource');
    }

    public function forceDeleteAny(AuthUser $authUser): bool
    {
        if ($authUser->hasRole('super_admin')) {
            return true;
        }

        return $authUser->can('ForceDeleteAny:EquipmentResource');
    }

    public function restoreAny(AuthUser $authUser): bool
    {
        if ($authUser->hasRole('super_admin')) {
            return true;
        }

        return $authUser->can('RestoreAny:EquipmentResource');
    }

    public function replicate(AuthUser $authUser, Equipment $equipment): bool
    {
        if ($authUser->hasRole('super_admin')) {
            return true;
        }

        return $authUser->can('Replicate:EquipmentResource');
    }

    public function reorder(AuthUser $authUser): bool
    {
        if ($authUser->hasRole('super_admin')) {
            return true;
        }

        return $authUser->can('Reorder:EquipmentResource');
    }

    public function export(AuthUser $authUser): bool
    {
        if ($authUser->hasRole('super_admin')) {
            return true;
        }

        return $authUser->can('Export:EquipmentResource');
    }

    public function previewExport(AuthUser $authUser): bool
    {
        if ($authUser->hasRole('super_admin')) {
            return true;
        }

        return $authUser->can('PreviewExport:EquipmentResource');
    }

    /*
     * Lifecycle actions. Each one is offered from any status except its own, so a Retired asset can be put back in
     * service; a Disposed asset is final and gets none of them.
     */

    public function allocate(AuthUser $authUser, Equipment $equipment): bool
    {
        return $equipment->isAccessory()
            && ! $equipment->isDisposed()
            && $equipment->lifecycle() !== LifecycleStatus::Allocated
            && $authUser->can('Allocate:EquipmentResource');
    }

    public function deploy(AuthUser $authUser, Equipment $equipment): bool
    {
        // Equipment and service vehicles are deployed; an accessory is allocated to an equipment instead.
        return ($equipment->isEquipmentAsset() || $equipment->isServiceVehicle())
            && ! $equipment->isDisposed()
            && ! in_array($equipment->lifecycle(), [LifecycleStatus::Deployed, LifecycleStatus::TripOut], true)
            && $authUser->can('Deploy:EquipmentResource');
    }

    public function setToIdle(AuthUser $authUser, Equipment $equipment): bool
    {
        // A unit in Trip In or Trip Out becomes Available (or Deployed) through its "Verify", which asks the details.
        return ! $equipment->isDisposed()
            && ! in_array($equipment->lifecycle(), [LifecycleStatus::Idle, LifecycleStatus::TripIn, LifecycleStatus::TripOut], true)
            && $authUser->can('SetToIdle:EquipmentResource');
    }

    public function setToMaintenance(AuthUser $authUser, Equipment $equipment): bool
    {
        return ! $equipment->isDisposed()
            && $equipment->lifecycle() !== LifecycleStatus::UnderMaintenance
            && $authUser->can('SetToMaintenance:EquipmentResource');
    }

    public function retire(AuthUser $authUser, Equipment $equipment): bool
    {
        return $equipment->isInService()
            && $authUser->can('Retire:EquipmentResource');
    }

    public function dispose(AuthUser $authUser, Equipment $equipment): bool
    {
        return ! $equipment->isDisposed()
            && $authUser->can('Dispose:EquipmentResource');
    }

    /**
     * A unit in Trip In (a deployed equipment unit that timed in) is verified (it becomes Available) or rejected
     * (back to Deployed) by the asset team.
     */
    public function verifyTripIn(AuthUser $authUser, Equipment $equipment): bool
    {
        return $equipment->lifecycle() === LifecycleStatus::TripIn
            && $authUser->can('VerifyTripIn:EquipmentResource');
    }

    public function rejectTripIn(AuthUser $authUser, Equipment $equipment): bool
    {
        return $equipment->lifecycle() === LifecycleStatus::TripIn
            && $authUser->can('RejectTripIn:EquipmentResource');
    }

    /**
     * A unit in Trip Out (an available equipment unit that timed out) is verified as a deployment, a yard transfer or
     * transit, or rejected (back to its previous status), by the asset team.
     */
    public function verifyTripOut(AuthUser $authUser, Equipment $equipment): bool
    {
        return $equipment->lifecycle() === LifecycleStatus::TripOut
            && $authUser->can('VerifyTripOut:EquipmentResource');
    }

    public function rejectTripOut(AuthUser $authUser, Equipment $equipment): bool
    {
        return $equipment->lifecycle() === LifecycleStatus::TripOut
            && $authUser->can('RejectTripOut:EquipmentResource');
    }
}
