<?php

namespace Tests\Feature;

use App\Models\AppUser;
use App\Models\AssetType;
use App\Models\Equipment;
use App\Models\Location;
use App\Models\Priority;
use App\Models\WorkOrder;
use App\Models\WorkOrderLog;
use App\Models\WorkOrderLogUpdate;
use App\Services\WorkOrders\WorkOrderPrintForm;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The printable work order is the company's one-page paper form, filled in with what EMS knows.
 */
class WorkOrderPrintFormTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Read when working out whose location an asset shows.
        Schema::create('asset_types', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 10)->unique();
            $table->string('name')->unique();
        });
        AssetType::flushIdCache();
    }

    public function test_a_completed_request_fills_in_the_form(): void
    {
        $form = app(WorkOrderPrintForm::class)->fields($this->workOrder());

        $this->assertSame(['Hydraulic leak', 'Oil is dripping from the boom'], $form['requested']);
        $this->assertSame('Cracked hose', $form['problem']);
        $this->assertSame(['Replaced the hose'], $form['solution']);
        $this->assertSame('Worn hose', $form['cause']);
        // Each remark says who wrote it.
        $this->assertSame(['Mia Manager; Load tested'], $form['remarks']);
        // The machine is named by its asset code, not by the asset's name.
        $this->assertSame('CRN-1', $form['machine']);
        $this->assertSame('Dec 07, 2026', $form['date_requested']);
        $this->assertSame(['Requested: Rey Requester', 'Reviewed: Mia Manager'], $form['requested_by']);
        $this->assertSame('Urgent', $form['priority']);
        $this->assertSame(['Tess Technician'], $form['workers']);
        $this->assertSame('Main Yard', $form['location']);
        $this->assertSame('Mia Manager', $form['approved_by']);
        $this->assertSame('Dec 07, 2026 04:40 PM', $form['date_completed']);
    }

    public function test_equipment_without_an_asset_code_is_still_named_on_the_form(): void
    {
        $workOrder = $this->workOrder();
        $workOrder->equipment->eqm_prc_code = null;

        $this->assertSame('Crawler Crane', app(WorkOrderPrintForm::class)->fields($workOrder)['machine']);
    }

    public function test_what_the_technician_submitted_fills_the_rest_of_the_form(): void
    {
        $form = app(WorkOrderPrintForm::class)->fields($this->workOrder([
            'wo_work_type' => '1',
            'wo_critical_type' => 'A2',
            'wo_problem_found' => 'Hose cracked near the fitting',
            'wo_parts_replaced' => true,
            'wo_parts_details' => 'Hose 1/2 inch, part no. H-120',
            'wo_defective_parts' => true,
            'wo_defective_returned_to' => 'Warehouse',
            'wo_failure_codes' => ['ARLK', 'BRNG'],
            'wo_work_started_at' => '2026-12-07 08:00:00',
            'wo_work_ended_at' => '2026-12-07 10:30:00',
            'wo_completion_remarks' => 'Tested for 10 minutes, no leak',
        ])->setRelation('completionRequestedBy', $this->user('Tess', 'Technician')));

        $this->assertSame('1 - Mechanical', $form['work_type']);
        $this->assertSame('A2', $form['critical_type']);
        $this->assertSame('Hose cracked near the fitting', $form['problem']);
        $this->assertTrue($form['parts_replaced']);
        $this->assertSame('Hose 1/2 inch, part no. H-120', $form['parts_details']);
        $this->assertTrue($form['defective_parts']);
        $this->assertSame('Warehouse', $form['defective_returned_to']);
        $this->assertSame(['ARLK', 'BRNG'], $form['failure_codes']);
        $this->assertSame(['08:00', '10:30', '2:30'], [$form['time_begin'], $form['time_end'], $form['time_total']]);
        $this->assertSame('Tess Technician; Tested for 10 minutes, no leak', $form['remarks'][0]);

        $pdf = app(WorkOrderPrintForm::class)->pdf($this->workOrder([
            'wo_critical_type' => 'A1',
            'wo_parts_replaced' => false,
            'wo_defective_parts' => false,
            'wo_failure_codes' => ['ARLK', 'BRNG', 'CALB', 'DIRT'],
            'wo_work_started_at' => '2026-12-07 08:00:00',
            'wo_work_ended_at' => '2026-12-07 10:30:00',
        ]));
        $this->assertStringStartsWith('%PDF', $pdf->output());
        $this->assertSame(2, $pdf->getDomPDF()->getCanvas()->get_page_count(), 'A front and a back.');
    }

    public function test_the_time_fields_stay_empty_until_the_technician_gives_them(): void
    {
        $form = app(WorkOrderPrintForm::class)->fields($this->workOrder());

        $this->assertNull($form['time_begin']);
        $this->assertNull($form['time_end']);
        $this->assertNull($form['time_total']);
        $this->assertSame([], $form['failure_codes']);
        $this->assertNull($form['parts_replaced']);
    }

    public function test_a_managers_own_work_order_names_them_once_and_leaves_the_problem_found_blank(): void
    {
        $manager = $this->user('Mia', 'Manager');
        $workOrder = $this->workOrder(['wo_req_desc' => null, 'wo_desc' => 'Change the oil'])
            ->setRelation('createdBy', $manager)
            ->setRelation('logs', collect());

        $form = app(WorkOrderPrintForm::class)->fields($workOrder);

        $this->assertSame(['Hydraulic leak', 'Change the oil'], $form['requested']);
        $this->assertNull($form['problem']);
        $this->assertSame(['Mia Manager'], $form['requested_by']);
    }

    public function test_updates_continue_the_solution_oldest_first_and_are_not_in_the_remarks(): void
    {
        $workOrder = $this->workOrder()->setRelation('logUpdates', collect([
            $this->update(1, 'Ordered a new hose', '2026-12-07 10:00:00'),
            $this->update(2, 'Hose installed', '2026-12-07 15:30:00'),
        ]));

        $form = app(WorkOrderPrintForm::class)->fields($workOrder);

        $this->assertSame([
            'Replaced the hose',
            'Dec 07 10:00 AM Tess Technician; Ordered a new hose',
            'Dec 07 03:30 PM Tess Technician; Hose installed',
        ], $form['solution']);
        $this->assertSame(['Mia Manager; Load tested'], $form['remarks']);
    }

    public function test_the_back_of_the_form_carries_on_the_solution_that_does_not_fit_on_the_front(): void
    {
        $updates = collect(range(1, 30))->map(fn (int $number): WorkOrderLogUpdate => $this->update($number, "Step {$number} done", '2026-12-07 10:00:00'));
        $workOrder = $this->workOrder()->setRelation('logUpdates', $updates);

        $html = app(WorkOrderPrintForm::class)->previewHtml($workOrder);
        [$front, $back] = explode('class="back"', $html);

        $this->assertStringContainsString('Step 1 done', $front);
        $this->assertStringNotContainsString('Step 30 done', $front);
        $this->assertStringContainsString('Solusyon (karugtong)', $back);
        $this->assertStringContainsString('Step 30 done', $back);
        $this->assertSame(1, substr_count($html, 'Step 17 done'), 'Each line is printed once.');

        $pdf = app(WorkOrderPrintForm::class)->pdf($workOrder);
        $pdf->output();
        $this->assertSame(2, $pdf->getDomPDF()->getCanvas()->get_page_count());
    }

    public function test_a_remark_whose_writer_is_unknown_is_printed_on_its_own(): void
    {
        $workOrder = $this->workOrder(['wo_completion_remarks' => 'Tested, no leak'])
            ->setRelation('completionRequestedBy', null)
            ->setRelation('logs', collect());

        $this->assertSame(['Tested, no leak'], app(WorkOrderPrintForm::class)->fields($workOrder)['remarks']);
    }

    public function test_a_cancelled_work_order_shows_the_reason_and_no_completion(): void
    {
        $workOrder = $this->workOrder(['wo_status_id' => 'cnc'])
            ->setRelation('logs', collect([$this->log(3, 'cancel', $this->user('Mia', 'Manager'), 'Unit was sold')]));

        $form = app(WorkOrderPrintForm::class)->fields($workOrder);

        $this->assertNull($form['approved_by']);
        $this->assertNull($form['date_completed']);
        $this->assertSame(['Cancelled by Mia Manager; Unit was sold'], $form['remarks']);
    }

    public function test_each_remark_starts_on_its_own_line_and_the_rest_is_marked_as_cut(): void
    {
        $measure = fn (string $text): float => mb_strlen($text);
        $printForm = app(WorkOrderPrintForm::class);

        $this->assertSame(['one', 'two'], $printForm->fitEntries(['one', 'two'], [7, 7], $measure));
        $this->assertSame(['one', 'two…'], $printForm->fitEntries(['one', 'two', 'three'], [7, 7], $measure));
        $this->assertSame(['one two', 'three…'], $printForm->fitEntries(['one two three four', 'five'], [7, 7], $measure));
        $this->assertSame([], $printForm->fitEntries([], [7], $measure));
    }

    public function test_long_text_is_cut_to_the_lines_of_its_box(): void
    {
        $measure = fn (string $text): float => mb_strlen($text);
        $printForm = app(WorkOrderPrintForm::class);

        $this->assertSame(['one two', 'three'], $printForm->fit("one two\nthree", [7, 7], $measure));
        $this->assertSame(['one two', 'three…'], $printForm->fit('one two three four', [7, 7], $measure));
        $this->assertSame(['abcde', 'fgh'], $printForm->fit('abcdefgh', [5, 5], $measure));
        $this->assertSame([], $printForm->fit(null, [5], $measure));
    }

    public function test_wrapped_text_is_never_cut_and_a_list_starts_each_entry_on_a_new_line(): void
    {
        $measure = fn (string $text): float => mb_strlen($text);
        $printForm = app(WorkOrderPrintForm::class);

        $this->assertSame(['one two', 'three', 'four'], $printForm->wrapLines('one two three four', 7, $measure));
        $this->assertSame(['abcde', 'fgh'], $printForm->wrapLines('abcdefgh', 5, $measure));
        $this->assertSame(['one', 'two three', 'four'], $printForm->wrapLines(['one', 'two three four'], 9, $measure));
        $this->assertSame([], $printForm->wrapLines(null, 5, $measure));

        $long = trim(str_repeat('word ', 300));
        $lines = $printForm->wrapLines($long, 20, $measure);

        $this->assertGreaterThan(50, count($lines));
        $this->assertSame($long, implode(' ', $lines));
        $this->assertStringNotContainsString('…', implode('', $lines));
    }

    public function test_a_normal_work_order_prints_front_and_back_and_a_very_long_one_continues_on_more_pages(): void
    {
        $normal = app(WorkOrderPrintForm::class)->pdf($this->workOrder());
        $normal->output();

        $this->assertSame(2, $normal->getDomPDF()->getCanvas()->get_page_count());

        $long = str_repeat('Replaced the damaged hydraulic hose and checked every fitting. ', 80);
        $pdf = app(WorkOrderPrintForm::class)->pdf($this->workOrder([
            'wo_req_desc' => $long,
            'wo_desc' => $long,
            'wo_corrective_action' => $long,
            'wo_root_cause' => $long,
        ]));
        $output = $pdf->output();

        $this->assertStringStartsWith('%PDF', $output);
        $this->assertGreaterThan(2, $pdf->getDomPDF()->getCanvas()->get_page_count());
    }

    public function test_the_two_columns_of_the_form_do_not_run_into_each_other_and_fill_the_page(): void
    {
        $long = str_repeat('Hydraulic cylinder seal replaced and the boom was load tested again. ', 6);

        foreach ([$this->workOrder(), $this->workOrder(['wo_desc' => $long, 'wo_completion_remarks' => str_repeat('X', 200)])] as $workOrder) {
            $boxes = $this->boxes($workOrder);

            // Letter paper is 612pt wide, with 24pt margins on both sides.
            $this->assertEqualsWithDelta(588, $boxes['side']['right'], 1.5, 'The right column does not reach the right margin.');
            $this->assertLessThan($boxes['side']['left'], $boxes['form']['right'], 'The left column runs under the right one.');
            $this->assertLessThan(30, $boxes['number column']['right'] - $boxes['number column']['left'], 'The "No." column is as wide as the others.');
        }
    }

    /**
     * Where the PDF puts the parts of the form, in points from the left edge of the page.
     *
     * @return array<string, array{left: float, right: float}>
     */
    private function boxes(WorkOrder $workOrder): array
    {
        $boxes = [];
        $pdf = app(WorkOrderPrintForm::class)->pdf($workOrder);
        $pdf->getDomPDF()->setCallbacks([['event' => 'end_frame', 'f' => function ($frame) use (&$boxes): void {
            $node = $frame->get_node();

            if (! $node instanceof \DOMElement) {
                return;
            }

            $name = match (true) {
                $node->nodeName === 'table' && in_array($node->getAttribute('class'), ['form', 'side'], true) => $node->getAttribute('class'),
                $node->nodeName === 'td' && $node->getAttribute('class') === 'num' => 'number column',
                default => null,
            };

            if ($name !== null) {
                [$left, , $width] = $frame->get_border_box();
                $boxes[$name] = ['left' => $left, 'right' => $left + $width];
            }
        }]]);
        $pdf->output();

        return $boxes;
    }

    /**
     * An unsaved work order with its relations set, so no tables are needed.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function workOrder(array $attributes = []): WorkOrder
    {
        $location = (new Location)->forceFill(['name' => 'Main Yard']);
        $equipment = (new Equipment)->forceFill(['eqm_name' => 'Crawler Crane', 'eqm_prc_code' => 'CRN-1'])
            ->setRelation('location', $location);

        $manager = $this->user('Mia', 'Manager');

        return (new WorkOrder)->forceFill([
            'wo_no' => 'WOM261207001',
            'wo_title' => 'Hydraulic leak',
            'wo_req_desc' => 'Oil is dripping from the boom',
            'wo_desc' => 'Cracked hose',
            'wo_corrective_action' => 'Replaced the hose',
            'wo_root_cause' => 'Worn hose',
            'wo_status_id' => 'cmp',
            'wo_requested_dt' => '2026-12-07 08:15:00',
            'wo_closed_dt' => '2026-12-07 16:40:00',
            ...$attributes,
        ])
            ->setRelation('equipment', $equipment)
            ->setRelation('priority', (new Priority)->forceFill(['prio_name' => 'Urgent']))
            ->setRelation('createdBy', $this->user('Rey', 'Requester'))
            ->setRelation('workers', collect([$this->user('Tess', 'Technician')]))
            ->setRelation('logs', collect([
                $this->log(1, 'as', $manager),
                $this->log(2, 'approve', $manager, 'Load tested'),
            ]))
            ->setRelation('logUpdates', collect());
    }

    private function update(int $id, string $note, string $at): WorkOrderLogUpdate
    {
        return (new WorkOrderLogUpdate)->forceFill(['wolu_id' => $id, 'wolu_update_note' => $note, 'wolu_dt' => $at])
            ->setRelation('by', $this->user('Tess', 'Technician'));
    }

    private function user(string $first, string $last): AppUser
    {
        return (new AppUser)->forceFill(['user_fname' => $first, 'user_lname' => $last]);
    }

    private function log(int $id, string $action, AppUser $by, ?string $note = null): WorkOrderLog
    {
        return (new WorkOrderLog)->forceFill(['wol_id' => $id, 'wol_a_id' => $action, 'wol_note' => $note])->setRelation('by', $by);
    }

    public function test_an_export_writes_one_timing_line_to_the_log(): void
    {
        Log::spy();
        $workOrder = $this->workOrder();

        $response = app(WorkOrderPrintForm::class)->download($workOrder);
        ob_start();
        $response->sendContent();
        $pdf = ob_get_clean();

        $this->assertStringStartsWith('%PDF', $pdf);
        Log::shouldHaveReceived('info')->once()->withArgs(fn (string $message, array $context): bool => $message === 'Work order PDF timing'
            && $context['wo_no'] === $workOrder->wo_no
            && $context['via'] === 'export'
            && isset($context['setup_ms'], $context['data_ms'], $context['view_ms'], $context['render_ms'], $context['total_ms']));
    }
}
