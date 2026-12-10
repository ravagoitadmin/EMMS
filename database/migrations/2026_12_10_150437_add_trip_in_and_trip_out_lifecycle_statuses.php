<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @var list<array{status_id: string, status_title: string, status_color: string, status_icon: string}> */
    private const STATUSES = [
        ['status_id' => 'tin', 'status_title' => 'Trip In', 'status_color' => 'info', 'status_icon' => 'heroicon-o-arrow-down-tray'],
        ['status_id' => 'tout', 'status_title' => 'Trip Out', 'status_color' => 'warning', 'status_icon' => 'heroicon-o-arrow-up-tray'],
    ];

    /** @var list<array{a_id: string, a_present_tense: string, a_past_tense: string, a_icon: string}> */
    private const ACTIONS = [
        ['a_id' => 'tin', 'a_present_tense' => 'Trip in', 'a_past_tense' => 'Timed in', 'a_icon' => 'heroicon-o-arrow-down-tray'],
        ['a_id' => 'vtin', 'a_present_tense' => 'Verify trip in', 'a_past_tense' => 'Trip in verified', 'a_icon' => 'heroicon-o-check-badge'],
        ['a_id' => 'rtin', 'a_present_tense' => 'Reject trip in', 'a_past_tense' => 'Trip in rejected', 'a_icon' => 'heroicon-o-x-circle'],
        ['a_id' => 'tout', 'a_present_tense' => 'Trip out', 'a_past_tense' => 'Timed out', 'a_icon' => 'heroicon-o-arrow-up-tray'],
        ['a_id' => 'vtout', 'a_present_tense' => 'Verify trip out', 'a_past_tense' => 'Trip out verified', 'a_icon' => 'heroicon-o-check-badge'],
        ['a_id' => 'rtout', 'a_present_tense' => 'Reject trip out', 'a_past_tense' => 'Trip out rejected', 'a_icon' => 'heroicon-o-x-circle'],
    ];

    /**
     * "Trip In": a deployed equipment unit that timed in waits here until the asset team verifies it (it becomes
     * Available) or rejects it (it goes back to Deployed). "Trip Out": an available equipment unit that timed out waits
     * until it is verified as a deployment (Deployed) or a yard transfer (Available at the other yard), or rejected (back
     * to its previous status). The actions logged for each step come with them.
     */
    public function up(): void
    {
        if (Schema::hasTable('statuses')) {
            DB::table('statuses')->insertOrIgnore(self::STATUSES);
        }

        if (Schema::hasTable('actions')) {
            DB::table('actions')->insertOrIgnore(self::ACTIONS);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('actions')) {
            DB::table('actions')->whereIn('a_id', array_column(self::ACTIONS, 'a_id'))->delete();
        }

        if (Schema::hasTable('statuses')) {
            DB::table('statuses')->whereIn('status_id', array_column(self::STATUSES, 'status_id'))->delete();
        }
    }
};
