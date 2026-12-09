<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /** @var array<string, list<string>> role => abilities it starts with; any other role gets them in Shield */
    private const GRANTS = [
        'super_admin' => ['ViewAny', 'View', 'Create', 'Update', 'Respond'],
        'asset_admin' => ['ViewAny', 'View', 'Create', 'Update'],
        'asset_manager' => ['ViewAny', 'View', 'Create', 'Update'],
        'manager' => ['ViewAny', 'View', 'Respond'],
    ];

    public function up(): void
    {
        if (! Schema::hasTable('permissions') || ! Schema::hasTable('role_has_permissions')) {
            return;
        }

        foreach (self::GRANTS as $roleName => $abilities) {
            $roleId = DB::table('roles')->where('name', $roleName)->where('guard_name', 'web')->value('id');

            foreach ($abilities as $ability) {
                $name = "{$ability}:ArrivalReportResource";

                DB::table('permissions')->insertOrIgnore(['name' => $name, 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now()]);

                $permissionId = DB::table('permissions')->where('name', $name)->where('guard_name', 'web')->value('id');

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

        foreach (['ViewAny', 'View', 'Create', 'Update', 'Respond'] as $ability) {
            DB::table('permissions')->where('name', "{$ability}:ArrivalReportResource")->delete();
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
