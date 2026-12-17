<?php

namespace Tests\Feature;

use App\Filament\Resources\MaintenanceInspections\MaintenanceInspectionResource;
use App\Filament\Resources\MaintenanceInspections\Pages\AnswerMaintenanceInspection;
use App\Filament\Resources\MaintenanceInspections\Pages\CreateMaintenanceInspection;
use App\Filament\Resources\MaintenanceInspections\Pages\ListMaintenanceInspections;
use App\Filament\Resources\MaintenanceInspections\Pages\ViewMaintenanceInspection;
use App\Filament\Widgets\InspectionsWaitingWidget;
use App\Models\AppUser;
use App\Models\InspectionChecklist;
use App\Models\MaintenanceInspection;
use Filament\Actions\ActionGroup;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;

/**
 * The inspection screens a technician, verifier, manager and asset admin use (all of them phone-friendly).
 */
class InspectionScreensTest extends InspectionTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel('admin');
    }

    protected function create(array $overrides = []): MaintenanceInspection
    {
        $inspection = parent::create($overrides);
        Mail::fake();

        return $inspection;
    }

    public function test_a_technician_answers_every_task_and_submits_from_the_answer_page(): void
    {
        $inspection = $this->create();
        [$first, $second] = $inspection->items->all();

        $this->actingAs($this->technician);

        Livewire::test(AnswerMaintenanceInspection::class, ['record' => $inspection->id])
            ->fillForm([
                'items' => [
                    $first->id => ['result' => 'Passed'],
                    $second->id => ['result' => 'Failed', 'remarks' => 'Horn is dead'],
                ],
                'tech_remarks' => 'One problem',
            ])
            ->callAction(TestAction::make('submit')->schemaComponent('answer-actions', schema: 'content'))
            ->assertHasNoFormErrors()
            ->assertRedirect(MaintenanceInspectionResource::getUrl('view', ['record' => $inspection]));

        $inspection->refresh();
        $this->assertSame(MaintenanceInspection::CODE_PENDING_VERIFIER, $inspection->status_code);
        $this->assertSame('Failed', $second->fresh()->result);
        $this->assertSame('Horn is dead', $second->fresh()->remarks);
        $this->assertSame('One problem', $inspection->tech_remarks);
    }

    public function test_a_failed_task_needs_remarks_before_anything_is_saved(): void
    {
        $inspection = $this->create();
        $second = $inspection->items->last();

        $this->actingAs($this->technician);

        Livewire::test(AnswerMaintenanceInspection::class, ['record' => $inspection->id])
            ->fillForm(['items' => [$second->id => ['result' => 'Failed', 'remarks' => '']]])
            ->callAction(TestAction::make('saveProgress')->schemaComponent('answer-actions', schema: 'content'))
            ->assertHasFormErrors(["items.{$second->id}.remarks" => 'required']);

        $this->assertNull($second->fresh()->result);
    }

    public function test_submitting_with_a_task_left_unanswered_stays_on_the_page(): void
    {
        $inspection = $this->create();

        $this->actingAs($this->technician);

        Livewire::test(AnswerMaintenanceInspection::class, ['record' => $inspection->id])
            ->fillForm(['items' => [$inspection->items->first()->id => ['result' => 'Passed']]])
            ->callAction(TestAction::make('submit')->schemaComponent('answer-actions', schema: 'content'))
            ->assertNoRedirect()
            ->assertNotified('Not done yet');

        $this->assertSame(MaintenanceInspection::CODE_PENDING_TECH, $inspection->fresh()->status_code);
    }

    public function test_save_progress_keeps_the_answers_and_they_come_back_when_the_page_is_opened_again(): void
    {
        $inspection = $this->create();
        $first = $inspection->items->first();

        $this->actingAs($this->technician);

        Livewire::test(AnswerMaintenanceInspection::class, ['record' => $inspection->id])
            ->fillForm(['items' => [$first->id => ['result' => 'N/A']], 'tech_remarks' => 'Half done'])
            ->callAction(TestAction::make('saveProgress')->schemaComponent('answer-actions', schema: 'content'))
            ->assertNotified('Progress saved');

        Livewire::test(AnswerMaintenanceInspection::class, ['record' => $inspection->id])
            ->assertFormSet(['items.'.$first->id.'.result' => 'N/A', 'tech_remarks' => 'Half done']);
    }

    public function test_a_verifier_who_opens_the_answer_page_is_sent_to_the_inspection_page_instead(): void
    {
        $inspection = $this->create();

        $this->actingAs($this->verifier);

        Livewire::test(AnswerMaintenanceInspection::class, ['record' => $inspection->id])
            ->assertRedirect(MaintenanceInspectionResource::getUrl('view', ['record' => $inspection]));
    }

    public function test_the_header_buttons_sit_in_one_actions_menu_and_previous_and_next_are_icon_only(): void
    {
        $first = $this->create();
        $second = $this->create();
        $third = $this->create();
        $this->actingAs($this->manager);

        $page = Livewire::test(ViewMaintenanceInspection::class, ['record' => $second->id])->instance();
        [$previous, $next, $menu] = $page->getCachedHeaderActions();

        $this->assertTrue($previous->isIconButton());
        $this->assertTrue($next->isIconButton());
        $this->assertInstanceOf(ActionGroup::class, $menu);
        $this->assertSame('Actions', $menu->getLabel());
        $this->assertContains('cancelInspection', array_keys($menu->getFlatActions()));

        // The list is newest first: "Previous" is the newer record and "Next" the older one. The buttons inside the menu still work.
        Livewire::test(ViewMaintenanceInspection::class, ['record' => $second->id])
            ->callAction('cancelInspection', ['remarks' => 'Not needed any more'])
            ->assertHasNoActionErrors();
        $this->assertSame(MaintenanceInspection::CODE_CANCELLED, $second->refresh()->status_code);
    }

    public function test_swiping_left_goes_to_the_next_record_and_swiping_right_to_the_previous_one(): void
    {
        $first = $this->create();
        $second = $this->create();
        $third = $this->create();
        $this->actingAs($this->manager);

        $url = fn (MaintenanceInspection $inspection): string => MaintenanceInspectionResource::getUrl('view', ['record' => $inspection]);

        $page = Livewire::test(ViewMaintenanceInspection::class, ['record' => $second->id])->instance();
        $next = $page->getCachedHeaderActions()[1];
        $script = (string) ($next->getExtraAttributes()['x-data'] ?? '');

        $this->assertStringContainsString('touchstart', $script);
        $this->assertStringContainsString('touchend', $script);
        $this->assertStringContainsString(json_encode(['previous' => $url($third), 'next' => $url($first)], JSON_UNESCAPED_SLASHES), str_replace('\/', '/', $this->urlsOf($script)));
    }

    /** The "urls: {...}" part of the swipe component. */
    private function urlsOf(string $script): string
    {
        preg_match('/urls: (\{.*?\}),/s', $script, $matches);

        return $matches[1] ?? '';
    }

    public function test_a_technician_who_is_not_on_the_inspection_cannot_even_find_it(): void
    {
        $inspection = $this->create();

        $this->actingAs($this->otherTechnician);

        $this->expectException(ModelNotFoundException::class);
        Livewire::test(AnswerMaintenanceInspection::class, ['record' => $inspection->id]);
    }

    public function test_a_verifier_approves_from_the_inspection_page(): void
    {
        $inspection = $this->submittedInspection();

        $this->actingAs($this->verifier);

        Livewire::test(ViewMaintenanceInspection::class, ['record' => $inspection->id])
            ->assertActionVisible('approveInspection')
            ->assertActionVisible('sendBackInspection')
            ->assertActionHidden('doInspection')
            ->assertActionHidden('cancelInspection')
            ->callAction('approveInspection', ['remarks' => 'Looks good'])
            ->assertNotified('Inspection approved');

        $this->assertSame(MaintenanceInspection::CODE_COMPLETED, $inspection->fresh()->status_code);
    }

    public function test_a_verifier_sends_it_back_with_a_reason(): void
    {
        $inspection = $this->submittedInspection();

        $this->actingAs($this->verifier);

        Livewire::test(ViewMaintenanceInspection::class, ['record' => $inspection->id])
            ->callAction('sendBackInspection', ['remarks' => ''])
            ->assertHasActionErrors(['remarks' => 'required']);

        Livewire::test(ViewMaintenanceInspection::class, ['record' => $inspection->id])
            ->callAction('sendBackInspection', ['remarks' => 'Retest the horn'])
            ->assertNotified('Sent back to the technician');

        $this->assertSame(MaintenanceInspection::CODE_PENDING_TECH, $inspection->fresh()->status_code);
    }

    public function test_the_technician_sees_a_do_inspection_button_and_the_verifiers_note_when_it_comes_back(): void
    {
        $inspection = $this->submittedInspection();
        $this->inspections->verify($inspection, $this->verifier, false, 'Retest the horn', null);

        $this->actingAs($this->technician);

        Livewire::test(ViewMaintenanceInspection::class, ['record' => $inspection->id])
            ->assertActionVisible('doInspection')
            ->assertActionHidden('approveInspection')
            ->assertSee('Retest the horn');

        Livewire::test(AnswerMaintenanceInspection::class, ['record' => $inspection->id])
            ->assertSee('Retest the horn');
    }

    public function test_a_manager_cancels_from_the_inspection_page(): void
    {
        $inspection = $this->create();

        $this->actingAs($this->manager);

        Livewire::test(ViewMaintenanceInspection::class, ['record' => $inspection->id])
            ->assertActionVisible('cancelInspection')
            ->callAction('cancelInspection', ['remarks' => 'Unit sold'])
            ->assertNotified('Inspection cancelled');

        $this->assertSame(MaintenanceInspection::CODE_CANCELLED, $inspection->fresh()->status_code);

        Livewire::test(ViewMaintenanceInspection::class, ['record' => $inspection->id])
            ->assertActionHidden('cancelInspection');
    }

    public function test_an_asset_admin_asks_and_the_manager_approves_it_choosing_the_people(): void
    {
        $this->actingAs($this->assetAdmin);

        Livewire::test(CreateMaintenanceInspection::class)
            ->assertFormFieldHidden('technician_emails')
            ->assertFormFieldHidden('verifier_emails')
            ->fillForm([
                'department_code' => 'MECH',
                'equipment_id' => 5,
                'inspection_checklist_id' => InspectionChecklist::query()->value('id'),
                'note' => 'Brakes feel soft',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $request = MaintenanceInspection::query()->latest('id')->firstOrFail();
        $this->assertSame(MaintenanceInspection::CODE_PENDING_MANAGER, $request->status_code);
        $this->assertSame('admin@example.com', $request->requested_by);

        $this->actingAs($this->manager);

        Livewire::test(ViewMaintenanceInspection::class, ['record' => $request->id])
            ->assertActionVisible('approveRequest')
            ->assertActionVisible('rejectRequest')
            ->callAction('approveRequest', ['technician_emails' => ['tech@example.com'], 'verifier_emails' => [], 'remarks' => null])
            ->assertNotified('Request approved and the technicians are told');

        $this->assertSame(MaintenanceInspection::CODE_PENDING_TECH, $request->fresh()->status_code);
    }

    public function test_a_manager_rejects_a_request_with_a_reason(): void
    {
        $request = $this->inspections->requestInspection(['department_code' => 'MECH', 'equipment_id' => 5, 'inspection_checklist_id' => InspectionChecklist::query()->value('id')], $this->assetAdmin);

        $this->actingAs($this->manager);

        Livewire::test(ViewMaintenanceInspection::class, ['record' => $request->id])
            ->callAction('rejectRequest', ['remarks' => 'Not due'])
            ->assertNotified('Request rejected');

        $this->assertSame(MaintenanceInspection::CODE_REJECTED, $request->fresh()->status_code);
    }

    public function test_the_asset_admins_cannot_see_the_people_buttons_and_a_technician_cannot_open_the_create_page(): void
    {
        $inspection = $this->create();

        $this->actingAs($this->technician);
        $this->assertFalse(MaintenanceInspectionResource::canCreate());

        $this->actingAs($this->assetAdmin);
        $this->assertTrue(MaintenanceInspectionResource::canCreate());
        $this->assertFalse($this->assetAdmin->can('cancel', $inspection));
    }

    public function test_the_list_shows_each_person_only_their_own_inspections_and_filters_what_is_waiting_for_them(): void
    {
        $mine = $this->create();
        $theirs = $this->create(['technician_emails' => ['tech2@example.com']]);

        $this->actingAs($this->technician);

        Livewire::test(ListMaintenanceInspections::class)
            ->assertCanSeeTableRecords([$mine])
            ->assertCanNotSeeTableRecords([$theirs])
            ->filterTable('waiting_for_me')
            ->assertCanSeeTableRecords([$mine]);
    }

    public function test_waiting_for_me_follows_each_persons_part_in_the_process(): void
    {
        $toAnswer = $this->create();
        $toVerify = $this->submittedInspection();
        $request = $this->inspections->requestInspection(['department_code' => 'MECH', 'equipment_id' => 5, 'inspection_checklist_id' => InspectionChecklist::query()->value('id')], $this->assetAdmin);

        $ids = fn (AppUser $user): array => MaintenanceInspection::query()->waitingFor($user)->pluck('id')->sort()->values()->all();

        $this->assertContains($toAnswer->id, $ids($this->technician));
        $this->assertNotContains($toVerify->id, $ids($this->technician));
        $this->assertSame([$toVerify->id], $ids($this->verifier));
        $this->assertSame([$request->id], $ids($this->manager));
        $this->assertSame([], $ids($this->assetAdmin));
        $this->assertSame([], $ids($this->otherTechnician));
    }

    public function test_the_dashboard_widget_and_menu_badge_show_what_is_waiting(): void
    {
        $this->create();

        $this->actingAs($this->technician);
        $this->assertTrue(InspectionsWaitingWidget::canView());
        $this->assertSame('1', MaintenanceInspectionResource::getNavigationBadge());
        $this->assertSame('My Inspections', MaintenanceInspectionResource::getNavigationLabel());
        $this->assertSame(1, MaintenanceInspectionResource::getNavigationSort());

        Livewire::test(InspectionsWaitingWidget::class)->assertSee('Inspections waiting for you');

        $this->actingAs($this->assetAdmin);
        $this->assertFalse(InspectionsWaitingWidget::canView());
        $this->assertNull(MaintenanceInspectionResource::getNavigationBadge());
        $this->assertSame('Inspection', MaintenanceInspectionResource::getNavigationLabel());

        $this->actingAs($this->manager);
        $this->assertSame('Inspection', MaintenanceInspectionResource::getNavigationLabel());
    }

    public function test_every_new_ability_can_be_ticked_in_roles_and_permissions(): void
    {
        $abilities = config('filament-shield.resources.manage')[MaintenanceInspectionResource::class];

        $this->assertEqualsCanonicalizing(['viewAny', 'view', 'viewDepartment', 'create', 'request', 'approve', 'answer', 'verify', 'cancel'], $abilities);
    }

    protected function submittedInspection(): MaintenanceInspection
    {
        $inspection = $this->create();
        $inspection = $this->inspections->submit($inspection, $this->technician, $this->allPassed($inspection), null, null);
        Mail::fake();

        return $inspection;
    }
}
