<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Lessee;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User as AuthUser;

class LesseePolicy
{
    use HandlesAuthorization;

    public function viewAny(AuthUser $authUser): bool
    {
        if ($authUser->hasRole('super_admin')) {
            return true;
        }

        return $authUser->can('ViewAny:LesseeResource');
    }

    public function view(AuthUser $authUser, Lessee $lessee): bool
    {
        if ($authUser->hasRole('super_admin')) {
            return true;
        }

        return $authUser->can('View:LesseeResource');
    }

    public function create(AuthUser $authUser): bool
    {
        if ($authUser->hasRole('super_admin')) {
            return true;
        }

        return $authUser->can('Create:LesseeResource');
    }

    public function update(AuthUser $authUser, Lessee $lessee): bool
    {
        if ($authUser->hasRole('super_admin')) {
            return true;
        }

        return $authUser->can('Update:LesseeResource');
    }

    public function delete(AuthUser $authUser, Lessee $lessee): bool
    {
        // A lessee in any history is only switched off, even for a super admin.
        if ($lessee->isUsed()) {
            return false;
        }

        if ($authUser->hasRole('super_admin')) {
            return true;
        }

        return $authUser->can('Delete:LesseeResource');
    }

    public function deleteAny(AuthUser $authUser): bool
    {
        if ($authUser->hasRole('super_admin')) {
            return true;
        }

        return $authUser->can('DeleteAny:LesseeResource');
    }

    public function restore(AuthUser $authUser, Lessee $lessee): bool
    {
        if ($authUser->hasRole('super_admin')) {
            return true;
        }

        return $authUser->can('Restore:LesseeResource');
    }

    public function forceDelete(AuthUser $authUser, Lessee $lessee): bool
    {
        if ($authUser->hasRole('super_admin')) {
            return true;
        }

        return $authUser->can('ForceDelete:LesseeResource');
    }

    public function forceDeleteAny(AuthUser $authUser): bool
    {
        if ($authUser->hasRole('super_admin')) {
            return true;
        }

        return $authUser->can('ForceDeleteAny:LesseeResource');
    }

    public function restoreAny(AuthUser $authUser): bool
    {
        if ($authUser->hasRole('super_admin')) {
            return true;
        }

        return $authUser->can('RestoreAny:LesseeResource');
    }

    public function replicate(AuthUser $authUser, Lessee $lessee): bool
    {
        if ($authUser->hasRole('super_admin')) {
            return true;
        }

        return $authUser->can('Replicate:LesseeResource');
    }

    public function reorder(AuthUser $authUser): bool
    {
        if ($authUser->hasRole('super_admin')) {
            return true;
        }

        return $authUser->can('Reorder:LesseeResource');
    }
}
