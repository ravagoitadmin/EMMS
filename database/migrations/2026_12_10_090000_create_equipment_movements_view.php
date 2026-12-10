<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Every time an equipment or service vehicle went out or came in, one row each, read from the trips (one per
     * unit, not per RFID tag). A view, so it is always the same as the trips. Disregarded trips are left out.
     * Ids: the trip id times two for the time out, plus one for the time in.
     */
    public function up(): void
    {
        DB::statement('DROP VIEW IF EXISTS equipment_movements');

        // SQLite gives a computed column no type, so a lookup by an id sent as text ("2") would find nothing there.
        $outId = DB::getDriverName() === 'sqlite' ? 'CAST(id * 2 AS INTEGER)' : 'id * 2';
        $inId = DB::getDriverName() === 'sqlite' ? 'CAST(id * 2 + 1 AS INTEGER)' : 'id * 2 + 1';

        DB::statement(<<<SQL
            CREATE VIEW equipment_movements AS
            SELECT {$outId} AS id, id AS asset_movement_id, asset_id, tag_id, 'out' AS direction, time_out AS moved_at,
                   yard_out_id AS yard_id, CASE WHEN manual_out_by IS NULL THEN 0 ELSE 1 END AS is_manual
            FROM asset_movements
            WHERE time_out IS NOT NULL AND disregarded_at IS NULL
            UNION ALL
            SELECT {$inId}, id, asset_id, tag_id, 'in', time_in,
                   yard_in_id, CASE WHEN manual_in_by IS NULL THEN 0 ELSE 1 END
            FROM asset_movements
            WHERE time_in IS NOT NULL AND disregarded_at IS NULL
            SQL);
    }

    public function down(): void
    {
        DB::statement('DROP VIEW IF EXISTS equipment_movements');
    }
};
