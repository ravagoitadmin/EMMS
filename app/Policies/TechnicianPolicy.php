<?php

namespace App\Policies;

use App\Models\AppUser;
use App\Services\AppSheet\AppSheetMemberPusher;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User as AuthUser;

/**
 * The Members screen: a manager of a maintenance department keeps the technicians and verifiers of that department
 * (a super admin, those of every maintenance department). Other accounts, such as fellow managers, are only shown.
 */
class TechnicianPolicy
{
    use HandlesAuthorization;

    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser->can('ViewAny:TechnicianResource');
    }

    public function view(AuthUser $authUser, ?AppUser $member = null): bool
    {
        return $authUser->can('View:TechnicianResource')
            && ($member === null || $authUser->hasRole('super_admin') || ($authUser instanceof AppUser && (int) $member->user_dep_id === (int) $authUser->user_dep_id));
    }

    public function create(AuthUser $authUser): bool
    {
        return $authUser->can('Create:TechnicianResource') && self::keepsMembers($authUser);
    }

    public function update(AuthUser $authUser, ?AppUser $member = null): bool
    {
        return $authUser->can('Update:TechnicianResource') && $this->keeps($authUser, $member);
    }

    public function delete(AuthUser $authUser, ?AppUser $member = null): bool
    {
        return $authUser->can('Delete:TechnicianResource') && $this->keeps($authUser, $member);
    }

    public function deleteAny(AuthUser $authUser): bool
    {
        return $authUser->can('DeleteAny:TechnicianResource') && self::keepsMembers($authUser);
    }

    public function restore(AuthUser $authUser, ?AppUser $member = null): bool
    {
        return $authUser->can('Restore:TechnicianResource') && $this->keeps($authUser, $member);
    }

    public function forceDelete(AuthUser $authUser, ?AppUser $member = null): bool
    {
        return $authUser->can('ForceDelete:TechnicianResource') && $this->keeps($authUser, $member);
    }

    public function forceDeleteAny(AuthUser $authUser): bool
    {
        return $authUser->can('ForceDeleteAny:TechnicianResource') && self::keepsMembers($authUser);
    }

    public function restoreAny(AuthUser $authUser): bool
    {
        return $authUser->can('RestoreAny:TechnicianResource') && self::keepsMembers($authUser);
    }

    public function replicate(AuthUser $authUser): bool
    {
        return false;
    }

    public function reorder(AuthUser $authUser): bool
    {
        return false;
    }

    /** A super admin, or a manager of a maintenance department. */
    public static function keepsMembers(AuthUser $authUser): bool
    {
        if (! $authUser instanceof AppUser) {
            return false;
        }

        return $authUser->hasRole('super_admin')
            || ($authUser->hasRole('manager') && (bool) $authUser->department?->is_maintenance);
    }

    /**
     * Someone else in the user's own maintenance department (any maintenance department for a super admin) who holds
     * no role other than technician or verifier.
     */
    private function keeps(AuthUser $authUser, ?AppUser $member): bool
    {
        if (! self::keepsMembers($authUser)) {
            return false;
        }

        if ($member === null) {
            return true;
        }

        if ($member->getKey() === $authUser->getAuthIdentifier()) {
            return false;
        }

        $sameDepartment = $authUser->hasRole('super_admin')
            ? (bool) $member->department?->is_maintenance
            : $member->user_dep_id !== null && (int) $member->user_dep_id === (int) $authUser->user_dep_id;

        return $sameDepartment
            && $member->roles->pluck('name')->diff(AppSheetMemberPusher::ROLES)->isEmpty();
    }
}
