<?php

namespace Tests\Feature;

use App\Mail\InspectionActionRequiredMail;
use App\Models\AimsInspection;
use App\Models\InspectionChecklist;
use App\Models\MaintenanceInspection;
use App\Models\SyncAuditLog;
use App\Services\Google\GoogleSheetReader;
use App\Services\Inspections\AppSheetInspectionSync as Sync;
use App\Services\Inspections\MaintenanceInspectionSync;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\Fakes\FakeGoogleSheetReader;
use Tests\TestCase;

class AppSheetInspectionSyncTest extends TestCase
{
    private Sync $sync;

    private MaintenanceInspectionSync $maintenance;

    protected function setUp(): void
    {
        parent::setUp();

        config(['activitylog.enabled' => false, 'services.appsheet.app_url' => 'https://appsheet.test/start/abc']);
        Mail::fake();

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
        $this->maintenance = new MaintenanceInspectionSync;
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

    private function maintenanceRow(array $values = []): array
    {
        return $this->row(MaintenanceInspectionSync::INSPECTION_COLUMNS, $values + [
            'insp_id' => '77bb74cc',
            'insp_no' => 'IN-ME-261002001',
            'insp_status_id' => 'clrd',
            'insp_dep_id' => 'MECH',
            'insp_eqm_id' => '5',
            'insp_checklist_temp_id' => '4413bead',
            'insp_req_by' => 'janica.murillo@ravago.com.ph',
            'insp_req_at' => '10/2/2026 11:52:40',
            'insp_manager_action_id' => 'ap',
            'insp_manager_action_by' => 'alain.evangelista@ravago.com.ph',
            'insp_manager_technicians' => 'richard.vea@ravago.com.ph , laav.blanche@gmail.com , tech1@g.co',
            'insp_manager_verifiers' => 'verifier1@g.co , verifier2@g.co',
            'insp_tech_action_id' => 'asub',
            'insp_tech_action_by' => 'richard.vea@ravago.com.ph',
            'insp_verifier_action_id' => 'ap',
            'insp_verifier_action_by' => 'verifier1@g.co',
            'insp_verifier_remarks' => 'hh',
        ]);
    }

    private function item(string $id, string $inspectionId, string $task, ?string $result = null): array
    {
        return $this->row(MaintenanceInspectionSync::ITEM_COLUMNS, ['inspi_id' => $id, 'inspi_insp_id' => $inspectionId, 'inspi_task' => $task, 'inspi_result' => $result]);
    }

    private function maintenanceLog(string $id, string $inspectionId, string $action, string $status, string $at, ?string $by = 'someone@g.co'): array
    {
        return $this->row(MaintenanceInspectionSync::LOG_COLUMNS, [
            'inspl_id' => $id,
            'inspl_insp_id' => $inspectionId,
            'inspl_last_action' => $action,
            'inspl_status' => $status,
            'inspl_by' => $by,
            'inspl_ts' => $at,
        ]);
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

    public function test_every_maintenance_inspection_is_synced_whatever_its_status(): void
    {
        $result = $this->maintenance->sync([
            $this->maintenanceRow(['insp_id' => 'a', 'insp_no' => 'IN-1', 'insp_status_id' => 'clrd']),
            $this->maintenanceRow(['insp_id' => 'b', 'insp_no' => 'IN-2', 'insp_status_id' => 'cncld']),
            $this->maintenanceRow(['insp_id' => 'c', 'insp_no' => 'IN-3', 'insp_status_id' => 'pitt']),
            $this->maintenanceRow(['insp_id' => 'd', 'insp_no' => 'IN-4', 'insp_status_id' => 'piv']),
        ], [], [], $this->lookups());

        $this->assertSame(4, $result['created']);
        $this->assertSame(2, $result['open']);
        $this->assertSame(2, $result['closed']);

        $statuses = MaintenanceInspection::query()->orderBy('inspection_no')->get(['inspection_no', 'status', 'status_code', 'closed_at', 'appsheet_id']);

        $this->assertSame(['Completed', 'Cancelled', 'Pending - Tech Submission', 'Pending - Verifier Approval'], $statuses->pluck('status')->all());
        $this->assertSame(['clrd', 'cncld', 'pitt', 'piv'], $statuses->pluck('status_code')->all());
        $this->assertSame(['a', 'b', 'c', 'd'], $statuses->pluck('appsheet_id')->all());
        $this->assertNotNull($statuses[0]->closed_at);
        $this->assertNull($statuses[2]->closed_at, 'an open inspection has no closing time');
        // Inspections that came from AppSheet are not sent back.
        $this->assertSame(0, MaintenanceInspection::query()->whereNotNull('push_state')->count());
    }

    /**
     * @return list<string> the addresses of the queued inspection emails, sorted
     */
    private function emailed(): array
    {
        return Mail::queued(InspectionActionRequiredMail::class)->map(fn (InspectionActionRequiredMail $mail): string => $mail->to[0]['address'])->sort()->values()->all();
    }

    public function test_verifiers_are_emailed_once_when_an_inspection_reaches_verification(): void
    {
        $this->maintenance->sync([$this->maintenanceRow(['insp_status_id' => 'pitt'])], [], [], $this->lookups());
        $this->assertSame([], $this->emailed());

        $this->maintenance->sync([$this->maintenanceRow(['insp_status_id' => 'piv'])], [], [], $this->lookups());
        $this->maintenance->sync([$this->maintenanceRow(['insp_status_id' => 'piv', 'insp_tech_remarks' => 'done'])], [], [], $this->lookups());

        $this->assertSame(['verifier1@g.co', 'verifier2@g.co'], $this->emailed());
        Mail::queued(InspectionActionRequiredMail::class)->first()->assertSeeInHtml('To verify the inspection, click this link:');
        Mail::queued(InspectionActionRequiredMail::class)->first()->assertSeeInHtml('https://appsheet.test/start/abc');
    }

    public function test_technicians_are_emailed_for_an_inspection_requested_or_approved_in_appsheet(): void
    {
        $technicians = ['laav.blanche@gmail.com', 'richard.vea@ravago.com.ph', 'tech1@g.co'];
        $recent = now()->format('n/j/Y H:i:s');

        $this->maintenance->sync([$this->maintenanceRow(['insp_status_id' => 'pitt', 'insp_req_at' => $recent])], [], [], $this->lookups());
        $this->assertSame($technicians, $this->emailed());

        Mail::fake();
        $approved = ['insp_id' => 'second', 'insp_no' => 'IN-ME-2', 'insp_status_id' => 'pim'];
        $this->maintenance->sync([$this->maintenanceRow($approved)], [], [], $this->lookups());
        $this->assertSame([], $this->emailed());
        $this->maintenance->sync([$this->maintenanceRow(['insp_status_id' => 'pitt'] + $approved)], [], [], $this->lookups());
        $this->assertSame($technicians, $this->emailed());
    }

    public function test_old_inspections_imported_for_the_first_time_email_nobody(): void
    {
        $this->maintenance->sync([$this->maintenanceRow(['insp_status_id' => 'pitt'])], [], [], $this->lookups());

        Mail::assertNothingQueued();
    }

    public function test_codes_are_replaced_by_text_and_the_template_is_linked(): void
    {
        $template = InspectionChecklist::factory()->create(['appsheet_id' => '4413bead', 'name' => 'Checklist 1']);

        $this->maintenance->sync([$this->maintenanceRow()], [], [], $this->lookups());

        $inspection = MaintenanceInspection::query()->sole();
        $this->assertSame('MECH', $inspection->department_code);
        $this->assertSame('Mechanical', $inspection->department_name);
        $this->assertSame(5, (int) $inspection->equipment_id);
        $this->assertSame('10w#1', $inspection->equipment_prc_code);
        $this->assertSame('10 Wheeler Truck #1', $inspection->equipment_name);
        $this->assertSame('Checklist 1', $inspection->checklist_name);
        $this->assertSame($template->id, $inspection->inspection_checklist_id);
        $this->assertSame('Approved', $inspection->manager_action);
        $this->assertSame('Submitted', $inspection->tech_action);
        $this->assertSame('Approved', $inspection->verifier_action);
        $this->assertSame('2026-10-02 11:52:40', $inspection->requested_at->format('Y-m-d H:i:s'));
        $this->assertSame('richard.vea@ravago.com.ph, laav.blanche@gmail.com, tech1@g.co', $inspection->technicians);
        $this->assertSame('verifier1@g.co, verifier2@g.co', $inspection->verifiers);
    }

    public function test_items_and_logs_are_attached_with_their_ids_and_logs_are_sorted(): void
    {
        $this->maintenance->sync(
            [$this->maintenanceRow(['insp_id' => 'a', 'insp_no' => 'IN-1']), $this->maintenanceRow(['insp_id' => 'b', 'insp_no' => 'IN-2'])],
            [
                $this->item('i1', 'a', 'Lights', 'passed'),
                $this->item('i2', 'a', 'Horn', 'n/a'),
                $this->item('i3', 'b', 'Brakes', 'Failed'),
            ],
            [
                $this->maintenanceLog('l1', 'a', 'Approved', 'Pending - Tech Submission', '10/2/2026 12:00:13'),
                $this->maintenanceLog('l2', 'a', 'Created', 'Pending - Tech Submission', '10/2/2026 11:52:40'),
                $this->maintenanceLog('l3', 'b', 'Created', 'Pending - Tech Submission', '10/5/2026 9:58:13'),
            ],
            $this->lookups(),
        );

        $a = MaintenanceInspection::query()->where('appsheet_id', 'a')->sole();
        $this->assertSame([['i1', 'Lights', 'Passed'], ['i2', 'Horn', 'N/A']], $a->items->map(fn ($item): array => [$item->appsheet_id, $item->task, $item->result])->all());
        $this->assertSame(['Created', 'Approved'], $a->logs->pluck('action')->all());
        $this->assertSame('2026-10-02 12:00:13', $a->closed_at->format('Y-m-d H:i:s'));
        $this->assertSame(['Brakes'], MaintenanceInspection::query()->where('appsheet_id', 'b')->sole()->items->pluck('task')->all());
    }

    public function test_progress_in_appsheet_updates_the_inspection_and_an_unchanged_one_is_skipped(): void
    {
        $open = $this->maintenanceRow(['insp_status_id' => 'pitt', 'insp_tech_action_id' => null, 'insp_tech_action_by' => null, 'insp_verifier_action_id' => null, 'insp_verifier_action_by' => null]);
        $items = [$this->item('i1', '77bb74cc', 'Lights'), $this->item('i2', '77bb74cc', 'Horn')];
        $logs = [$this->maintenanceLog('l1', '77bb74cc', 'Created', 'Pending - Tech Submission', '10/2/2026 11:52:40')];

        $first = $this->maintenance->sync([$open], $items, $logs, $this->lookups());
        $second = $this->maintenance->sync([$open], $items, $logs, $this->lookups());

        $this->assertSame([1, 0, 0], [$first['created'], $first['updated'], $first['unchanged']]);
        $this->assertSame([0, 0, 1], [$second['created'], $second['updated'], $second['unchanged']]);

        // The technician submits in AppSheet.
        $submitted = ['insp_status_id' => 'piv', 'insp_tech_action_id' => 'asub', 'insp_tech_action_by' => 'tech1@g.co', 'insp_tech_remarks' => 'all good'] + $open;
        $items = [$this->item('i1', '77bb74cc', 'Lights', 'Passed'), $this->item('i2', '77bb74cc', 'Horn', 'Failed')];
        $logs[] = $this->maintenanceLog('l2', '77bb74cc', 'Submitted', 'Pending - Verifier Approval', '10/2/2026 13:00:00', 'tech1@g.co');

        $third = $this->maintenance->sync([$submitted], $items, $logs, $this->lookups());

        $this->assertSame(1, $third['updated']);
        $inspection = MaintenanceInspection::query()->sole();
        $this->assertSame('Pending - Verifier Approval', $inspection->status);
        $this->assertSame('Submitted', $inspection->tech_action);
        $this->assertSame('all good', $inspection->tech_remarks);
        $this->assertSame(['Passed', 'Failed'], $inspection->items->pluck('result')->all());
        $this->assertSame(['Created', 'Submitted'], $inspection->logs->pluck('action')->all());
        $this->assertNull($inspection->closed_at);
    }

    public function test_an_item_removed_in_appsheet_is_removed_and_old_rows_without_ids_are_matched_by_number(): void
    {
        $old = MaintenanceInspection::factory()->create(['inspection_no' => 'IN-ME-261002001', 'appsheet_id' => null]);
        $old->items()->create(['task' => 'Copied before ids were kept']);
        $old->logs()->create(['action' => 'Requested', 'logged_at' => '2026-10-02 11:52:40']);

        $this->maintenance->sync(
            [$this->maintenanceRow()],
            [$this->item('i1', '77bb74cc', 'Lights', 'Passed'), $this->item('i2', '77bb74cc', 'Horn', 'Passed')],
            [$this->maintenanceLog('l1', '77bb74cc', 'Created', 'Pending - Tech Submission', '10/2/2026 11:52:40')],
            $this->lookups(),
        );

        $inspection = MaintenanceInspection::query()->sole();
        $this->assertSame($old->id, $inspection->id);
        $this->assertSame('77bb74cc', $inspection->appsheet_id);
        $this->assertSame(['Lights', 'Horn'], $inspection->items->pluck('task')->all());
        $this->assertSame(['l1'], $inspection->logs->pluck('appsheet_id')->all());

        $this->maintenance->sync([$this->maintenanceRow()], [$this->item('i1', '77bb74cc', 'Lights', 'Passed')], [], $this->lookups());

        $this->assertSame(['Lights'], $inspection->fresh()->items->pluck('task')->all());
        $this->assertSame(['l1'], $inspection->fresh()->logs->pluck('appsheet_id')->all(), 'logs are never removed');
    }

    public function test_unknown_equipment_is_counted_and_does_not_blank_what_ems_knows(): void
    {
        $result = $this->maintenance->sync([$this->maintenanceRow(['insp_eqm_id' => '999'])], [], [], $this->lookups());

        $this->assertSame(1, $result['unresolved_equipment']);
        $this->assertNull(MaintenanceInspection::query()->sole()->equipment_name);

        MaintenanceInspection::query()->update(['equipment_name' => 'Known name', 'sheet_hash' => null]);
        $this->maintenance->sync([$this->maintenanceRow(['insp_eqm_id' => '999', 'insp_tech_remarks' => 'x'])], [], [], $this->lookups());

        $this->assertSame('Known name', MaintenanceInspection::query()->sole()->equipment_name);
    }

    public function test_rows_without_an_id_or_number_or_with_a_repeated_id_are_invalid(): void
    {
        $result = $this->maintenance->sync([
            $this->maintenanceRow(['insp_id' => 'a', 'insp_no' => 'IN-1']),
            $this->maintenanceRow(['insp_id' => 'a', 'insp_no' => 'IN-1']),
            $this->maintenanceRow(['insp_id' => 'c', 'insp_no' => null]),
            $this->maintenanceRow(['insp_id' => null, 'insp_no' => 'IN-4']),
        ], [], [], $this->lookups());

        $this->assertSame(1, $result['created']);
        $this->assertSame(3, $result['invalid']);
    }

    public function test_a_cancel_made_in_ems_and_not_yet_sent_is_not_undone_by_the_sheet(): void
    {
        MaintenanceInspection::factory()->create([
            'appsheet_id' => '77bb74cc',
            'inspection_no' => 'IN-ME-261002001',
            'status' => MaintenanceInspection::STATUS_CANCELLED,
            'status_code' => MaintenanceInspection::CODE_CANCELLED,
            'cancel_remarks' => 'wrong unit',
            'push_state' => MaintenanceInspection::PUSH_PENDING,
            'appsheet_created_at' => now(),
            'appsheet_cancelled_at' => null,
        ]);

        $this->maintenance->sync([$this->maintenanceRow(['insp_status_id' => 'pitt', 'insp_tech_remarks' => 'started'])], [], [], $this->lookups());

        $inspection = MaintenanceInspection::query()->sole();
        $this->assertSame(MaintenanceInspection::STATUS_CANCELLED, $inspection->status);
        $this->assertSame('wrong unit', $inspection->cancel_remarks);
        $this->assertSame('started', $inspection->tech_remarks, 'everything else still comes from the sheet');
    }

    public function test_cancelled_status_text_falls_back_when_the_statuses_tab_has_no_entry(): void
    {
        $lookups = $this->lookups();
        $lookups['statuses'] = [];

        $this->maintenance->sync([$this->maintenanceRow(['insp_status_id' => 'cncld'])], [], [], $lookups);

        $this->assertSame('Cancelled', MaintenanceInspection::query()->sole()->status);
    }

    public function test_a_failing_inspection_is_rolled_back_and_does_not_stop_the_others(): void
    {
        // A log id that already belongs to another inspection makes the second save fail half way.
        $other = MaintenanceInspection::factory()->create(['appsheet_id' => 'zzz', 'inspection_no' => 'IN-OTHER']);
        $other->logs()->create(['appsheet_id' => 'taken', 'action' => 'Created']);

        $result = $this->maintenance->sync([
            $this->maintenanceRow(['insp_id' => 'a', 'insp_no' => 'IN-BAD']),
            $this->maintenanceRow(['insp_id' => 'b', 'insp_no' => 'IN-GOOD']),
        ], [], [
            $this->maintenanceLog('taken', 'a', 'Created', 'Pending - Tech Submission', '10/2/2026 11:52:40'),
        ], $this->lookups());

        $this->assertSame(1, $result['created']);
        $this->assertSame(1, $result['failed']);
        $this->assertEqualsCanonicalizing(['IN-OTHER', 'IN-GOOD'], MaintenanceInspection::query()->pluck('inspection_no')->all());
    }

    public function test_a_dry_run_counts_without_writing(): void
    {
        $result = $this->maintenance->sync([$this->maintenanceRow()], [], [], $this->lookups(), dryRun: true);

        $this->assertSame(1, $result['created']);
        $this->assertSame(0, MaintenanceInspection::query()->count());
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
            'insps' => [
                $this->maintenanceRow(['insp_id' => 'a', 'insp_no' => 'IN-1']),
                $this->maintenanceRow(['insp_id' => 'b', 'insp_no' => 'IN-2', 'insp_status_id' => 'pitt']),
            ],
            'insp_items' => [$this->item('i1', 'a', 'Lights', 'Passed')],
            'insp_logs' => [$this->maintenanceLog('l1', 'a', 'Created', 'Pending - Tech Submission', '10/2/2026 11:52:40')],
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

        $this->assertSame(0, MaintenanceInspection::query()->count());
        $this->assertSame(0, AimsInspection::query()->count());
        $this->assertSame(0, SyncAuditLog::query()->count());
    }

    public function test_command_syncs_every_maintenance_inspection_and_audits_only_runs_that_changed_something(): void
    {
        $reader = $this->bindFakeSheets();

        $this->artisan('inspections:sync')->expectsOutputToContain('Sync complete.')->assertSuccessful();

        $this->assertSame(['IN-1', 'IN-2'], MaintenanceInspection::query()->orderBy('inspection_no')->pluck('inspection_no')->all());
        $this->assertSame(['IN-AI-261002001'], AimsInspection::query()->pluck('inspection_no')->all());
        $this->assertSame(1, DB::table('maintenance_inspection_items')->count());
        $this->assertEqualsCanonicalizing(['insps', 'ainsps'], SyncAuditLog::query()->pluck('sheet_name')->all());
        $this->assertSame(2, (int) SyncAuditLog::query()->where('sheet_name', 'insps')->value('synced_rows'));

        $this->artisan('inspections:sync', ['--only' => 'maintenance'])->assertSuccessful();

        $this->assertSame(2, MaintenanceInspection::query()->count());
        $this->assertSame(1, SyncAuditLog::query()->where('sheet_name', 'insps')->count(), 'a run that changed nothing is not audited');
        $this->assertContains('insps', $reader->reads);
    }

    public function test_command_fails_and_logs_when_the_sheet_cannot_be_read(): void
    {
        $this->app->instance(GoogleSheetReader::class, new FakeGoogleSheetReader(failWith: 'Google is down'));

        $this->artisan('inspections:sync')->expectsOutputToContain('Google is down')->assertFailed();

        $this->assertSame(['failed', 'failed'], SyncAuditLog::query()->pluck('status')->all());
        $this->assertSame(0, MaintenanceInspection::query()->count());
    }

    public function test_only_option_syncs_just_one_kind(): void
    {
        $this->bindFakeSheets();

        $this->artisan('inspections:sync', ['--only' => 'aims'])->assertSuccessful();

        $this->assertSame(0, MaintenanceInspection::query()->count());
        $this->assertSame(1, AimsInspection::query()->count());
        $this->assertSame(['ainsps'], SyncAuditLog::query()->pluck('sheet_name')->all());

        $this->artisan('inspections:sync', ['--only' => 'maintenance'])->assertSuccessful();

        $this->assertSame(2, MaintenanceInspection::query()->count());
        $this->assertSame(['ainsps', 'insps'], SyncAuditLog::query()->orderBy('id')->pluck('sheet_name')->all());
    }

    public function test_an_unknown_only_value_is_rejected(): void
    {
        $this->bindFakeSheets();

        $this->artisan('inspections:sync', ['--only' => 'everything'])
            ->expectsOutputToContain('--only must be')
            ->assertExitCode(2);

        $this->assertSame(0, SyncAuditLog::query()->count());
    }

    public function test_a_failure_in_one_kind_does_not_stop_the_other(): void
    {
        $sheets = $this->fakeSheets();
        unset($sheets['insps']);

        $this->app->instance(GoogleSheetReader::class, new FakeGoogleSheetReader($sheets, known: array_keys($sheets)));

        $this->artisan('inspections:sync')->assertFailed();

        $this->assertSame(0, MaintenanceInspection::query()->count());
        $this->assertSame(1, AimsInspection::query()->count());
        $this->assertSame('failed', SyncAuditLog::query()->where('sheet_name', 'insps')->value('status'));
        $this->assertSame('success', SyncAuditLog::query()->where('sheet_name', 'ainsps')->value('status'));
    }
}
