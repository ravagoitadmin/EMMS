<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The companies units are deployed to (leased out). A deployment keeps the lessee's id and name on the
     * lifecycle log, so the history survives a rename.
     */
    public function up(): void
    {
        Schema::create('lessees', function (Blueprint $table): void {
            $table->id();
            $table->string('company_name')->unique();
            $table->string('contact_person')->nullable();
            $table->string('contact_number', 50)->nullable();
            $table->string('email')->nullable();
            $table->text('address')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::table('lifecycle_logs', function (Blueprint $table): void {
            $table->unsignedBigInteger('lessee_id')->nullable()->index();
            $table->string('lessee_name')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('lifecycle_logs', function (Blueprint $table): void {
            $table->dropColumn(['lessee_id', 'lessee_name']);
        });

        Schema::dropIfExists('lessees');
    }
};
