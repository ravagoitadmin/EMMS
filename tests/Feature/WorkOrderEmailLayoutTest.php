<?php

namespace Tests\Feature;

use App\Mail\WorkOrderActionRequiredMail;
use App\Mail\WorkOrderApprovalMail;
use App\Mail\WorkOrderApprovedMail;
use App\Mail\WorkOrderAssignedMail;
use App\Mail\WorkOrderCancellationMail;
use App\Mail\WorkOrderCompletionRequestedMail;
use App\Mail\WorkOrderConfirmationMail;
use App\Mail\WorkOrderManagerCancellationConfirmationMail;
use App\Mail\WorkOrderRejectedMail;
use App\Mail\WorkOrderRejectionMail;
use App\Models\AppUser;
use App\Models\Equipment;
use App\Models\Priority;
use App\Models\WorkOrder;
use App\Models\WorkOrderLogUpdate;
use Illuminate\Mail\Mailable;
use Tests\TestCase;

/**
 * Work order emails read well on a phone: one column (label above its value), a full-width button, the same plain
 * labels as the screens.
 */
class WorkOrderEmailLayoutTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Some emails choose their link by the creator's role.
        (require base_path('database/migrations/2026_04_24_054941_create_permission_tables.php'))->up();
    }

    private function person(string $first, string $last): AppUser
    {
        return (new AppUser)->forceFill(['user_id' => random_int(1, 999), 'user_fname' => $first, 'user_lname' => $last, 'user_email' => strtolower($first).'@example.com']);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function workOrder(array $attributes = []): WorkOrder
    {
        return (new WorkOrder)->forceFill([
            'wo_id' => 7,
            'wo_no' => 'WOM261217001',
            'wo_req_desc' => 'Hydraulic hose is leaking',
            'wo_desc' => 'Check the boom hose',
            'wo_created_dt' => '2026-12-17 08:15:00',
            ...$attributes,
        ])
            ->setRelation('equipment', (new Equipment)->forceFill(['eqm_name' => 'Forklift 3']))
            ->setRelation('priority', (new Priority)->forceFill(['prio_name' => 'Urgent']))
            ->setRelation('createdBy', $this->person('Mara', 'Manager'))
            ->setRelation('workers', collect([$this->person('Tomas', 'Cruz'), $this->person('Tina', 'Reyes')]));
    }

    /**
     * @return array<string, Mailable>
     */
    private function mails(): array
    {
        $workOrder = $this->workOrder();
        $manager = $this->person('Mara', 'Manager');
        $header = ['headerColor' => '#d97706', 'headerSubColor' => '#fde68a', 'headerIcon' => '⚠️', 'headerTitle' => 'Please Review Completed Work', 'headerSubtitle' => 'Sub', 'bodyMessage' => 'Body', 'ctaUrl' => 'https://ems.test/work-orders/7', 'ctaLabel' => 'Review Work Order'];

        return [
            'action required' => new WorkOrderActionRequiredMail($workOrder),
            'confirmation' => new WorkOrderConfirmationMail($workOrder),
            'assigned' => new WorkOrderAssignedMail($workOrder, $this->person('Tomas', 'Cruz')),
            'approved (manager)' => new WorkOrderApprovedMail($workOrder, $manager, 'manager'),
            'approved (requestor)' => new WorkOrderApprovedMail($workOrder, $manager, 'requestor'),
            'declined (requestor)' => new WorkOrderRejectedMail($workOrder, $manager, 'Not needed', 'requestor'),
            'cancelled' => new WorkOrderCancellationMail($workOrder, $manager, 'Wrong machine', 'technician'),
            'cancelled (manager copy)' => new WorkOrderManagerCancellationConfirmationMail($workOrder, $manager, 'Wrong machine'),
            'completed work approved' => new WorkOrderApprovalMail($workOrder, $manager, 'Good job', 'technician'),
            'completed work sent back' => new WorkOrderRejectionMail($workOrder, $manager, 'Add the part number', 'technician'),
            'completed work submitted' => (new WorkOrderCompletionRequestedMail($this->workOrder([
                'wo_root_cause' => 'Worn hose', 'wo_corrective_action' => 'Replaced the hose', 'wo_parts_replaced' => true, 'wo_parts_details' => 'Hose H-120',
                'wo_defective_parts' => false, 'wo_failure_codes' => ['ARLK'], 'wo_completion_remarks' => 'No leak after 10 minutes',
                'wo_work_started_at' => '2026-12-17 08:00:00', 'wo_work_ended_at' => '2026-12-17 10:30:00',
            ]), $this->person('Tomas', 'Cruz'), 'manager', 'No leak after 10 minutes'))->with($header),
        ];
    }

    public function test_every_work_order_email_fits_a_phone_and_uses_plain_labels(): void
    {
        foreach ($this->mails() as $name => $mail) {
            $html = $mail->render();

            $this->assertStringContainsString('max-width:600px', $html, $name);
            $this->assertStringNotContainsString('width="600"', $html, $name);
            $this->assertStringContainsString('background-color:#f4f4f5;padding:8px 0;', $html, $name.' has no side margin around the card');
            $this->assertStringContainsString('padding-left: 8px !important', $html, $name.' has small side margins on a phone');
            $this->assertStringContainsString('.wo-cell', $html, $name.' has tighter detail rows on a phone');
            $this->assertStringContainsString('Work Order No.', $html, $name);
            $this->assertStringContainsString('WOM261217001', $html, $name);
            $this->assertStringContainsString('Assigned Technicians', $html, $name);
            $this->assertStringContainsString('Tomas Cruz, Tina Reyes', $html, $name);
            $this->assertStringContainsString('Problem Reported', $html, $name);
            $this->assertStringContainsString('display:block;padding:16px', $html, $name, 'full-width button');
            $this->assertStringNotContainsString('WO No.', $html, $name);
            $this->assertDoesNotMatchRegularExpression('/>\s*(Hello|Hi|Dear)\b/i', $html, $name.' goes straight to the point, with no greeting');
            $this->assertStringNotContainsString('Requestor Problem Description', $html, $name);
            $this->assertStringNotContainsString('class="cta-button"', $html, $name);
        }
    }

    public function test_the_reason_is_shown_in_its_own_highlighted_box(): void
    {
        $mails = $this->mails();

        $this->assertStringContainsString('What Needs to Be Fixed', $mails['completed work sent back']->render());
        $this->assertStringContainsString('Add the part number', $mails['completed work sent back']->render());
        $this->assertStringContainsString('Why It Was Cancelled', $mails['cancelled']->render());
        $this->assertStringContainsString('Why It Was Declined', $mails['declined (requestor)']->render());
    }

    public function test_the_manager_sees_what_the_technician_reported(): void
    {
        $html = $this->mails()['completed work submitted']->render();

        foreach (['Cause of the Damage', 'Worn hose', 'Work Done to Fix It', 'Replaced the hose', 'Hose H-120', 'ARLK - Air Leak', '2 h 30 min', 'No leak after 10 minutes', 'Completed Work Submitted By'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
    }

    public function test_the_update_email_has_the_full_width_button(): void
    {
        $update = (new WorkOrderLogUpdate)->forceFill(['wolu_update_note' => 'Parts arrive tomorrow', 'wolu_dt' => '2026-12-17 09:00:00', 'wolu_attachments' => []]);

        $html = view('emails.work-orders.update', [
            'workOrder' => $this->workOrder(),
            'update' => $update,
            'author' => $this->person('Tomas', 'Cruz'),
            'leftOutAttachments' => 0,
        ])->render();

        $this->assertStringContainsString('Parts arrive tomorrow', $html);
        $this->assertStringContainsString('display:block;padding:16px', $html);
    }
}
