<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

/**
 * Technicians get the WO Updates page too. The permissions themselves were created by the earlier migration; they are
 * switched on and off per role in Shield.
 */
return new class extends Migration
{
    private const PERMISSIONS = ['ViewAny:WorkOrderUpdateResource', 'View:WorkOrderUpdateResource'];

    public function up(): void
    {
        if (! Schema::hasTable('permissions') || ! Schema::hasTable('role_has_permissions')) {
            return;
        }

        $roleIds = DB::table('roles')->where('name', 'technician')->where('guard_name', 'web')->pluck('id');
        $permissionIds = DB::table('permissions')->whereIn('name', self::PERMISSIONS)->where('guard_name', 'web')->pluck('id');

        foreach ($roleIds as $roleId) {
            foreach ($permissionIds as $permissionId) {
                DB::table('role_has_permissions')->insertOrIgnore(['permission_id' => $permissionId, 'role_id' => $roleId]);
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        if (! Schema::hasTable('permissions') || ! Schema::hasTable('role_has_permissions')) {
            return;
        }

        DB::table('role_has_permissions')
            ->whereIn('role_id', DB::table('roles')->where('name', 'technician')->where('guard_name', 'web')->pluck('id'))
            ->whereIn('permission_id', DB::table('permissions')->whereIn('name', self::PERMISSIONS)->where('guard_name', 'web')->pluck('id'))
            ->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
