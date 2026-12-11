<?php

namespace Tests\Feature;

use App\Filament\Resources\EquipmentTypes\Pages\ViewEquipmentType;
use App\Filament\Resources\EquipmentTypes\RelationManagers\AccessoriesRelationManager;
use App\Filament\Resources\EquipmentTypes\RelationManagers\EquipmentsRelationManager;
use App\Models\Equipment;
use App\Models\EquipmentModel;
use App\Models\EquipmentType;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The Equipment and Accessories tab counts on an equipment type page match the units listed in those tabs.
 */
class EquipmentTypeTabCountTest extends AssetMovementTestCase
{
    protected EquipmentType $type;

    protected EquipmentType $otherType;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('equipment_types', function (Blueprint $table): void {
            $table->id('eqmt_id');
            $table->string('eqmt_name');
        });

        Schema::create('equipment_models', function (Blueprint $table): void {
            $table->id('eqmm_id');
            $table->string('eqmm_name');
            $table->unsignedBigInteger('eqmm_brand_id')->nullable();
            $table->unsignedBigInteger('eqmm_eqmt_id')->nullable();
        });

        Schema::table('equipment_units', function (Blueprint $table): void {
            $table->unsignedBigInteger('eqm_eqmt_id')->nullable();
        });

        $this->type = EquipmentType::create(['eqmt_name' => 'Trailer Multiaxle']);
        $this->otherType = EquipmentType::create(['eqmt_name' => 'Forklift']);
    }

    public function test_counts_units_without_a_model(): void
    {
        Equipment::factory()->equipment()->create(['eqm_eqmt_id' => $this->type->eqmt_id]);
        Equipment::factory()->accessory()->create(['eqm_eqmt_id' => $this->type->eqmt_id]);

        $this->assertSame('1', $this->equipmentBadge());
        $this->assertSame('1', $this->accessoriesBadge());
    }

    public function test_ignores_units_whose_own_type_is_different_even_if_their_model_has_this_type(): void
    {
        $model = EquipmentModel::query()->forceCreate(['eqmm_name' => 'XGC130', 'eqmm_eqmt_id' => $this->type->eqmt_id]);

        $equipment = Equipment::factory()->equipment()->create(['eqm_eqmm_id' => $model->eqmm_id]);
        $accessory = Equipment::factory()->accessory()->create(['eqm_eqmm_id' => $model->eqmm_id]);

        // Old imported data: the unit's own type no longer matches its model's type.
        Equipment::query()->whereKey($equipment->eqm_id)->update(['eqm_eqmt_id' => $this->otherType->eqmt_id]);
        Equipment::query()->whereKey($accessory->eqm_id)->update(['eqm_eqmt_id' => null]);

        $this->assertSame('0', $this->equipmentBadge());
        $this->assertSame('0', $this->accessoriesBadge());
    }

    public function test_equipment_and_accessories_are_counted_in_their_own_tabs(): void
    {
        Equipment::factory()->equipment()->count(3)->create(['eqm_eqmt_id' => $this->type->eqmt_id]);
        Equipment::factory()->accessory()->count(2)->create(['eqm_eqmt_id' => $this->type->eqmt_id]);
        Equipment::factory()->equipment()->create(['eqm_eqmt_id' => $this->otherType->eqmt_id]);

        $this->assertSame('3', $this->equipmentBadge());
        $this->assertSame('2', $this->accessoriesBadge());
    }

    protected function equipmentBadge(): ?string
    {
        return EquipmentsRelationManager::getBadge($this->type, ViewEquipmentType::class);
    }

    protected function accessoriesBadge(): ?string
    {
        return AccessoriesRelationManager::getBadge($this->type, ViewEquipmentType::class);
    }
}
