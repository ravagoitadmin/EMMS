<?php

namespace Tests\Feature;

use App\Filament\Resources\Equipment\Schemas\EquipmentInfolist;
use App\Models\AssetType;
use App\Models\Equipment;
use Filament\Infolists\Components\Entry;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Livewire\Component;
use Tests\TestCase;

class AssetDetailsOrderTest extends TestCase
{
    public function test_the_asset_details_fill_the_left_column_first_then_the_right_one(): void
    {
        $section = collect($this->schema($this->recordOf(AssetType::EQUIPMENT))->getComponents(withHidden: true))
            ->first(fn ($component): bool => $component instanceof Section && $component->getHeading() === 'Asset Details');

        $this->assertNotNull($section, 'The Asset Details section is missing.');

        $columns = collect($section->getChildSchema()->getComponents(withHidden: true))
            ->map(fn ($column): array => $column instanceof Group
                ? collect($column->getChildSchema()->getComponents(withHidden: true))
                    ->filter(fn ($component): bool => $component instanceof Entry)
                    ->map(fn (Entry $entry): string => (string) $entry->getLabel())
                    ->values()
                    ->all()
                : [])
            ->all();

        $this->assertSame([
            ['Asset Code', 'Asset Name', 'Status', 'Asset Type', 'Equipment Type', 'Brand', 'Model'],
            // "Allocated to" shows for accessories only: the equipment it belongs to, where its location comes from.
            ['Year Model', 'Date Purchased', 'Plate Number', 'Serial #', 'Chassis #', 'Location', 'Lessee', 'Allocated to', 'Tags'],
        ], $columns);
    }

    public function test_the_type_is_labelled_accessory_type_for_accessories(): void
    {
        $this->assertSame('Accessory Type', $this->typeLabelFor(AssetType::ACCESSORY));
        $this->assertSame('Equipment Type', $this->typeLabelFor(AssetType::EQUIPMENT));
        $this->assertSame('Equipment Type', $this->typeLabelFor(AssetType::SERVICE_VEHICLE));
    }

    protected function typeLabelFor(string $assetTypeCode): string
    {
        $entry = collect($this->schema($this->recordOf($assetTypeCode))->getFlatComponents(withHidden: true))
            ->first(fn ($component): bool => $component instanceof Entry && $component->getName() === 'type.eqmt_name');

        return (string) $entry->getLabel();
    }

    protected function recordOf(string $assetTypeCode): Equipment
    {
        $equipment = new Equipment;
        $equipment->setRelation('assetType', new AssetType(['code' => $assetTypeCode]));

        return $equipment;
    }

    protected function schema(Equipment $record): Schema
    {
        $livewire = new class extends Component implements HasSchemas
        {
            use InteractsWithSchemas;

            public function render(): string
            {
                return '';
            }
        };

        return EquipmentInfolist::configure(Schema::make($livewire)->record($record));
    }
}
