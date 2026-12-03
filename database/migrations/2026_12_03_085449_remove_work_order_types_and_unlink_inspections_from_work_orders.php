<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

/**
 * Inspections are now created in EMS on their own, so work orders no longer have a type (Inspection / Installation /
 * Repair) and inspections no longer point to a work order. Removes:
 *  - work_orders.wo_type_id and the work_order_types table (with the Work Order Types screen's permissions);
 *  - work_orders.wo_insi_id (link to the old inspection items, unused since the legacy inspections were moved);
 *  - maintenance_inspections.work_order_no (the work order number pasted in AppSheet).
 *
 * The dropped values cannot be restored by down(): back up the database before migrating.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->dropColumnWithItsKeys('work_orders', 'wo_type_id');
        $this->dropColumnWithItsKeys('work_orders', 'wo_insi_id');

        Schema::dropIfExists('work_order_types');

        $this->dropColumnWithItsKeys('maintenance_inspections', 'work_order_no');

        if (Schema::hasTable('permissions')) {
            DB::table('permissions')->where('name', 'like', '%:WorkOrderTypeResource')->delete();

            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }
    }

    /**
     * Drops the column, first dropping the foreign keys and indexes on it that this database really has (servers set
     * up at different times may differ).
     */
    private function dropColumnWithItsKeys(string $table, string $column): void
    {
        if (! Schema::hasTable($table) || ! Schema::hasColumn($table, $column)) {
            return;
        }

        // SQLite keys have no name: those are dropped by column.
        $foreignKeys = collect(Schema::getForeignKeys($table))
            ->filter(fn (array $key): bool => $key['columns'] === [$column])
            ->map(fn (array $key): string|array => filled($key['name'] ?? null) ? $key['name'] : [$column]);

        $indexes = collect(Schema::getIndexes($table))
            ->filter(fn (array $index): bool => $index['columns'] === [$column] && ! $index['primary'])
            ->pluck('name')
            ->reject(fn (string $name): bool => $foreignKeys->contains($name));

        Schema::table($table, function (Blueprint $blueprint) use ($foreignKeys): void {
            foreach ($foreignKeys as $key) {
                $blueprint->dropForeign($key);
            }
        });

        Schema::table($table, function (Blueprint $blueprint) use ($indexes): void {
            foreach ($indexes as $name) {
                $blueprint->dropIndex($name);
            }
        });

        Schema::table($table, function (Blueprint $blueprint) use ($column): void {
            $blueprint->dropColumn($column);
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('work_order_types')) {
            Schema::create('work_order_types', function (Blueprint $table) {
                $table->id();
                $table->string('code', 20)->unique();
                $table->string('type')->unique();
            });

            DB::table('work_order_types')->insert([
                ['id' => 1, 'code' => 'IN', 'type' => 'Inspection'],
                ['id' => 2, 'code' => 'INST', 'type' => 'Installation'],
                ['id' => 3, 'code' => 'REP', 'type' => 'Repair'],
            ]);
        }

        if (! Schema::hasColumn('work_orders', 'wo_insi_id')) {
            Schema::table('work_orders', function (Blueprint $table) {
                $table->unsignedBigInteger('wo_insi_id')->nullable();
            });
        }

        if (! Schema::hasColumn('work_orders', 'wo_type_id')) {
            Schema::table('work_orders', function (Blueprint $table) {
                $table->unsignedBigInteger('wo_type_id')->nullable()->after('wo_insi_id');
                $table->foreign('wo_type_id')->references('id')->on('work_order_types')->restrictOnDelete();
            });
        }

        if (! Schema::hasColumn('maintenance_inspections', 'work_order_no')) {
            Schema::table('maintenance_inspections', function (Blueprint $table) {
                $table->string('work_order_no')->nullable()->index()->after('checklist_name');
            });
        }
    }
};
