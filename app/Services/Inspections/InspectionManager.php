<?php

namespace App\Services\Inspections;

use App\Jobs\PushInspectionToAppSheet;
use App\Models\AppUser;
use App\Models\Department;
use App\Models\Equipment;
use App\Models\InspectionChecklist;
use App\Models\MaintenanceInspection;
use App\Services\AppSheet\AppSheetClient;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Creates and cancels maintenance inspections in EMS. Both save in EMS first, then send the change to AppSheet in
 * a queued job after the transaction commits; a failed send is retried by inspections:push-pending.
 */
class InspectionManager
{
    /**
     * Technicians are required; verifiers are optional, but any that are chosen must be active verifiers of the
     * department.
     *
     * @param  array{department_code: string, equipment_id: int|string, inspection_checklist_id: int|string, technician_emails: list<string>, verifier_emails?: list<string>|null, note?: string|null}  $data
     *
     * @throws AuthorizationException when the user may not create inspections for that department
     * @throws ValidationException when the equipment, checklist or people are not valid for the department
     */
    public function create(array $data, AppUser $manager): MaintenanceInspection
    {
        $departmentCode = strtoupper(trim($data['department_code']));

        if (! MaintenanceInspection::canManage($manager, $departmentCode)) {
            throw new AuthorizationException('You may only create inspections for your own maintenance department.');
        }

        $department = Department::query()->where('dep_code', $departmentCode)->where('is_maintenance', true)->first();
        $equipment = Equipment::query()->inspectable()->find($data['equipment_id']);
        $checklist = InspectionChecklist::query()->with('items')->where('department_code', $departmentCode)->find($data['inspection_checklist_id']);
        $technicianEmails = $this->distinctEmails($data['technician_emails'] ?? []);
        $verifierEmails = $this->distinctEmails($data['verifier_emails'] ?? []);
        $technicians = $this->members('technician', $departmentCode, $technicianEmails);
        $verifiers = $this->members('verifier', $departmentCode, $verifierEmails);

        $errors = array_filter([
            'department_code' => $department === null ? 'Choose a maintenance department.' : null,
            'equipment_id' => $equipment === null ? 'Choose equipment or a service vehicle that is deployed, available or under maintenance.' : null,
            'inspection_checklist_id' => $checklist === null ? "Choose a checklist of the {$departmentCode} department." : ($checklist->items->isEmpty() ? 'This checklist has no items yet.' : null),
            'technician_emails' => $technicians === [] || count($technicians) !== count($technicianEmails) ? 'Choose active technicians of the department.' : null,
            // Optional, but every one chosen must be an active verifier of the department.
            'verifier_emails' => count($verifiers) !== count($verifierEmails) ? 'Choose active verifiers of the department, or leave it empty.' : null,
        ]);

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $inspection = $this->withUniqueNumber(fn (): MaintenanceInspection => DB::transaction(function () use ($data, $manager, $department, $equipment, $checklist, $technicians, $verifiers): MaintenanceInspection {
            $now = now();

            $inspection = MaintenanceInspection::query()->create([
                'appsheet_id' => AppSheetClient::newId(),
                'inspection_no' => $this->nextNumber($department->dep_code, $now),
                'status' => MaintenanceInspection::STATUS_PENDING_TECH,
                'status_code' => MaintenanceInspection::CODE_PENDING_TECH,
                'department_code' => $department->dep_code,
                'department_name' => $department->dep_name,
                'equipment_id' => $equipment->eqm_id,
                'equipment_prc_code' => $equipment->eqm_prc_code,
                'equipment_name' => $equipment->eqm_name,
                'inspection_checklist_id' => $checklist->id,
                'checklist_name' => $checklist->name,
                'requested_by' => $manager->user_email,
                'requested_at' => $now,
                'created_by' => $manager->user_id,
                'asset_admin_manager_note' => filled($data['note'] ?? null) ? trim((string) $data['note']) : null,
                'technicians' => implode(', ', $technicians),
                'verifiers' => $verifiers === [] ? null : implode(', ', $verifiers),
                'push_state' => MaintenanceInspection::PUSH_PENDING,
            ]);

            $inspection->items()->createMany($checklist->items->values()->map(fn ($item, int $index): array => [
                'appsheet_id' => AppSheetClient::newId(),
                'sort_order' => $index + 1,
                'task' => $item->name,
            ])->all());

            $inspection->logs()->create([
                'appsheet_id' => AppSheetClient::newId(),
                'action' => 'Created',
                'status' => MaintenanceInspection::STATUS_PENDING_TECH,
                'performed_by' => $manager->user_email,
                'logged_at' => $now,
            ]);

            PushInspectionToAppSheet::dispatch($inspection->id)->afterCommit();

            return $inspection;
        }));

        activity('Inspection')
            ->performedOn($inspection)
            ->causedBy($manager)
            ->event('created')
            ->log("Created inspection {$inspection->inspection_no} for {$inspection->equipment_name}");

        return $inspection;
    }

    /**
     * Cancels an open inspection. The AppSheet row is updated to Cancelled with a log entry, never removed.
     *
     * @throws AuthorizationException
     * @throws ValidationException when the inspection is already completed or cancelled, or no reason is given
     */
    public function cancel(MaintenanceInspection $inspection, string $remarks, AppUser $manager): MaintenanceInspection
    {
        if (! MaintenanceInspection::canManage($manager, $inspection->department_code)) {
            throw new AuthorizationException('You may only cancel inspections of your own maintenance department.');
        }

        $remarks = trim($remarks);

        if ($remarks === '') {
            throw ValidationException::withMessages(['remarks' => 'Give the reason for cancelling.']);
        }

        DB::transaction(function () use ($inspection, $remarks, $manager): void {
            $locked = MaintenanceInspection::query()->lockForUpdate()->findOrFail($inspection->id);

            if ($locked->isClosed()) {
                throw ValidationException::withMessages(['remarks' => "Inspection {$locked->inspection_no} is already {$locked->status}."]);
            }

            $now = now();

            $locked->update([
                'status' => MaintenanceInspection::STATUS_CANCELLED,
                'status_code' => MaintenanceInspection::CODE_CANCELLED,
                'cancel_remarks' => $remarks,
                'closed_at' => $now,
                'appsheet_cancelled_at' => null,
                // An inspection copied from AppSheet becomes one EMS must send the cancel for.
                'push_state' => MaintenanceInspection::PUSH_PENDING,
                'push_error' => null,
                'push_attempts' => 0,
                'appsheet_created_at' => $locked->appsheet_created_at ?? ($locked->isFromEms() ? null : $now),
            ]);

            $locked->logs()->create([
                'appsheet_id' => AppSheetClient::newId(),
                'action' => 'Cancelled',
                'status' => MaintenanceInspection::STATUS_CANCELLED,
                'remarks' => $remarks,
                'performed_by' => $manager->user_email,
                'logged_at' => $now,
            ]);

            PushInspectionToAppSheet::dispatch($locked->id)->afterCommit();
        });

        activity('Inspection')
            ->performedOn($inspection)
            ->causedBy($manager)
            ->event('cancelled')
            ->withProperties(['remarks' => $remarks])
            ->log("Cancelled inspection {$inspection->inspection_no}");

        return $inspection->refresh();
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
     * @return list<string>
     */
    private function members(string $role, string $departmentCode, array $emails): array
    {
        $wanted = array_values(array_unique(array_map(fn (string $email): string => strtolower(trim($email)), $emails)));

        if ($wanted === []) {
            return [];
        }

        return AppUser::query()
            ->where('is_active', true)
            ->whereHas('roles', fn ($query) => $query->where('name', $role))
            ->whereHas('department', fn ($query) => $query->where('dep_code', $departmentCode))
            ->whereIn(DB::raw('lower(user_email)'), $wanted)
            ->orderBy('user_fname')
            ->pluck('user_email')
            ->all();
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
