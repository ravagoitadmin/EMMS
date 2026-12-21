<?php

namespace App\Services\Inspections;

use App\Filament\Resources\MaintenanceInspections\MaintenanceInspectionResource;
use App\Models\AppUser;
use App\Models\Department;
use App\Models\Equipment;
use App\Models\InspectionChecklist;
use App\Models\MaintenanceInspection;
use App\Models\MaintenanceInspectionAssignment;
use App\Models\WorkOrder;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * The life of a maintenance inspection, all inside EMS:
 *
 *   request (asset admin/manager) -> approveRequest or rejectRequest (department manager)
 *   create (department manager, straight away) ------------------------------------------> technician's turn
 *   saveAnswers / submit (technician) -> verifier's turn, or Completed when there are no verifiers
 *   verify (verifier): approve -> Completed, reject -> back to the technician
 *   cancel (department manager) at any open step
 *
 * Every step checks the policy (the tick in Roles & Permissions plus "is it mine"), runs in a transaction on a locked
 * row so two people cannot act at once, writes a log row and an activity entry, and then tells the next people.
 */
class InspectionManager
{
    public const RESULTS = ['Passed', 'Failed', 'N/A'];

    public function __construct(private readonly InspectionNotifier $notifier) {}

    /**
     * A manager makes an inspection straight away for chosen technicians (and optional verifiers).
     *
     * @param  array{department_code: string, equipment_id: int|string, inspection_checklist_id: int|string, technician_emails: list<string>, verifier_emails?: list<string>|null, requested_at?: string|null, note?: string|null, attachments?: list<string>|null}  $data
     *
     * @throws AuthorizationException when the user may not create inspections for that department
     * @throws ValidationException when the equipment, checklist or people are not valid for the department
     */
    public function create(array $data, AppUser $manager): MaintenanceInspection
    {
        $departmentCode = strtoupper(trim($data['department_code']));

        if (! $manager->can('create', MaintenanceInspection::class) || ! $this->isOwnDepartment($manager, $departmentCode)) {
            throw new AuthorizationException('You may only create inspections for your own maintenance department.');
        }

        $parts = $this->validatedParts($data, $departmentCode, requirePeople: true);

        $inspection = $this->withUniqueNumber(fn (): MaintenanceInspection => DB::transaction(function () use ($data, $manager, $parts): MaintenanceInspection {
            $inspection = $this->insert($data, $manager, $parts, MaintenanceInspection::CODE_PENDING_TECH);
            $this->assign($inspection, $parts['technicians'], $parts['verifiers']);
            $this->log($inspection, 'Created', $manager);

            return $inspection;
        }));

        $this->activity($inspection, $manager, 'created', "Created inspection {$inspection->inspection_no} for {$inspection->equipment_name}");
        $this->tellTechnicians($inspection->refresh(), 'Inspection waiting for you', 'Please do this inspection.');

        return $inspection;
    }

    /**
     * An asset admin or asset manager asks the department's manager for an inspection; no people are chosen yet.
     *
     * @param  array{department_code: string, equipment_id: int|string, inspection_checklist_id: int|string, requested_at?: string|null, note?: string|null, attachments?: list<string>|null}  $data
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function requestInspection(array $data, AppUser $requester): MaintenanceInspection
    {
        Gate::forUser($requester)->authorize('requestInspection', MaintenanceInspection::class);

        $departmentCode = strtoupper(trim($data['department_code']));
        $parts = $this->validatedParts($data, $departmentCode, requirePeople: false);

        $inspection = $this->withUniqueNumber(fn (): MaintenanceInspection => DB::transaction(function () use ($data, $requester, $parts): MaintenanceInspection {
            $inspection = $this->insert($data, $requester, $parts, MaintenanceInspection::CODE_PENDING_MANAGER);
            $this->log($inspection, 'Requested', $requester);

            return $inspection;
        }));

        $this->activity($inspection, $requester, 'requested', "Requested inspection {$inspection->inspection_no} for {$inspection->equipment_name}");

        $managers = AppUser::query()->where('is_active', true)
            ->whereHas('department', fn ($query) => $query->where('dep_code', $inspection->department_code))
            ->get()
            ->filter(fn (AppUser $user): bool => MaintenanceInspection::allows($user, 'Approve'));

        $this->notifier->notify($inspection, $managers, 'Inspection request needs your approval', 'Please approve this inspection request and choose who does it, or reject it.', $this->viewUrl($inspection));

        return $inspection->refresh();
    }

    /**
     * The manager approves a request and chooses the technicians (and optional verifiers).
     *
     * @param  list<string>  $technicianEmails
     * @param  list<string>  $verifierEmails
     *
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function approveRequest(MaintenanceInspection $inspection, AppUser $manager, array $technicianEmails, array $verifierEmails, ?string $remarks): MaintenanceInspection
    {
        Gate::forUser($manager)->authorize('approve', $inspection);

        $departmentCode = (string) $inspection->department_code;
        $technicians = $this->members('technician', $departmentCode, $this->distinctEmails($technicianEmails));
        $verifiers = $this->members('verifier', $departmentCode, $this->distinctEmails($verifierEmails));

        $errors = array_filter([
            'technician_emails' => $technicians->isEmpty() || $technicians->count() !== count($this->distinctEmails($technicianEmails)) ? 'Choose active technicians of the department.' : null,
            'verifier_emails' => $verifiers->count() !== count($this->distinctEmails($verifierEmails)) ? 'Choose active verifiers of the department, or leave it empty.' : null,
        ]);

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $locked = $this->step($inspection, $manager, 'approve', function (MaintenanceInspection $locked) use ($manager, $technicians, $verifiers, $remarks): void {
            $this->assign($locked, $technicians, $verifiers);

            $locked->update([
                'status' => MaintenanceInspection::STATUS_PENDING_TECH,
                'status_code' => MaintenanceInspection::CODE_PENDING_TECH,
                'manager_action' => 'Approved',
                'manager_action_by' => $manager->user_email,
                'manager_remarks' => $this->clean($remarks),
                'technicians' => $technicians->pluck('user_email')->implode(', '),
                'verifiers' => $verifiers->isEmpty() ? null : $verifiers->pluck('user_email')->implode(', '),
            ]);

            $this->log($locked, 'Approved', $manager, $this->clean($remarks));
        });

        $this->activity($locked, $manager, 'approved', "Approved inspection request {$locked->inspection_no}");
        $this->tellTechnicians($locked, 'Inspection waiting for you', 'Please do this inspection.');
        $this->notifier->notify($locked, $this->requesters($locked), 'Your inspection request was approved', 'The department manager approved your request and assigned the technicians.', $this->viewUrl($locked), $this->clean($remarks));

        return $locked;
    }

    /**
     * The manager turns a request down; the requester is told why.
     *
     * @throws AuthorizationException
     * @throws ValidationException when no reason is given
     */
    public function rejectRequest(MaintenanceInspection $inspection, AppUser $manager, ?string $remarks): MaintenanceInspection
    {
        Gate::forUser($manager)->authorize('approve', $inspection);

        $remarks = $this->requireText($remarks, 'remarks', 'Give the reason for rejecting.');

        $locked = $this->step($inspection, $manager, 'approve', function (MaintenanceInspection $locked) use ($manager, $remarks): void {
            $locked->update([
                'status' => MaintenanceInspection::STATUS_REJECTED,
                'status_code' => MaintenanceInspection::CODE_REJECTED,
                'manager_action' => 'Rejected',
                'manager_action_by' => $manager->user_email,
                'manager_remarks' => $remarks,
                'closed_at' => now(),
            ]);

            $this->log($locked, 'Rejected', $manager, $remarks);
        });

        $this->activity($locked, $manager, 'rejected', "Rejected inspection request {$locked->inspection_no}", ['remarks' => $remarks]);
        $this->notifier->notify($locked, $this->requesters($locked), 'Your inspection request was rejected', 'The department manager did not approve this request.', $this->viewUrl($locked), $remarks);

        return $locked;
    }

    /**
     * A technician keeps what they answered so far, without submitting.
     *
     * @param  array<int|string, array{result?: string|null, remarks?: string|null}>  $answers  keyed by item id
     * @param  list<string>|null  $attachments
     *
     * @throws AuthorizationException
     * @throws ValidationException when a result is not Passed, Failed or N/A
     */
    public function saveAnswers(MaintenanceInspection $inspection, AppUser $technician, array $answers, ?string $remarks, ?array $attachments): MaintenanceInspection
    {
        Gate::forUser($technician)->authorize('answer', $inspection);

        return $this->step($inspection, $technician, 'answer', function (MaintenanceInspection $locked) use ($answers, $remarks, $attachments): void {
            $this->writeAnswers($locked, $answers);
            $locked->update(['tech_remarks' => $this->clean($remarks), 'tech_attachments' => $attachments ?: null]);
        });
    }

    /**
     * A technician submits the finished checklist: to the verifiers, or straight to Completed without any.
     *
     * @param  array<int|string, array{result?: string|null, remarks?: string|null}>  $answers  keyed by item id
     * @param  list<string>|null  $attachments
     *
     * @throws AuthorizationException
     * @throws ValidationException when a task is unanswered or a failed task has no remarks
     */
    public function submit(MaintenanceInspection $inspection, AppUser $technician, array $answers, ?string $remarks, ?array $attachments): MaintenanceInspection
    {
        Gate::forUser($technician)->authorize('answer', $inspection);

        $hasVerifiers = $inspection->assignments()->where('role', MaintenanceInspectionAssignment::VERIFIER)->exists();

        $locked = $this->step($inspection, $technician, 'answer', function (MaintenanceInspection $locked) use ($technician, $answers, $remarks, $attachments, $hasVerifiers): void {
            $this->writeAnswers($locked, $answers);
            $this->assertComplete($locked);

            $now = now();
            $status = $hasVerifiers ? MaintenanceInspection::CODE_PENDING_VERIFIER : MaintenanceInspection::CODE_COMPLETED;

            $locked->update([
                'status' => $hasVerifiers ? MaintenanceInspection::STATUS_PENDING_VERIFIER : MaintenanceInspection::STATUS_COMPLETED,
                'status_code' => $status,
                'tech_action' => 'Submitted',
                'tech_action_by' => $technician->user_email,
                'tech_remarks' => $this->clean($remarks),
                'tech_attachments' => $attachments ?: null,
                'submitted_at' => $now,
                // A new round: an earlier verifier decision no longer applies.
                'verifier_action' => null,
                'verifier_action_by' => null,
                'verifier_remarks' => null,
                'verifier_attachments' => null,
                'verified_at' => null,
                'closed_at' => $hasVerifiers ? null : $now,
            ]);

            $this->log($locked, 'Submitted', $technician, $this->clean($remarks));
        });

        $this->activity($locked, $technician, 'submitted', "Submitted inspection {$locked->inspection_no}");

        if ($hasVerifiers) {
            $this->notifier->notify($locked, $locked->assignedUsers(MaintenanceInspectionAssignment::VERIFIER), 'Inspection waiting for your approval', 'The technician finished this inspection. Please approve it, or send it back.', $this->viewUrl($locked), $this->clean($remarks));
        } else {
            $this->tellCompleted($locked);
        }

        return $locked;
    }

    /**
     * A verifier approves (Completed) or rejects (back to the technician, who sees the reason).
     *
     * @param  list<string>|null  $attachments
     *
     * @throws AuthorizationException
     * @throws ValidationException when rejecting without a reason
     */
    public function verify(MaintenanceInspection $inspection, AppUser $verifier, bool $approve, ?string $remarks, ?array $attachments): MaintenanceInspection
    {
        Gate::forUser($verifier)->authorize('verify', $inspection);

        $remarks = $approve ? $this->clean($remarks) : $this->requireText($remarks, 'remarks', 'Give the reason for sending it back.');

        $locked = $this->step($inspection, $verifier, 'verify', function (MaintenanceInspection $locked) use ($verifier, $approve, $remarks, $attachments): void {
            $now = now();

            $locked->update([
                'status' => $approve ? MaintenanceInspection::STATUS_COMPLETED : MaintenanceInspection::STATUS_PENDING_TECH,
                'status_code' => $approve ? MaintenanceInspection::CODE_COMPLETED : MaintenanceInspection::CODE_PENDING_TECH,
                'verifier_action' => $approve ? 'Approved' : 'Rejected',
                'verifier_action_by' => $verifier->user_email,
                'verifier_remarks' => $remarks,
                'verifier_attachments' => $attachments ?: null,
                'verified_at' => $now,
                'closed_at' => $approve ? $now : null,
            ]);

            $this->log($locked, $approve ? 'Approved' : 'Rejected', $verifier, $remarks);
        });

        $this->activity($locked, $verifier, $approve ? 'verified' : 'returned', ($approve ? 'Approved' : 'Sent back')." inspection {$locked->inspection_no}", ['remarks' => $remarks]);

        if ($approve) {
            $this->tellCompleted($locked, $remarks);
        } else {
            $this->notifier->notify($locked, $locked->assignedUsers(MaintenanceInspectionAssignment::TECHNICIAN), 'Inspection sent back to you', 'The verifier sent this inspection back. Fix what they asked and submit it again.', $this->answerUrl($locked), $remarks);
        }

        return $locked;
    }

    /**
     * Cancels an open inspection at any step. The row stays, marked Cancelled with the reason in its log.
     *
     * @throws AuthorizationException
     * @throws ValidationException when the inspection is already closed, or no reason is given
     */
    public function cancel(MaintenanceInspection $inspection, string $remarks, AppUser $manager): MaintenanceInspection
    {
        if (! MaintenanceInspection::allows($manager, 'Cancel') || ! $inspection->isInDepartmentOf($manager)) {
            throw new AuthorizationException('You may only cancel inspections of your own maintenance department.');
        }

        $remarks = $this->requireText($remarks, 'remarks', 'Give the reason for cancelling.');

        $locked = DB::transaction(function () use ($inspection, $remarks, $manager): MaintenanceInspection {
            $locked = MaintenanceInspection::query()->lockForUpdate()->findOrFail($inspection->id);

            if ($locked->isClosed()) {
                throw ValidationException::withMessages(['remarks' => "Inspection {$locked->inspection_no} is already {$locked->status}."]);
            }

            $locked->update([
                'status' => MaintenanceInspection::STATUS_CANCELLED,
                'status_code' => MaintenanceInspection::CODE_CANCELLED,
                'cancel_remarks' => $remarks,
                'closed_at' => now(),
            ]);

            $this->log($locked, 'Cancelled', $manager, $remarks);

            return $locked;
        });

        $this->activity($locked, $manager, 'cancelled', "Cancelled inspection {$locked->inspection_no}", ['remarks' => $remarks]);

        $people = $locked->assignments()->pluck('user_id');
        $recipients = AppUser::query()->whereIn('user_id', $people)->get()->merge($this->requesters($locked))
            ->reject(fn (AppUser $user): bool => $user->user_id === $manager->user_id);
        $this->notifier->notify($locked, $recipients, 'Inspection cancelled', 'This inspection was cancelled. You do not need to do anything.', $this->viewUrl($locked), $remarks);

        return $locked;
    }

    /**
     * Characters of the random ending: capital letters and digits, without 0/O and 1/I, which are easily mixed up
     * when read aloud or copied from paper.
     */
    private const NUMBER_CHARACTERS = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    /**
     * A new inspection number: IN{first letter of the department}{yymmdd}{4 random characters}, e.g. INM261201K7Q2
     * for Mechanical. Should two inspections draw the same number, the unique index refuses the second, which then
     * draws again (see withUniqueNumber()).
     */
    public function nextNumber(string $departmentCode, CarbonInterface $date): string
    {
        $ending = '';

        for ($i = 0; $i < 4; $i++) {
            $ending .= self::NUMBER_CHARACTERS[random_int(0, strlen(self::NUMBER_CHARACTERS) - 1)];
        }

        return 'IN'.strtoupper(substr($departmentCode, 0, 1)).$date->format('ymd').$ending;
    }

    public function answerUrl(MaintenanceInspection $inspection): string
    {
        return MaintenanceInspectionResource::getUrl('answer', ['record' => $inspection->id]);
    }

    public function viewUrl(MaintenanceInspection $inspection): string
    {
        return MaintenanceInspectionResource::getUrl('view', ['record' => $inspection->id]);
    }

    /**
     * Runs one step on the locked row, after checking again (inside the lock) that the person may still do it.
     *
     * @param  Closure(MaintenanceInspection): void  $apply
     */
    private function step(MaintenanceInspection $inspection, AppUser $user, string $ability, Closure $apply): MaintenanceInspection
    {
        return DB::transaction(function () use ($inspection, $user, $ability, $apply): MaintenanceInspection {
            $locked = MaintenanceInspection::query()->lockForUpdate()->findOrFail($inspection->id);

            Gate::forUser($user)->authorize($ability, $locked);

            $apply($locked);

            return $locked->refresh();
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array{department: Department, equipment: Equipment, checklist: InspectionChecklist, technicians: Collection<int, AppUser>, verifiers: Collection<int, AppUser>}  $parts
     */
    private function insert(array $data, AppUser $by, array $parts, string $statusCode): MaintenanceInspection
    {
        $now = now();
        $department = $parts['department'];
        $equipment = $parts['equipment'];
        $checklist = $parts['checklist'];
        // Entered late, it is numbered and dated by when it was really asked for; the history keeps the entry time.
        $requestedAt = WorkOrder::requestedAt($data['requested_at'] ?? null, $now, 'requested_at');

        $inspection = MaintenanceInspection::query()->create([
            'inspection_no' => $this->nextNumber($department->dep_code, $requestedAt),
            'status' => $statusCode === MaintenanceInspection::CODE_PENDING_MANAGER ? MaintenanceInspection::STATUS_PENDING_MANAGER : MaintenanceInspection::STATUS_PENDING_TECH,
            'status_code' => $statusCode,
            'department_code' => $department->dep_code,
            'department_name' => $department->dep_name,
            'equipment_id' => $equipment->eqm_id,
            'equipment_prc_code' => $equipment->eqm_prc_code,
            'equipment_name' => $equipment->eqm_name,
            'inspection_checklist_id' => $checklist->id,
            'checklist_name' => $checklist->name,
            'requested_by' => $by->user_email,
            'requested_at' => $requestedAt,
            'created_by' => $by->user_id,
            'asset_admin_manager_note' => $this->clean($data['note'] ?? null),
            'request_attachments' => ($data['attachments'] ?? null) ?: null,
            'technicians' => $parts['technicians']->isEmpty() ? null : $parts['technicians']->pluck('user_email')->implode(', '),
            'verifiers' => $parts['verifiers']->isEmpty() ? null : $parts['verifiers']->pluck('user_email')->implode(', '),
        ]);

        $inspection->items()->createMany($checklist->items->values()->map(fn ($item, int $index): array => [
            'sort_order' => $index + 1,
            'task' => $item->name,
        ])->all());

        return $inspection;
    }

    /**
     * @param  Collection<int, AppUser>  $technicians
     * @param  Collection<int, AppUser>  $verifiers
     */
    private function assign(MaintenanceInspection $inspection, Collection $technicians, Collection $verifiers): void
    {
        $rows = [];

        foreach ([MaintenanceInspectionAssignment::TECHNICIAN => $technicians, MaintenanceInspectionAssignment::VERIFIER => $verifiers] as $role => $users) {
            foreach ($users as $user) {
                $rows[] = ['maintenance_inspection_id' => $inspection->id, 'user_id' => $user->user_id, 'role' => $role];
            }
        }

        $inspection->assignments()->delete();

        if ($rows !== []) {
            MaintenanceInspectionAssignment::query()->insert($rows);
        }
    }

    /**
     * Checks the department, equipment, checklist and (when asked) the people, and returns them.
     *
     * @param  array<string, mixed>  $data
     * @return array{department: Department, equipment: Equipment, checklist: InspectionChecklist, technicians: Collection<int, AppUser>, verifiers: Collection<int, AppUser>}
     *
     * @throws ValidationException
     */
    private function validatedParts(array $data, string $departmentCode, bool $requirePeople): array
    {
        $department = Department::query()->where('dep_code', $departmentCode)->where('is_maintenance', true)->first();
        $equipment = Equipment::query()->inspectable()->find($data['equipment_id'] ?? null);
        $checklist = InspectionChecklist::query()->with('items')->where('department_code', $departmentCode)->find($data['inspection_checklist_id'] ?? null);
        $technicianEmails = $this->distinctEmails($data['technician_emails'] ?? []);
        $verifierEmails = $this->distinctEmails($data['verifier_emails'] ?? []);
        $technicians = $requirePeople ? $this->members('technician', $departmentCode, $technicianEmails) : new Collection;
        $verifiers = $requirePeople ? $this->members('verifier', $departmentCode, $verifierEmails) : new Collection;

        $errors = array_filter([
            'department_code' => $department === null ? 'Choose a maintenance department.' : null,
            'equipment_id' => $equipment === null ? 'Choose equipment or a service vehicle that is deployed, available or under maintenance.' : null,
            'inspection_checklist_id' => $checklist === null ? "Choose a checklist of the {$departmentCode} department." : ($checklist->items->isEmpty() ? 'This checklist has no items yet.' : null),
            'technician_emails' => $requirePeople && ($technicians->isEmpty() || $technicians->count() !== count($technicianEmails)) ? 'Choose active technicians of the department.' : null,
            'verifier_emails' => $requirePeople && $verifiers->count() !== count($verifierEmails) ? 'Choose active verifiers of the department, or leave it empty.' : null,
        ]);

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return compact('department', 'equipment', 'checklist', 'technicians', 'verifiers');
    }

    /**
     * @param  array<int|string, array{result?: string|null, remarks?: string|null}>  $answers
     *
     * @throws ValidationException
     */
    private function writeAnswers(MaintenanceInspection $inspection, array $answers): void
    {
        $items = $inspection->items()->get()->keyBy('id');

        foreach ($answers as $itemId => $answer) {
            $item = $items->get((int) $itemId);
            $result = filled($answer['result'] ?? null) ? $answer['result'] : null;

            if ($item === null || ($result !== null && ! in_array($result, self::RESULTS, true))) {
                throw ValidationException::withMessages(['items' => 'Answer each task with Passed, Failed or N/A.']);
            }

            $item->update(['result' => $result, 'remarks' => $this->clean($answer['remarks'] ?? null)]);
        }
    }

    /**
     * @throws ValidationException when a task has no answer, or a failed task has no remarks
     */
    private function assertComplete(MaintenanceInspection $inspection): void
    {
        $items = $inspection->items()->get();

        if ($items->contains(fn ($item): bool => blank($item->result))) {
            throw ValidationException::withMessages(['items' => 'Answer every task before submitting.']);
        }

        if ($items->contains(fn ($item): bool => $item->result === 'Failed' && blank($item->remarks))) {
            throw ValidationException::withMessages(['items' => 'Write remarks for every task that failed.']);
        }
    }

    private function log(MaintenanceInspection $inspection, string $action, AppUser $by, ?string $remarks = null): void
    {
        $inspection->logs()->create([
            'action' => $action,
            'status' => $inspection->status,
            'remarks' => $remarks,
            'performed_by' => $by->user_email,
            'logged_at' => now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $properties
     */
    private function activity(MaintenanceInspection $inspection, AppUser $by, string $event, string $description, array $properties = []): void
    {
        activity('Inspection')
            ->performedOn($inspection)
            ->causedBy($by)
            ->event($event)
            ->withProperties($properties)
            ->log($description);
    }

    private function tellTechnicians(MaintenanceInspection $inspection, string $heading, string $intro): void
    {
        $this->notifier->notify($inspection, $inspection->assignedUsers(MaintenanceInspectionAssignment::TECHNICIAN), $heading, $intro, $this->answerUrl($inspection), null);
    }

    private function tellCompleted(MaintenanceInspection $inspection, ?string $remarks = null): void
    {
        $this->notifier->notify($inspection, $this->requesters($inspection), 'Inspection completed', 'This inspection is completed.', $this->viewUrl($inspection), $remarks);
    }

    /**
     * Whoever asked for the inspection and the manager who approved it.
     *
     * @return Collection<int, AppUser>
     */
    private function requesters(MaintenanceInspection $inspection): Collection
    {
        $emails = array_values(array_unique(array_filter([
            strtolower((string) $inspection->requested_by),
            strtolower((string) $inspection->manager_action_by),
        ])));

        return AppUser::query()->where('is_active', true)->whereIn(DB::raw('lower(user_email)'), $emails)->get();
    }

    private function isOwnDepartment(AppUser $user, string $departmentCode): bool
    {
        return $user->hasRole('super_admin') || strcasecmp((string) $user->department?->dep_code, $departmentCode) === 0;
    }

    private function clean(mixed $text): ?string
    {
        return filled($text) ? trim((string) $text) : null;
    }

    /**
     * @throws ValidationException
     */
    private function requireText(?string $text, string $field, string $message): string
    {
        $text = trim((string) $text);

        if ($text === '') {
            throw ValidationException::withMessages([$field => $message]);
        }

        return $text;
    }

    /**
     * The chosen emails trimmed, lowercased and without blanks or repeats.
     *
     * @param  array<int, mixed>|null  $emails
     * @return list<string>
     */
    private function distinctEmails(?array $emails): array
    {
        return array_values(array_unique(array_filter(
            array_map(fn (mixed $email): string => strtolower(trim((string) $email)), $emails ?? []),
            fn (string $email): bool => $email !== '',
        )));
    }

    /**
     * Active users of the department with the role, among the given emails (case-insensitive).
     *
     * @param  list<string>  $emails
     * @return Collection<int, AppUser>
     */
    private function members(string $role, string $departmentCode, array $emails): Collection
    {
        if ($emails === []) {
            return new Collection;
        }

        return AppUser::query()
            ->where('is_active', true)
            ->whereHas('roles', fn ($query) => $query->where('name', $role))
            ->whereHas('department', fn ($query) => $query->where('dep_code', $departmentCode))
            ->whereIn(DB::raw('lower(user_email)'), $emails)
            ->orderBy('user_fname')
            ->get();
    }

    /**
     * Two managers saving at the same moment can pick the same number; the unique index refuses the second, which
     * then takes the next one.
     *
     * @template T
     *
     * @param  callable(): T  $create
     * @return T
     */
    private function withUniqueNumber(callable $create): mixed
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return $create();
            } catch (UniqueConstraintViolationException $exception) {
                if ($attempt >= 3) {
                    throw $exception;
                }
            }
        }
    }
}
