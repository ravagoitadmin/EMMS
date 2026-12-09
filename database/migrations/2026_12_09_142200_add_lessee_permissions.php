<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    private const ABILITIES = ['ViewAny', 'View', 'Create', 'Update', 'Delete'];

    /** Roles that start out managing the lessee list; any other role gets it in Shield. */
    private const ROLES = ['super_admin', 'asset_admin', 'asset_manager'];

    public function up(): void
    {
        if (! Schema::hasTable('permissions') || ! Schema::hasTable('role_has_permissions')) {
            return;
        }

        foreach (self::ABILITIES as $ability) {
            $name = "{$ability}:LesseeResource";

            DB::table('permissions')->insertOrIgnore([
                'name' => $name,
                'guard_name' => 'web',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $permissionId = DB::table('permissions')->where('name', $name)->where('guard_name', 'web')->value('id');

            foreach (self::ROLES as $roleName) {
                $roleId = DB::table('roles')->where('name', $roleName)->where('guard_name', 'web')->value('id');

                if ($roleId !== null && $permissionId !== null) {
                    DB::table('role_has_permissions')->insertOrIgnore(['permission_id' => $permissionId, 'role_id' => $roleId]);
                }
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        if (! Schema::hasTable('permissions')) {
            return;
        }

        foreach (self::ABILITIES as $ability) {
            DB::table('permissions')->where('name', "{$ability}:LesseeResource")->delete();
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
