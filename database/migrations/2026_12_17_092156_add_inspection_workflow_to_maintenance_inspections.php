<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

/**
 * Technicians and verifiers do their part of a maintenance inspection in EMS (it used to be AppSheet):
 *
 *  - maintenance_inspection_assignments: who is a technician / verifier of an inspection (the emails kept as text on
 *    the inspection stay as history). Filled here from those emails.
 *  - photo columns for the request, the technician's submission and the verifier's decision, and when they happened.
 *  - tickable permissions on MaintenanceInspectionResource, with defaults for the roles that need them.
 */
return new class extends Migration
{
    /** @var array<string, list<string>> role => permissions it starts with */
    private const DEFAULTS = [
        'manager' => ['ViewAny', 'View', 'ViewDepartment', 'Create', 'Approve', 'Cancel'],
        'technician' => ['ViewAny', 'View', 'Answer'],
        'verifier' => ['ViewAny', 'View', 'Verify'],
        'asset_admin' => ['ViewAny', 'View', 'Request'],
        'asset_manager' => ['ViewAny', 'View', 'Request'],
    ];

    private const ALL = ['ViewAny', 'View', 'ViewDepartment', 'Create', 'Request', 'Approve', 'Answer', 'Verify', 'Cancel'];

    public function up(): void
    {
        // MariaDB cannot roll back a table change, so a failed earlier run may have left this table behind.
        Schema::dropIfExists('maintenance_inspection_assignments');

        Schema::create('maintenance_inspection_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('maintenance_inspection_id');
            // A short name: the default one is longer than MariaDB's 64-character limit.
            $table->foreign('maintenance_inspection_id', 'inspection_assignment_inspection_fk')
                ->references('id')->on('maintenance_inspections')->cascadeOnDelete();
            $table->unsignedBigInteger('user_id')->index();
            $table->string('role', 12);
            $table->unique(['maintenance_inspection_id', 'user_id', 'role'], 'inspection_assignment_unique');
        });

        Schema::table('maintenance_inspections', function (Blueprint $table) {
            $table->json('request_attachments')->nullable();
            $table->json('tech_attachments')->nullable();
            $table->json('verifier_attachments')->nullable();
            $table->dateTime('submitted_at')->nullable();
            $table->dateTime('verified_at')->nullable();
        });

        $this->backfillAssignments();
        $this->grantPermissions();
    }

    public function down(): void
    {
        Schema::table('maintenance_inspections', function (Blueprint $table) {
            $table->dropColumn(['request_attachments', 'tech_attachments', 'verifier_attachments', 'submitted_at', 'verified_at']);
        });

        Schema::dropIfExists('maintenance_inspection_assignments');

        if (Schema::hasTable('permissions')) {
            DB::table('permissions')->whereIn('name', array_map(fn (string $ability): string => "{$ability}:MaintenanceInspectionResource", ['ViewDepartment', 'Create', 'Request', 'Approve', 'Answer', 'Verify', 'Cancel']))->delete();
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }
    }

    private function backfillAssignments(): void
    {
        if (! Schema::hasTable('app_users')) {
            return;
        }

        $userIds = DB::table('app_users')->whereNotNull('user_email')->pluck('user_id', 'user_email')
            ->mapWithKeys(fn ($id, $email): array => [strtolower(trim($email)) => $id]);

        DB::table('maintenance_inspections')->select(['id', 'technicians', 'verifiers'])->orderBy('id')->chunkById(200, function ($inspections) use ($userIds): void {
            $rows = [];

            foreach ($inspections as $inspection) {
                foreach (['technician' => $inspection->technicians, 'verifier' => $inspection->verifiers] as $role => $emails) {
                    foreach (array_filter(array_map('trim', explode(',', (string) $emails))) as $email) {
                        $userId = $userIds[strtolower($email)] ?? null;

                        if ($userId !== null) {
                            $rows["{$inspection->id}-{$userId}-{$role}"] = ['maintenance_inspection_id' => $inspection->id, 'user_id' => $userId, 'role' => $role];
                        }
                    }
                }
            }

            DB::table('maintenance_inspection_assignments')->insert(array_values($rows));
        });
    }

    private function grantPermissions(): void
    {
        if (! Schema::hasTable('permissions') || ! Schema::hasTable('role_has_permissions')) {
            return;
        }

        foreach (self::ALL as $ability) {
            DB::table('permissions')->insertOrIgnore(['name' => "{$ability}:MaintenanceInspectionResource", 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now()]);
        }

        $permissionId = fn (string $ability): ?int => DB::table('permissions')->where('name', "{$ability}:MaintenanceInspectionResource")->where('guard_name', 'web')->value('id');
        $grant = function (int $roleId, string $ability) use ($permissionId): void {
            DB::table('role_has_permissions')->insertOrIgnore(['permission_id' => $permissionId($ability), 'role_id' => $roleId]);
        };

        // Roles that could already open inspections (e.g. execom) keep seeing their department's. Read before the
        // defaults below, which would otherwise count technicians and verifiers too.
        $viewers = DB::table('role_has_permissions')->where('permission_id', $permissionId('ViewAny'))->pluck('role_id');

        foreach (self::DEFAULTS as $roleName => $abilities) {
            $roleId = DB::table('roles')->where('name', $roleName)->where('guard_name', 'web')->value('id');

            foreach ($roleId === null ? [] : $abilities as $ability) {
                $grant($roleId, $ability);
            }
        }

        foreach ($viewers as $roleId) {
            $grant($roleId, 'ViewDepartment');
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
