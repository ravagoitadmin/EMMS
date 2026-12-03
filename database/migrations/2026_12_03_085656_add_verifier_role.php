<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

/**
 * Verifiers approve or reject a technician's inspection in AppSheet. They are now kept in EMS (like technicians)
 * and sent to the AppSheet "users" / "user_role" tabs.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('roles')) {
            return;
        }

        DB::table('roles')->insertOrIgnore([
            'name' => 'verifier',
            'guard_name' => 'web',
            'created_at' => now(),
            'updated_at' => now(),
        ] + (Schema::hasColumn('roles', 'display_name') ? ['display_name' => 'Verifier'] : []));

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        if (! Schema::hasTable('roles')) {
            return;
        }

        DB::table('roles')->where('name', 'verifier')->where('guard_name', 'web')->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
