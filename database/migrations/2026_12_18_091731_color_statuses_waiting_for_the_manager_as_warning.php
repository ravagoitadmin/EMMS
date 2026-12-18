<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** Work waiting for the manager is amber, like everything else waiting for someone's decision. */
    public function up(): void
    {
        DB::table('statuses')->whereIn('status_id', ['pndwor', 'pca'])->update(['status_color' => 'warning']);
    }

    public function down(): void
    {
        DB::table('statuses')->whereIn('status_id', ['pndwor', 'pca'])->update(['status_color' => 'primary']);
    }
};
