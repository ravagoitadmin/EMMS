<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * EMS keeps its own passwords (they used to live in the company users directory). Empty for people who sign in
     * with Google only or have not set one yet; `users:import-passwords` copies the existing ones once.
     */
    public function up(): void
    {
        Schema::table('app_users', function (Blueprint $table) {
            $table->string('password')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('app_users', function (Blueprint $table) {
            $table->dropColumn('password');
        });
    }
};
