<?php

namespace Tests\Feature;

use App\Filament\Resources\Equipment\EquipmentResource;
use App\Models\AppUser;
use App\Models\Equipment;
use Filament\Facades\Filament;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Role;

class EquipmentGlobalSearchTest extends AssetMovementTestCase
{
    private Equipment $crane;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::table('equipment_units', function (Blueprint $table): void {
            foreach (['eqm_plate_num', 'eqm_serial_num', 'eqm_chassis_no'] as $column) {
                $table->string($column)->nullable();
            }

            $table->unsignedBigInteger('eqm_brand_id')->nullable();
            $table->unsignedBigInteger('eqm_eqmt_id')->nullable();
        });

        Schema::create('equipment_models', function (Blueprint $table): void {
            $table->id('eqmm_id');
            $table->string('eqmm_name');
        });
        Schema::create('equipment_brands', function (Blueprint $table): void {
            $table->id('eqmb_id');
            $table->string('eqmb_name');
        });
        Schema::create('equipment_types', function (Blueprint $table): void {
            $table->id('eqmt_id');
            $table->string('eqmt_name');
        });
        Schema::create('statuses', function (Blueprint $table): void {
            $table->string('status_id')->primary();
            $table->string('status_title');
        });

        DB::table('statuses')->insert(['status_id' => 'idle', 'status_title' => 'Available']);
        DB::table('equipment_models')->insert(['eqmm_id' => 1, 'eqmm_name' => 'XCT150S6']);
        DB::table('equipment_brands')->insert(['eqmb_id' => 1, 'eqmb_name' => 'XCMG']);

        Role::create(['name' => 'super_admin', 'guard_name' => 'web']);
        Role::create(['name' => 'viewer', 'guard_name' => 'web']);
        Filament::setCurrentPanel('admin');

        $this->crane = $this->makeEquipment();
        $this->crane->forceFill([
            'eqm_prc_code' => 'XGC130#3',
            'eqm_name' => 'Crawler Crane',
            'eqm_plate_num' => 'NAB 1234',
            'eqm_serial_num' => 'SER-77881',
            'eqm_eqmm_id' => 1,
            'eqm_brand_id' => 1,
            'lifecycle_status_id' => 'idle',
            'location_id' => $this->yard->id,
        ])->saveQuietly();
    }

    private function signInAs(string $role): AppUser
    {
        $user = $this->makeUser();
        $user->assignRole($role);
        $this->actingAs($user);

        return $user;
    }

    public function test_equipment_is_found_by_its_code_name_plate_serial_model_or_brand(): void
    {
        $this->signInAs('super_admin');
        $this->assertTrue(EquipmentResource::canGloballySearch());

        foreach (['XGC130#3', 'xgc130', 'Crawler', 'NAB 1234', '77881', 'XCT150S6', 'XCMG', 'XCMG XGC130'] as $term) {
            $results = EquipmentResource::getGlobalSearchResults($term);

            $this->assertCount(1, $results, $term);
            $this->assertSame('XGC130#3 - Crawler Crane', (string) $results->first()->title);
        }

        $result = EquipmentResource::getGlobalSearchResults('XGC130')->first();
        $this->assertStringEndsWith('/equipment/'.$this->crane->eqm_id, $result->url);
        $this->assertSame(['Type' => 'Equipment', 'Status' => 'Available', 'Plate No.' => 'NAB 1234', 'Location' => $this->yard->name], $result->details);
    }

    public function test_the_code_that_starts_with_what_was_typed_comes_first(): void
    {
        $this->signInAs('super_admin');
        $other = $this->makeEquipment();
        $other->forceFill(['eqm_prc_code' => 'AAA#1', 'eqm_name' => 'Bucket for XGC130'])->saveQuietly();

        $this->assertSame(
            ['XGC130#3 - Crawler Crane', 'AAA#1 - Bucket for XGC130'],
            EquipmentResource::getGlobalSearchResults('XGC130')->map(fn ($result): string => (string) $result->title)->values()->all(),
        );
    }

    public function test_someone_who_may_not_view_equipment_finds_nothing(): void
    {
        $this->signInAs('viewer');

        $this->assertFalse(EquipmentResource::canGloballySearch());
    }
}
