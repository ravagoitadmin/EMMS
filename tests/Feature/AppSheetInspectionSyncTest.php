<?php

namespace Tests\Feature;

use App\Models\AimsInspection;
use App\Models\SyncAuditLog;
use App\Services\Google\GoogleSheetReader;
use App\Services\Inspections\AppSheetInspectionSync as Sync;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\Fakes\FakeGoogleSheetReader;
use Tests\TestCase;

class AppSheetInspectionSyncTest extends TestCase
{
    private Sync $sync;

    protected function setUp(): void
    {
        parent::setUp();

        config(['activitylog.enabled' => false]);

        Schema::create('departments', function (Blueprint $table): void {
            $table->id('dep_id');
            $table->string('dep_code');
            $table->string('dep_name');
        });

        Schema::create('equipment_units', function (Blueprint $table): void {
            $table->id('eqm_id');
            $table->string('eqm_name')->nullable();
            $table->string('eqm_prc_code')->nullable();
        });

        Schema::create('sync_audit_logs', function (Blueprint $table): void {
            $table->id();
            $table->string('sheet_name');
            $table->integer('synced_rows')->default(0);
            $table->integer('last_row_processed')->nullable();
            $table->string('status')->default('success');
            $table->text('error_message')->nullable();
            $table->timestamp('synced_at');
            $table->timestamps();
        });

        (require base_path('database/migrations/2026_10_19_162850_create_maintenance_and_aims_inspection_tables.php'))->up();
        (require base_path('database/migrations/2026_12_03_085650_create_inspection_checklists_tables.php'))->up();
        (require base_path('database/migrations/2026_12_03_085653_make_maintenance_inspections_live.php'))->up();

        DB::table('departments')->insert([
            ['dep_code' => 'MECH', 'dep_name' => 'Mechanical'],
            ['dep_code' => 'AIMS', 'dep_name' => 'Asset Inventory Management'],
        ]);
        DB::table('equipment_units')->insert([
            ['eqm_id' => 5, 'eqm_name' => '10 Wheeler Truck #1', 'eqm_prc_code' => '10w#1'],
            ['eqm_id' => 6, 'eqm_name' => '10 Wheeler Truck #2', 'eqm_prc_code' => '10w#2'],
        ]);

        $this->sync = new Sync;
    }

    /**
     * @param  list<string>  $columns
     * @param  array<string, string|null>  $values
     * @return array<string, string|null>
     */
    private function row(array $columns, array $values): array
    {
        return array_merge(array_fill_keys($columns, null), $values);
    }

    /**
     * @return array<string, mixed>
     */
    private function lookups(): array
    {
        return $this->sync->buildLookups(
            [
                ['status_id' => 'clrd', 'status' => 'Completed'],
                ['status_id' => 'cncld', 'status' => 'Cancelled'],
                ['status_id' => 'pitt', 'status' => 'Pending - Tech Submission'],
                ['status_id' => 'piv', 'status' => 'Pending - Verifier Approval'],
            ],
            [
                ['a_id' => 'ap', 'a_past_tense' => 'Approved'],
                ['a_id' => 'arj', 'a_past_tense' => 'Rejected'],
                ['a_id' => 'asub', 'a_past_tense' => 'Submitted'],
            ],
            [['chk_id' => '4413bead', 'chk_name' => 'Checklist 1']],
            $this->sync->departmentLookup(),
            $this->sync->equipmentLookup([5, 6, 999]),
        );
    }

    private function aimsRow(array $values = []): array
    {
        return $this->row(Sync::AIMS_COLUMNS, $values + [
            'ainsp_id' => 'e741733a',
            'ainsp_no' => 'IN-AI-261002001',
            'ainsp_status_id' => 'clrd',
            'ainsp_eqm_id' => '6',
            'ainsp_checklist_temp_name' => 'Template 2',
            'ainsp_lessee_name' => 'Samsung',
            'ainsp_jobsite_name' => 'Laguna',
            'ainsp_operator_name' => 'Boltron',
            'ainsp_day_duration' => '3',
            'ainsp_by' => 'fch',
            'ainsp_dt' => '10/2/2026 9:09:00',
            'ainsp_req_by' => 'janica.murillo@ravago.com.ph',
            'ainsp_req_dt' => '10/2/2026 9:09:57',
            'ainsp_remarks2' => 'jk',
        ]);
    }

    public function test_aims_inspection_is_planned_as_text(): void
    {
        $planned = $this->sync->planAims(
            [$this->aimsRow(), $this->aimsRow(['ainsp_id' => 'x', 'ainsp_no' => 'IN-AI-OPEN', 'ainsp_status_id' => 'pi'])],
            [$this->row(Sync::AIMS_ITEM_COLUMNS, ['ainspi_insp_id' => 'e741733a', 'ainspi_task' => 'Brakes', 'ainspi_result' => 'Passed'])],
            [
                $this->row(Sync::AIMS_LOG_COLUMNS, ['ainspl_insp_id' => 'e741733a', 'ainspl_last_action' => 'Created Pre-Operational Inspection', 'ainspl_status' => 'Pending - Inspection', 'ainspl_by' => 'janica.murillo@ravago.com.ph', 'ainspl_ts' => '10/2/2026 9:09:57']),
                $this->row(Sync::AIMS_LOG_COLUMNS, ['ainspl_insp_id' => 'e741733a', 'ainspl_last_action' => 'Submitted', 'ainspl_status' => 'Completed', 'ainspl_remarks' => 'jk', 'ainspl_by' => 'janica.murillo@ravago.com.ph', 'ainspl_ts' => '10/2/2026 9:10:30']),
            ],
            $this->lookups(),
        );

        $this->assertCount(1, $planned['plans']);
        $this->assertSame(1, $planned['open']);

        $attributes = $planned['plans'][0]['attributes'];
        $this->assertSame('Completed', $attributes['status']);
        $this->assertSame('10w#2', $attributes['equipment_prc_code']);
        $this->assertSame('Samsung', $attributes['lessee']);
        $this->assertSame('Laguna', $attributes['jobsite']);
        $this->assertSame('Boltron', $attributes['operator']);
        $this->assertSame(3, $attributes['day_duration']);
        $this->assertSame('2026-10-02 09:09:00', $attributes['inspected_at']);
        $this->assertSame('jk', $attributes['completion_remarks']);
        $this->assertSame('2026-10-02 09:10:30', $attributes['closed_at']);
        $this->assertCount(2, $planned['plans'][0]['logs']);
        $this->assertCount(1, $planned['plans'][0]['items']);
    }

    public function test_an_aims_inspection_is_imported_once_and_never_overwritten(): void
    {
        $planned = $this->sync->planAims([$this->aimsRow()], [], [], $this->lookups())['plans'];

        $this->assertSame(['inserted' => 1, 'skipped' => 0, 'failed' => 0], $this->sync->persistAims($planned));

        $changed = $this->sync->planAims([$this->aimsRow(['ainsp_remarks2' => 'changed'])], [], [], $this->lookups())['plans'];

        $this->assertSame(['inserted' => 0, 'skipped' => 1, 'failed' => 0], $this->sync->persistAims($changed));
        $this->assertSame('jk', AimsInspection::query()->sole()->completion_remarks);
    }

    public function test_sheet_dates_use_month_day_year_with_24_hour_time(): void
    {
        $this->assertSame('2026-10-02 09:09:57', Sync::parseSheetDate('10/2/2026 9:09:57')?->format('Y-m-d H:i:s'));
        $this->assertSame('2026-10-12 14:39:55', Sync::parseSheetDate('10/12/2026 14:39:55')?->format('Y-m-d H:i:s'));
        $this->assertSame('2026-10-19 08:20:00', Sync::parseSheetDate('10/19/2026 8:20')?->format('Y-m-d H:i:s'));
        $this->assertSame('2026-10-02 00:00:00', Sync::parseSheetDate('10/2/2026')?->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-01 13:37:00', Sync::parseSheetDate('12/1/2026 13:37:00')?->format('Y-m-d H:i:s'));
    }

    public function test_unreadable_sheet_dates_become_null(): void
    {
        foreach ([null, '', '   ', 'garbage', '13/45/2026 10:00:00', '2026-10-02 09:09:57', '2/30/2026'] as $value) {
            $this->assertNull(Sync::parseSheetDate($value), var_export($value, true));
        }
    }

    public function test_reader_maps_columns_by_header_ignores_case_and_drops_empty_rows(): void
    {
        $rows = GoogleSheetReader::mapRows('insps', [
            ['INSP_ID', 'x_other', 'Insp_No'],
            ['a1', 'ignored', ' IN-1 '],
            ['', '', ''],
            ['a2'],
            [null, 'only other column', null],
        ], ['insp_id', 'insp_no']);

        $this->assertSame([
            ['insp_id' => 'a1', 'insp_no' => 'IN-1'],
            ['insp_id' => 'a2', 'insp_no' => null],
        ], $rows);
    }

    public function test_reader_rejects_a_sheet_with_missing_columns(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Missing expected columns in sheet "insps": insp_no');

        GoogleSheetReader::mapRows('insps', [['insp_id']], ['insp_id', 'insp_no']);
    }

    /**
     * @return array<string, list<array<string, string|null>>>
     */
    private function fakeSheets(): array
    {
        return [
            'ainsps' => [$this->aimsRow()],
            'ainsp_items' => [],
            'ainsp_logs' => [],
            'statuses' => [['status_id' => 'clrd', 'status' => 'Completed']],
            'actions' => [['a_id' => 'ap', 'a_past_tense' => 'Approved']],
            'checklists' => [['chk_id' => '4413bead', 'chk_name' => 'Checklist 1']],
        ];
    }

    private function bindFakeSheets(): FakeGoogleSheetReader
    {
        $reader = new FakeGoogleSheetReader($this->fakeSheets(), known: array_keys($this->fakeSheets()));
        $this->app->instance(GoogleSheetReader::class, $reader);

        return $reader;
    }

    public function test_dry_run_reports_counts_and_writes_nothing(): void
    {
        $this->bindFakeSheets();

        $this->artisan('inspections:sync', ['--dry-run' => true])
            ->expectsOutputToContain('Dry run - nothing was written.')
            ->assertSuccessful();

        $this->assertSame(0, AimsInspection::query()->count());
        $this->assertSame(0, SyncAuditLog::query()->count());
    }

    public function test_command_syncs_aims_inspections_and_audits_the_run(): void
    {
        $this->bindFakeSheets();

        $this->artisan('inspections:sync')->expectsOutputToContain('Sync complete.')->assertSuccessful();

        $this->assertSame(['IN-AI-261002001'], AimsInspection::query()->pluck('inspection_no')->all());
        $this->assertSame(['ainsps'], SyncAuditLog::query()->pluck('sheet_name')->all());
    }

    public function test_command_fails_and_logs_when_the_sheet_cannot_be_read(): void
    {
        $this->app->instance(GoogleSheetReader::class, new FakeGoogleSheetReader(failWith: 'Google is down'));

        $this->artisan('inspections:sync')->expectsOutputToContain('Google is down')->assertFailed();

        $this->assertSame(['failed'], SyncAuditLog::query()->pluck('status')->all());
        $this->assertSame(0, AimsInspection::query()->count());
    }

    public function test_only_aims_is_accepted_and_maintenance_inspections_are_no_longer_synced(): void
    {
        $this->bindFakeSheets();

        $this->artisan('inspections:sync', ['--only' => 'aims'])->assertSuccessful();
        $this->assertSame(1, AimsInspection::query()->count());

        $this->artisan('inspections:sync', ['--only' => 'maintenance'])
            ->expectsOutputToContain('--only must be')
            ->assertExitCode(2);
    }

    public function test_an_unknown_only_value_is_rejected(): void
    {
        $this->bindFakeSheets();

        $this->artisan('inspections:sync', ['--only' => 'everything'])
            ->expectsOutputToContain('--only must be')
            ->assertExitCode(2);

        $this->assertSame(0, SyncAuditLog::query()->count());
    }
}
