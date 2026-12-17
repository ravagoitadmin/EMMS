<?php

namespace Tests\Feature;

use App\Mail\InspectionStepMail;
use App\Models\AppUser;
use App\Models\InspectionChecklist;
use App\Models\MaintenanceInspection;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * The whole life of a maintenance inspection inside EMS: request, approval, technician answers, verifier decision,
 * cancel. Nothing is sent to AppSheet.
 */
class InspectionWorkflowTest extends InspectionTestCase
{
    public function test_a_manager_creates_an_inspection_for_chosen_technicians_who_are_told_at_once(): void
    {
        $inspection = $this->create();

        $this->assertSame(MaintenanceInspection::CODE_PENDING_TECH, $inspection->status_code);
        $this->assertSame(['tech@example.com'], $inspection->assignedUsers('technician')->pluck('user_email')->all());
        $this->assertSame(['verifier@example.com'], $inspection->assignedUsers('verifier')->pluck('user_email')->all());
        $this->assertSame(['ENGINE - Oil level', 'CAB - Horn'], $inspection->items->pluck('task')->all());
        $this->assertSame(['Created'], $inspection->logs->pluck('action')->all());
        Mail::assertQueued(InspectionStepMail::class, fn (InspectionStepMail $mail): bool => $mail->hasTo('tech@example.com') && str_contains($mail->url, "/maintenance-inspections/{$inspection->id}/answer"));
        Mail::assertQueuedCount(1);
        Queue::assertPushed(SendQueuedNotifications::class, 1);
    }

    public function test_people_only_see_the_inspections_that_are_theirs(): void
    {
        $inspection = $this->create();

        $this->assertTrue(MaintenanceInspection::query()->visibleTo($this->technician)->whereKey($inspection->id)->exists());
        $this->assertTrue(MaintenanceInspection::query()->visibleTo($this->verifier)->whereKey($inspection->id)->exists());
        $this->assertTrue(MaintenanceInspection::query()->visibleTo($this->manager)->whereKey($inspection->id)->exists());
        $this->assertFalse(MaintenanceInspection::query()->visibleTo($this->otherTechnician)->whereKey($inspection->id)->exists(), 'a technician of the same department who is not on it');
        $this->assertFalse(MaintenanceInspection::query()->visibleTo(AppUser::where('user_email', 'elec.manager@example.com')->first())->whereKey($inspection->id)->exists());
        $this->assertFalse(MaintenanceInspection::query()->visibleTo($this->assetAdmin)->whereKey($inspection->id)->exists());
    }

    public function test_a_technician_saves_progress_without_submitting(): void
    {
        $inspection = $this->create();
        $first = $inspection->items->first();

        $this->inspections->saveAnswers($inspection, $this->technician, [$first->id => ['result' => 'Passed', 'remarks' => '']], null, null);

        $this->assertSame('Passed', $first->fresh()->result);
        $this->assertSame(MaintenanceInspection::CODE_PENDING_TECH, $inspection->fresh()->status_code);
        $this->assertNull($inspection->items->last()->fresh()->result);
    }

    public function test_only_a_technician_of_the_inspection_can_answer_it(): void
    {
        $inspection = $this->create();

        foreach ([$this->otherTechnician, $this->verifier, $this->manager, $this->assetAdmin] as $user) {
            try {
                $this->inspections->saveAnswers($inspection, $user, [], null, null);
                $this->fail("{$user->user_email} should not be able to answer.");
            } catch (AuthorizationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_every_task_must_be_answered_and_a_failed_task_needs_remarks_before_submitting(): void
    {
        $inspection = $this->create();
        [$first, $second] = $inspection->items->all();

        try {
            $this->inspections->submit($inspection, $this->technician, [$first->id => ['result' => 'Passed']], null, null);
            $this->fail('An unanswered task must stop the submit.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('items', $exception->errors());
        }

        try {
            $this->inspections->submit($inspection, $this->technician, [$first->id => ['result' => 'Passed'], $second->id => ['result' => 'Failed', 'remarks' => ' ']], null, null);
            $this->fail('A failed task without remarks must stop the submit.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('items', $exception->errors());
        }

        $this->assertSame(MaintenanceInspection::CODE_PENDING_TECH, $inspection->fresh()->status_code);
    }

    public function test_an_unknown_result_is_refused(): void
    {
        $inspection = $this->create();

        $this->expectException(ValidationException::class);
        $this->inspections->saveAnswers($inspection, $this->technician, [$inspection->items->first()->id => ['result' => 'Maybe']], null, null);
    }

    public function test_without_verifiers_submitting_completes_the_inspection_and_tells_the_requester(): void
    {
        $inspection = $this->create(['verifier_emails' => []]);
        Mail::fake();

        $inspection = $this->inspections->submit($inspection, $this->technician, $this->allPassed($inspection), 'All good', ['maintenance-inspections/a.jpg']);

        $this->assertSame(MaintenanceInspection::CODE_COMPLETED, $inspection->status_code);
        $this->assertSame(MaintenanceInspection::STATUS_COMPLETED, $inspection->status);
        $this->assertNotNull($inspection->closed_at);
        $this->assertSame('tech@example.com', $inspection->tech_action_by);
        $this->assertSame('Submitted', $inspection->tech_action);
        $this->assertSame('All good', $inspection->tech_remarks);
        $this->assertSame(['maintenance-inspections/a.jpg'], $inspection->tech_attachments);
        $this->assertSame(['Created', 'Submitted'], $inspection->logs->pluck('action')->all());
        Mail::assertQueued(InspectionStepMail::class, fn (InspectionStepMail $mail): bool => $mail->hasTo('manager@example.com'));
    }

    public function test_with_verifiers_submitting_waits_for_them_and_locks_the_answers(): void
    {
        $inspection = $this->create();
        Mail::fake();

        $inspection = $this->inspections->submit($inspection, $this->technician, $this->allPassed($inspection), null, null);

        $this->assertSame(MaintenanceInspection::CODE_PENDING_VERIFIER, $inspection->status_code);
        $this->assertNull($inspection->closed_at);
        Mail::assertQueued(InspectionStepMail::class, fn (InspectionStepMail $mail): bool => $mail->hasTo('verifier@example.com') && ! str_contains($mail->url, '/answer'));
        Mail::assertQueuedCount(1);
        $this->assertFalse($this->technician->can('answer', $inspection));

        $this->expectException(AuthorizationException::class);
        $this->inspections->saveAnswers($inspection, $this->technician, [], null, null);
    }

    public function test_a_verifier_approves_and_the_inspection_is_completed(): void
    {
        $inspection = $this->submitted();

        $inspection = $this->inspections->verify($inspection, $this->verifier, true, 'Checked', null);

        $this->assertSame(MaintenanceInspection::CODE_COMPLETED, $inspection->status_code);
        $this->assertNotNull($inspection->closed_at);
        $this->assertSame('Approved', $inspection->verifier_action);
        $this->assertSame('verifier@example.com', $inspection->verifier_action_by);
        $this->assertSame(['Created', 'Submitted', 'Approved'], $inspection->logs->pluck('action')->all());
    }

    public function test_a_verifier_who_rejects_sends_it_back_to_the_technician_who_submits_again(): void
    {
        $inspection = $this->submitted();
        Mail::fake();

        try {
            $this->inspections->verify($inspection, $this->verifier, false, '  ', null);
            $this->fail('Rejecting needs a reason.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }

        $inspection = $this->inspections->verify($inspection, $this->verifier, false, 'Horn was not tested', null);

        $this->assertSame(MaintenanceInspection::CODE_PENDING_TECH, $inspection->status_code);
        $this->assertSame('Rejected', $inspection->verifier_action);
        $this->assertSame('Horn was not tested', $inspection->verifier_remarks);
        Mail::assertQueued(InspectionStepMail::class, fn (InspectionStepMail $mail): bool => $mail->hasTo('tech@example.com') && $mail->remarks === 'Horn was not tested');

        $inspection = $this->inspections->submit($inspection, $this->technician, $this->allPassed($inspection), 'Tested the horn', null);

        $this->assertSame(MaintenanceInspection::CODE_PENDING_VERIFIER, $inspection->status_code);
        $this->assertNull($inspection->verifier_action, 'the earlier decision is cleared for the new round');
        $this->assertSame(['Created', 'Submitted', 'Rejected', 'Submitted'], $inspection->logs->pluck('action')->all());
    }

    public function test_only_a_verifier_of_the_inspection_can_decide_and_only_while_it_waits_for_one(): void
    {
        $inspection = $this->create();

        foreach ([[$this->verifier, 'not submitted yet'], [$this->technician, 'a technician']] as [$user, $why]) {
            try {
                $this->inspections->verify($inspection, $user, true, null, null);
                $this->fail("Should be refused: {$why}.");
            } catch (AuthorizationException) {
                $this->addToAssertionCount(1);
            }
        }

        $inspection = $this->submitted();
        $this->expectException(AuthorizationException::class);
        $this->inspections->verify($inspection, $this->makeUser($this->verifier->user_dep_id, 'verifier', 'v2@example.com'), true, null, null);
    }

    public function test_an_asset_admin_requests_and_the_departments_manager_approves_choosing_the_people(): void
    {
        $request = $this->inspections->requestInspection([
            'department_code' => 'MECH',
            'equipment_id' => 5,
            'inspection_checklist_id' => InspectionChecklist::query()->value('id'),
            'note' => 'Please check soon',
        ], $this->assetAdmin);

        $this->assertSame(MaintenanceInspection::CODE_PENDING_MANAGER, $request->status_code);
        $this->assertSame([], $request->assignments->all());
        Mail::assertQueued(InspectionStepMail::class, fn (InspectionStepMail $mail): bool => $mail->hasTo('manager@example.com'));
        Mail::assertNotQueued(InspectionStepMail::class, fn (InspectionStepMail $mail): bool => $mail->hasTo('elec.manager@example.com'));
        $this->assertTrue(MaintenanceInspection::query()->visibleTo($this->assetAdmin)->whereKey($request->id)->exists(), 'the requester sees their request');

        try {
            $this->inspections->approveRequest($request, AppUser::where('user_email', 'elec.manager@example.com')->first(), ['tech@example.com'], [], null);
            $this->fail('A manager of another department cannot approve.');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }

        Mail::fake();
        $approved = $this->inspections->approveRequest($request, $this->manager, ['tech@example.com'], ['verifier@example.com'], 'Go ahead');

        $this->assertSame(MaintenanceInspection::CODE_PENDING_TECH, $approved->status_code);
        $this->assertSame('Approved', $approved->manager_action);
        $this->assertSame('manager@example.com', $approved->manager_action_by);
        $this->assertSame(['tech@example.com'], $approved->assignedUsers('technician')->pluck('user_email')->all());
        Mail::assertQueued(InspectionStepMail::class, fn (InspectionStepMail $mail): bool => $mail->hasTo('tech@example.com'));
        Mail::assertQueued(InspectionStepMail::class, fn (InspectionStepMail $mail): bool => $mail->hasTo('admin@example.com'));
    }

    public function test_a_manager_who_rejects_a_request_closes_it_and_the_requester_is_told_why(): void
    {
        $request = $this->inspections->requestInspection(['department_code' => 'MECH', 'equipment_id' => 5, 'inspection_checklist_id' => InspectionChecklist::query()->value('id')], $this->assetAdmin);
        Mail::fake();

        try {
            $this->inspections->rejectRequest($request, $this->manager, '');
            $this->fail('A reason is needed.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }

        $rejected = $this->inspections->rejectRequest($request, $this->manager, 'Not due yet');

        $this->assertSame(MaintenanceInspection::CODE_REJECTED, $rejected->status_code);
        $this->assertTrue($rejected->isClosed());
        $this->assertSame('Not due yet', $rejected->manager_remarks);
        Mail::assertQueued(InspectionStepMail::class, fn (InspectionStepMail $mail): bool => $mail->hasTo('admin@example.com') && $mail->remarks === 'Not due yet');
    }

    public function test_a_request_needs_the_request_permission_and_people_cannot_be_chosen_in_it(): void
    {
        $this->expectException(AuthorizationException::class);
        $this->inspections->requestInspection(['department_code' => 'MECH', 'equipment_id' => 5, 'inspection_checklist_id' => InspectionChecklist::query()->value('id')], $this->technician);
    }

    public function test_a_manager_cancels_an_open_inspection_at_any_step_and_the_people_on_it_are_told(): void
    {
        $inspection = $this->submitted();
        Mail::fake();

        $cancelled = $this->inspections->cancel($inspection, 'Unit was sold', $this->manager);

        $this->assertSame(MaintenanceInspection::CODE_CANCELLED, $cancelled->status_code);
        $this->assertSame('Unit was sold', $cancelled->cancel_remarks);
        Mail::assertQueued(InspectionStepMail::class, fn (InspectionStepMail $mail): bool => $mail->hasTo('tech@example.com'));
        Mail::assertQueued(InspectionStepMail::class, fn (InspectionStepMail $mail): bool => $mail->hasTo('verifier@example.com'));

        $this->expectException(ValidationException::class);
        $this->inspections->cancel($cancelled, 'again', $this->manager);
    }

    public function test_people_without_the_cancel_permission_cannot_cancel(): void
    {
        $inspection = $this->create();

        $this->expectException(AuthorizationException::class);
        $this->inspections->cancel($inspection, 'no', $this->technician);
    }

    public function test_every_ability_follows_the_tick_in_roles_and_permissions(): void
    {
        $inspection = $this->create();
        $this->assertTrue($this->manager->can('cancel', $inspection));

        Role::findByName('manager')->revokePermissionTo('Cancel:MaintenanceInspectionResource');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->assertFalse($this->manager->fresh()->can('cancel', $inspection));
        $this->assertTrue($this->manager->fresh()->can('create', MaintenanceInspection::class), 'the other ticks stay');

        Role::findByName('technician')->revokePermissionTo('Answer:MaintenanceInspectionResource');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->assertFalse($this->technician->fresh()->can('answer', $inspection));
    }

    public function test_the_default_ticks_match_what_each_role_does(): void
    {
        $inspection = $this->create();

        $this->assertTrue($this->technician->can('answer', $inspection));
        $this->assertFalse($this->technician->can('create', MaintenanceInspection::class));
        $this->assertFalse($this->verifier->can('answer', $inspection));
        $this->assertTrue($this->assetAdmin->can('requestInspection', MaintenanceInspection::class));
        $this->assertFalse($this->assetAdmin->can('create', MaintenanceInspection::class));
        $this->assertTrue($this->manager->can('viewAny', MaintenanceInspection::class));
        $this->assertTrue($this->technician->can('view', $inspection));
        $this->assertFalse($this->otherTechnician->can('view', $inspection));
    }

    public function test_nothing_is_sent_to_appsheet(): void
    {
        $inspection = $this->submitted();
        $this->inspections->verify($inspection, $this->verifier, true, null, null);

        Http::assertNothingSent();
        $this->assertNull($inspection->fresh()->push_state);
    }
}
