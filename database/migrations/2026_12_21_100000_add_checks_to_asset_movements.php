<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Every equipment "Out" and "In" gets its own check (Waiting, Verified or Rejected), kept on the trip and shown
     * on Equipment Movements. A lifecycle log made by a reading keeps the status the unit had before it, to go back
     * to when the reading is rejected.
     */
    public function up(): void
    {
        DB::statement('DROP VIEW IF EXISTS equipment_movements');

        if (! Schema::hasColumn('asset_movements', 'out_check')) {
            Schema::table('asset_movements', function (Blueprint $table): void {
                foreach (['out', 'in'] as $side) {
                    $table->string("{$side}_check", 10)->nullable();
                    $table->unsignedBigInteger("{$side}_checked_by")->nullable();
                    $table->dateTime("{$side}_checked_at")->nullable();
                    $table->text("{$side}_check_remarks")->nullable();
                }
            });
        }

        if (Schema::hasTable('lifecycle_logs') && ! Schema::hasColumn('lifecycle_logs', 'previous_status_id')) {
            Schema::table('lifecycle_logs', function (Blueprint $table): void {
                $table->string('previous_status_id')->nullable();
            });
        }

        // SQLite gives a computed column no type, so a lookup by an id sent as text ("2") would find nothing there.
        $outId = DB::getDriverName() === 'sqlite' ? 'CAST(id * 2 AS INTEGER)' : 'id * 2';
        $inId = DB::getDriverName() === 'sqlite' ? 'CAST(id * 2 + 1 AS INTEGER)' : 'id * 2 + 1';

        DB::statement(<<<SQL
            CREATE VIEW equipment_movements AS
            SELECT {$outId} AS id, id AS asset_movement_id, asset_id, tag_id, 'out' AS direction, time_out AS moved_at,
                   yard_out_id AS yard_id, CASE WHEN manual_out_by IS NULL THEN 0 ELSE 1 END AS is_manual,
                   out_check AS check_status
            FROM asset_movements
            WHERE time_out IS NOT NULL AND disregarded_at IS NULL
            UNION ALL
            SELECT {$inId}, id, asset_id, tag_id, 'in', time_in,
                   yard_in_id, CASE WHEN manual_in_by IS NULL THEN 0 ELSE 1 END,
                   in_check
            FROM asset_movements
            WHERE time_in IS NOT NULL AND disregarded_at IS NULL
            SQL);

        $this->backfill();
    }

    /**
     * Fills the new columns for readings already there: what was verified or rejected before (from the unit's
     * history), and what is waiting now (the newest reading of a unit in Trip Out or Trip In). Every other older
     * reading stays empty ("Not checked").
     */
    public function backfill(): void
    {
        if (Schema::hasTable('lifecycle_logs')) {
            DB::table('lifecycle_logs')
                ->whereIn('action_id', ['vtout', 'rtout', 'vtin', 'rtin'])
                ->orderBy('id')
                ->each(function (object $check): void {
                    $this->backfillCheck($check);
                });
        }

        $equipmentTypeId = DB::table('asset_types')->where('code', 'EQM')->value('id');

        foreach (['out' => 'tout', 'in' => 'tin'] as $side => $status) {
            $units = DB::table('equipment_units')
                ->where('asset_type_id', $equipmentTypeId)
                ->where('lifecycle_status_id', $status)
                ->pluck('eqm_id');

            foreach ($units as $unitId) {
                $tripId = DB::table('asset_movements')
                    ->where('asset_id', $unitId)
                    ->whereNull('disregarded_at')
                    ->whereNotNull("time_{$side}")
                    ->orderByDesc("time_{$side}")
                    ->orderByDesc('id')
                    ->value('id');

                DB::table('asset_movements')->where('id', $tripId)->whereNull("{$side}_check")->update(["{$side}_check" => 'waiting']);
            }
        }
    }

    public function down(): void
    {
        DB::statement('DROP VIEW IF EXISTS equipment_movements');

        Schema::table('asset_movements', function (Blueprint $table): void {
            foreach (['out', 'in'] as $side) {
                $table->dropColumn(["{$side}_check", "{$side}_checked_by", "{$side}_checked_at", "{$side}_check_remarks"]);
            }
        });

        if (Schema::hasColumn('lifecycle_logs', 'previous_status_id')) {
            Schema::table('lifecycle_logs', function (Blueprint $table): void {
                $table->dropColumn('previous_status_id');
            });
        }

        (require database_path('migrations/2026_12_10_090000_create_equipment_movements_view.php'))->up();
    }

    private function backfillCheck(object $check): void
    {
        $side = str_ends_with($check->action_id, 'tout') ? 'out' : 'in';

        // The reading this verify or reject was about: the last one before it.
        $reading = DB::table('lifecycle_logs')
            ->where('asset_id', $check->asset_id)
            ->where('action_id', $side === 'out' ? 'tout' : 'tin')
            ->where('id', '<', $check->id)
            ->orderByDesc('id')
            ->first();

        if ($reading === null) {
            return;
        }

        // A time out is logged at the time out itself; a time in was logged when it was saved, after the time in.
        // Disregarded trips count here: a check of one of them must not land on an earlier reading.
        $tripId = DB::table('asset_movements')
            ->where('asset_id', $check->asset_id)
            ->when(
                $side === 'out',
                fn ($trips) => $trips->where('time_out', $reading->logged_at),
                fn ($trips) => $trips->where('time_in', '<=', $reading->logged_at)->orderByDesc('time_in'),
            )
            ->value('id');

        DB::table('asset_movements')->where('id', $tripId)->update([
            "{$side}_check" => str_starts_with($check->action_id, 'v') ? 'verified' : 'rejected',
            "{$side}_checked_by" => $check->performed_by ?? null,
            "{$side}_checked_at" => $check->logged_at,
            "{$side}_check_remarks" => $check->remarks ?? null,
        ]);
    }
};
