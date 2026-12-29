<?php

namespace Tests\Feature;

use App\Filament\Resources\AimsInspections\AimsInspectionResource;
use App\Filament\Resources\MaintenanceInspections\MaintenanceInspectionResource;
use App\Models\AimsInspection;
use Filament\Facades\Filament;
use Illuminate\Support\Collection;

class InspectionGlobalSearchTest extends InspectionTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel('admin');
    }

    public function test_an_inspection_is_found_by_its_number_equipment_or_checklist(): void
    {
        $inspection = $this->create();
        $this->actingAs($this->manager);

        foreach ([$inspection->inspection_no, 'FL-1', 'Forklift', 'FORKLIFT POI', 'tech@example.com'] as $term) {
            $this->assertSame([$inspection->inspection_no], $this->titles(MaintenanceInspectionResource::getGlobalSearchResults($term)), $term);
        }

        $details = MaintenanceInspectionResource::getGlobalSearchResults('FL-1')->first()->details;
        $this->assertSame('FL-1 - Forklift 1', $details['Equipment']);
        $this->assertSame('FORKLIFT POI', $details['Checklist']);
        $this->assertSame('Waiting for Technician', $details['Status']);
    }

    public function test_search_only_finds_inspections_the_person_may_see(): void
    {
        $this->create();
        $this->actingAs($this->otherTechnician);

        $this->assertCount(0, MaintenanceInspectionResource::getGlobalSearchResults('FL-1'));
    }

    public function test_an_aims_inspection_is_found_by_its_equipment_lessee_or_jobsite(): void
    {
        $aims = AimsInspection::factory()->create(['equipment_prc_code' => 'FL-1', 'equipment_name' => 'Forklift 1', 'lessee' => 'Acme Builders', 'jobsite' => 'Calamba']);
        $this->actingAs($this->assetAdmin);

        $this->assertTrue(AimsInspectionResource::canGloballySearch());

        foreach (['FL-1', 'Acme', 'Calamba', $aims->inspection_no] as $term) {
            $this->assertSame([$aims->inspection_no], $this->titles(AimsInspectionResource::getGlobalSearchResults($term)), $term);
        }

        $this->assertSame('Acme Builders', AimsInspectionResource::getGlobalSearchResults('FL-1')->first()->details['Lessee']);
    }

    /**
     * @return list<string>
     */
    private function titles(Collection $results): array
    {
        return $results->map(fn ($result): string => (string) $result->title)->values()->all();
    }
}
