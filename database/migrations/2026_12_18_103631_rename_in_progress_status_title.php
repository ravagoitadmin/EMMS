<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** "In-Progress" reads "In Progress", in the status list and in the history already written. */
    public function up(): void
    {
        $this->rename('In-Progress', 'In Progress');
    }

    public function down(): void
    {
        $this->rename('In Progress', 'In-Progress');
    }

    private function rename(string $from, string $to): void
    {
        DB::table('statuses')->where('status_id', 'inprog')->update(['status_title' => $to]);
        DB::table('work_order_logs')->where('wol_status_log', $from)->update(['wol_status_log' => $to]);
    }
};
