<?php

namespace Tests\Feature;

use App\Models\AssetType;
use App\Models\Equipment;
use App\Models\LifecycleLog;
use App\Models\Location;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class CleanStatusLocationsTest extends TestCase
{
    private Location $sold;

    private Location $verify;

    private Location $yard;

    protected function setUp(): void
    {
        parent::setUp();

        config(['activitylog.enabled' => false]);

        Schema::create('asset_types', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 10)->unique();
            $table->string('name')->unique();
        });
        Schema::create('locations', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->unsignedBigInteger('parent_id')->nullable();
        });
        Schema::create('equipment_units', function (Blueprint $table): void {
            $table->id('eqm_id');
            $table->unsignedBigInteger('asset_type_id')->nullable();
            $table->unsignedBigInteger('parent_id')->nullable();
            $table->unsignedBigInteger('location_id')->nullable();
            $table->string('lifecycle_status_id')->nullable()->default('idle');
            $table->unsignedBigInteger('eqm_eqmm_id')->nullable();
            $table->string('eqm_name');
            $table->string('eqm_prc_code')->nullable();
        });
        Schema::create('lifecycle_logs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('asset_id');
            $table->string('action_id');
            $table->string('status_id');
            $table->unsignedBigInteger('deploy_to_loc_id')->nullable();
            $table->string('deploy_to_loc_name')->nullable();
            $table->unsignedBigInteger('lessee_id')->nullable();
            $table->string('lessee_name')->nullable();
            $table->unsignedBigInteger('allocate_to_equipment_id')->nullable();
            $table->string('allocate_to_equipment_name')->nullable();
            $table->text('remarks')->nullable();
            $table->unsignedBigInteger('performed_by')->nullable();
            $table->string('performed_by_name')->nullable();
            $table->timestamp('logged_at');
        });
        Schema::create('asset_edit_logs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('asset_id');
            $table->json('changes');
            $table->unsignedBigInteger('performed_by')->nullable();
            $table->timestamp('logged_at');
        });
        Schema::create('asset_tag_logs', function (Blueprint $table): void {
            $table->id();
            $table->dateTime('detected_at');
            $table->string('tag_id');
            $table->unsignedBigInteger('yard_id');
            $table->string('status');
        });
        Schema::create('statuses', function (Blueprint $table): void {
            $table->string('status_id')->primary();
            $table->string('status_title');
        });
        DB::table('statuses')->insert([['status_id' => 'idle', 'status_title' => 'Available'], ['status_id' => 'ret', 'status_title' => 'Retired'], ['status_id' => 'dsp', 'status_title' => 'Disposed']]);
        AssetType::flushIdCache();

        $this->sold = Location::create(['name' => 'SOLD']);
        $this->verify = Location::create(['name' => 'FOR VERIFICATION']);
        $this->yard = Location::create(['name' => 'Valenzuela Yard']);
        Location::create(['name' => 'NOT EXISTING']);
        Location::create(['name' => ' not  existing ']);
    }

    protected function tearDown(): void
    {
        AssetType::flushIdCache();

        parent::tearDown();
    }

    public function test_the_preview_lists_everything_and_changes_nothing(): void
    {
        Equipment::factory()->equipment()->create(['eqm_prc_code' => 'SOLD-1', 'location_id' => $this->sold->id, 'lifecycle_status_id' => 'ret']);
        Equipment::factory()->equipment()->create(['eqm_prc_code' => 'CHECK-1', 'location_id' => $this->verify->id]);

        $this->artisan('assets:clean-status-locations')
            ->expectsOutputToContain('Preview only')
            ->assertSuccessful();

        $this->assertSame(5, Location::query()->count());
        $this->assertSame(0, LifecycleLog::query()->count());
        $this->assertSame('ret', Equipment::query()->where('eqm_prc_code', 'SOLD-1')->value('lifecycle_status_id'));
    }

    public function test_execute_disposes_the_sold_assets_clears_disposed_locations_and_deletes_the_empty_status_locations(): void
    {
        $sold = Equipment::factory()->equipment()->create(['eqm_prc_code' => 'SOLD-1', 'location_id' => $this->sold->id, 'lifecycle_status_id' => 'ret']);
        $soldWithAccessory = Equipment::factory()->equipment()->create(['eqm_prc_code' => 'SOLD-2', 'location_id' => $this->sold->id, 'lifecycle_status_id' => 'idle']);
        Equipment::factory()->accessory($soldWithAccessory)->create(['eqm_prc_code' => 'HOOK-1', 'lifecycle_status_id' => 'alc']);
        $alreadyDisposed = Equipment::factory()->equipment()->create(['eqm_prc_code' => 'GONE-1', 'location_id' => $this->yard->id, 'lifecycle_status_id' => 'dsp']);
        $toCheck = Equipment::factory()->equipment()->create(['eqm_prc_code' => 'CHECK-1', 'location_id' => $this->verify->id]);

        $this->artisan('assets:clean-status-locations', ['--execute' => true, '--force' => true])
            ->expectsOutputToContain('Disposed 1 asset(s) at SOLD, cleared the location of 1 disposed asset(s) and deleted 2 status location(s)')
            ->assertSuccessful();

        $sold->refresh();
        $this->assertSame(['dsp', null], [$sold->lifecycle_status_id, $sold->location_id]);
        $log = LifecycleLog::query()->where('asset_id', $sold->eqm_id)->sole();
        $this->assertSame(['dispose', 'dsp', 'SOLD'], [$log->action_id, $log->status_id, $log->deploy_to_loc_name]);

        // Equipment that still has an accessory allocated is left for a person to handle.
        $this->assertSame([$this->sold->id, 'idle'], [$soldWithAccessory->refresh()->location_id, $soldWithAccessory->lifecycle_status_id]);
        $this->assertNull($alreadyDisposed->refresh()->location_id);
        $this->assertSame($this->verify->id, $toCheck->refresh()->location_id);

        // Both NOT EXISTING are gone; SOLD (still used by SOLD-2) and FOR VERIFICATION (CHECK-1) stay.
        $this->assertEqualsCanonicalizing(['SOLD', 'FOR VERIFICATION', 'Valenzuela Yard'], Location::query()->pluck('name')->all());
    }

    public function test_sold_is_deleted_once_all_its_assets_are_disposed(): void
    {
        Equipment::factory()->equipment()->create(['eqm_prc_code' => 'SOLD-1', 'location_id' => $this->sold->id, 'lifecycle_status_id' => 'ret']);

        $this->artisan('assets:clean-status-locations', ['--execute' => true, '--force' => true])->assertSuccessful();

        $this->assertFalse(Location::query()->whereKey($this->sold->id)->exists());
        // The disposal log still says where the asset was.
        $this->assertSame('SOLD', LifecycleLog::query()->value('deploy_to_loc_name'));
    }

    public function test_a_location_with_rfid_history_is_kept(): void
    {
        DB::table('asset_tag_logs')->insert(['detected_at' => now(), 'tag_id' => 'T1', 'yard_id' => $this->sold->id, 'status' => 'IN']);

        $this->artisan('assets:clean-status-locations', ['--execute' => true, '--force' => true])
            ->expectsOutputToContain('Kept "SOLD')
            ->assertSuccessful();

        $this->assertTrue(Location::query()->whereKey($this->sold->id)->exists());
    }

    public function test_answering_no_changes_nothing(): void
    {
        $this->artisan('assets:clean-status-locations', ['--execute' => true])
            ->expectsConfirmation('Dispose 0 asset(s), clear 0 location(s) and delete the empty status locations?', 'no')
            ->assertFailed();

        $this->assertSame(5, Location::query()->count());
    }
}
