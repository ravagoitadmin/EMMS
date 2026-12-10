<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\AssetMovement;
use App\Models\EquipmentMovement;
use Illuminate\Foundation\Auth\User as AuthUser;

/**
 * The movements are the trips shown another way, so the same people see them (the trips' "View Any" in Shield).
 */
class EquipmentMovementPolicy
{
    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser->can('viewAny', AssetMovement::class);
    }

    public function view(AuthUser $authUser, EquipmentMovement $equipmentMovement): bool
    {
        return $authUser->can('viewAny', AssetMovement::class);
    }

    public function create(AuthUser $authUser): bool
    {
        return false;
    }

    public function update(AuthUser $authUser, EquipmentMovement $equipmentMovement): bool
    {
        return false;
    }

    public function delete(AuthUser $authUser, EquipmentMovement $equipmentMovement): bool
    {
        return false;
    }

    public function deleteAny(AuthUser $authUser): bool
    {
        return false;
    }
}
