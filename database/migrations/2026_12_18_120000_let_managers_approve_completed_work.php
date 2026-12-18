<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/**
 * Whoever may send completed work back may also approve it. Managers could send it back but not approve it: they used
 * to complete work orders themselves, and the permission that replaced that was never ticked for them.
 */
return new class extends Migration
{
    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $sendBack = Permission::query()->where('name', 'RejectCompletion:WorkOrderResource')->first();

        if ($sendBack === null) {
            return;
        }

        $approve = Permission::findOrCreate('ApproveCompletion:WorkOrderResource', $sendBack->guard_name);

        foreach ($sendBack->roles as $role) {
            $role->givePermissionTo($approve);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /** Nothing to undo: which roles may approve is managed in Roles & Permissions. */
    public function down(): void {}
};
