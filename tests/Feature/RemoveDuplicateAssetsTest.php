<?php

namespace Tests\Feature;

use App\Services\Assets\DuplicateAssetFinder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class RemoveDuplicateAssetsTest extends TestCase
{
    private string $storage;

    protected function setUp(): void
    {
        parent::setUp();

        config(['activitylog.enabled' => false]);
        $this->storage = sys_get_temp_dir().'/ems-duplicates-test-'.uniqid();
        File::ensureDirectoryExists($this->storage.'/app');
        $this->app->useStoragePath($this->storage);

        Schema::create('equipment_units', function (Blueprint $table): void {
            $table->id('eqm_id');
            $table->unsignedBigInteger('asset_type_id')->nullable();
            $table->unsignedBigInteger('parent_id')->nullable();
            $table->string('lifecycle_status_id')->nullable();
            $table->string('eqm_prc_code')->nullable();
            $table->string('eqm_name');
            $table->string('eqm_plate_num')->nullable();
            $table->string('eqm_serial_num')->nullable();
            $table->string('eqm_chassis_no')->nullable();
        });
        Schema::create('work_orders', function (Blueprint $table): void {
            $table->id('wo_id');
            $table->string('wo_no');
            $table->unsignedBigInteger('wo_eqm_id');
            $table->unsignedBigInteger('wo_mt_id')->nullable();
        });
        Schema::create('aims_inspections', function (Blueprint $table): void {
            $table->id();
            $table->string('inspection_no');
            $table->string('equipment_prc_code')->nullable();
        });
        Schema::create('equipment_tasks_schedules', function (Blueprint $table): void {
            $table->id('ets_id');
            $table->unsignedBigInteger('ets_eqm_id');
            $table->unsignedBigInteger('ets_dep_id');
            $table->unsignedBigInteger('ets_task_id');
        });
        Schema::create('lifecycle_logs', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('asset_id');
            $table->string('action_id');
        });
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->storage);

        parent::tearDown();
    }

    private function asset(string $code, string $name, string $status, array $extra = []): int
    {
        return DB::table('equipment_units')->insertGetId(['eqm_prc_code' => $code, 'eqm_name' => $name, 'lifecycle_status_id' => $status, 'asset_type_id' => 1] + $extra);
    }

    public function test_it_sorts_the_copies_into_certain_check_and_not_duplicates(): void
    {
        $this->asset('XC30 #12', 'XCMG QY30 #12', 'dep');
        $this->asset('EQ415', 'XC30 #12', 'ret');                                     // old numbering: name is the current code
        $this->asset('GNIE #1', 'Genie Manlift Z60/34 #1', 'idle');
        $this->asset('GENIE #1', 'Genie Manlift Z60/34 #1', 'ret');                   // same name, new code
        $this->asset('KDE67#1', 'Tower Light 5 KVA 4 Lamps #1', 'idle');
        $this->asset('TL 5 #1', 'Tower Light 5 KVA #1', 'ret');                       // alike: check
        $this->asset('HBT3#8', 'Hi Bed Trailer 3Axle #8', 'idle');
        $this->asset('HBT2#8', 'Hi Bed Trailer 2Axle #8', 'ret');                     // 2 vs 3 axles: different machine
        $this->asset('EQ999', 'Something Unique', 'ret');                             // no match at all

        $groups = collect(app(DuplicateAssetFinder::class)->find())
            ->mapWithKeys(fn (array $pair): array => [$pair['old']->eqm_prc_code => $pair['group'].' -> '.$pair['current']->eqm_prc_code])
            ->all();

        $this->assertEqualsCanonicalizing([
            'EQ415' => 'certain -> XC30 #12',
            'GENIE #1' => 'certain -> GNIE #1',
            'TL 5 #1' => 'check -> KDE67#1',
            'HBT2#8' => 'not -> HBT3#8',
        ], $groups);
        $this->assertArrayNotHasKey('EQ999', $groups);
    }

    public function test_the_preview_changes_nothing(): void
    {
        $this->asset('XC30 #12', 'XCMG QY30 #12', 'dep');
        $this->asset('EQ415', 'XC30 #12', 'ret');

        $this->artisan('assets:remove-duplicates')
            ->expectsOutputToContain('Preview only')
            ->assertSuccessful();

        $this->assertSame(2, DB::table('equipment_units')->count());
    }

    public function test_execute_moves_the_links_to_the_current_asset_and_removes_only_the_certain_copies(): void
    {
        $current = $this->asset('XC30 #12', 'XCMG QY30 #12', 'dep');
        $old = $this->asset('EQ415', 'XC30 #12', 'ret');
        $towerLight = $this->asset('KDE67#1', 'Tower Light 5 KVA 4 Lamps #1', 'idle');
        $oldTowerLight = $this->asset('TL 5 #1', 'Tower Light 5 KVA #1', 'ret');
        DB::table('work_orders')->insert(['wo_no' => 'WO-ELEC-260701001', 'wo_eqm_id' => $old]);
        DB::table('aims_inspections')->insert(['inspection_no' => 'IN-AI-1', 'equipment_prc_code' => 'EQ415']);
        DB::table('equipment_tasks_schedules')->insert([
            ['ets_eqm_id' => $old, 'ets_dep_id' => 2, 'ets_task_id' => 7],
            ['ets_eqm_id' => $old, 'ets_dep_id' => 2, 'ets_task_id' => 8],
            ['ets_eqm_id' => $current, 'ets_dep_id' => 2, 'ets_task_id' => 7],
        ]);
        DB::table('lifecycle_logs')->insert(['asset_id' => $old, 'action_id' => 'retire']);

        $this->artisan('assets:remove-duplicates', ['--execute' => true, '--force' => true])
            ->expectsOutputToContain('Removed 1 duplicate asset record(s)')
            ->assertSuccessful();

        $this->assertFalse(DB::table('equipment_units')->where('eqm_id', $old)->exists());
        $this->assertSame($current, (int) DB::table('work_orders')->value('wo_eqm_id'));
        $this->assertSame('XC30 #12', DB::table('aims_inspections')->value('equipment_prc_code'));
        // The schedule the current asset already had is not duplicated; the other one is moved.
        $this->assertSame([7, 8], DB::table('equipment_tasks_schedules')->where('ets_eqm_id', $current)->orderBy('ets_task_id')->pluck('ets_task_id')->map(fn ($id): int => (int) $id)->all());
        $this->assertSame(0, DB::table('lifecycle_logs')->where('asset_id', $old)->count());
        // The "check" group stays without --include-check.
        $this->assertTrue(DB::table('equipment_units')->where('eqm_id', $oldTowerLight)->exists());
        $this->assertTrue(DB::table('equipment_units')->where('eqm_id', $towerLight)->exists());
    }

    public function test_include_check_also_removes_the_reviewed_group(): void
    {
        $this->asset('KDE67#1', 'Tower Light 5 KVA 4 Lamps #1', 'idle');
        $old = $this->asset('TL 5 #1', 'Tower Light 5 KVA #1', 'ret');
        $this->asset('HBT3#8', 'Hi Bed Trailer 3Axle #8', 'idle');
        $differentMachine = $this->asset('HBT2#8', 'Hi Bed Trailer 2Axle #8', 'ret');

        $this->artisan('assets:remove-duplicates', ['--execute' => true, '--force' => true, '--include-check' => true])->assertSuccessful();

        $this->assertFalse(DB::table('equipment_units')->where('eqm_id', $old)->exists());
        $this->assertTrue(DB::table('equipment_units')->where('eqm_id', $differentMachine)->exists());
    }

    public function test_an_asset_in_service_is_never_removed(): void
    {
        $this->asset('MVBE  06', 'Bridge Ext SET #6', 'idle');
        $this->asset('MVBE*06', 'MVBE*06', 'idle');

        $this->artisan('assets:remove-duplicates', ['--execute' => true, '--force' => true, '--include-check' => true])
            ->expectsOutputToContain('Nothing to remove')
            ->assertSuccessful();

        $this->assertSame(2, DB::table('equipment_units')->count());
    }
}
