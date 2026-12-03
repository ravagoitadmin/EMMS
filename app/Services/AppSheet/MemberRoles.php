<?php

namespace App\Services\AppSheet;

use App\Jobs\PushMemberToAppSheet;
use App\Models\AppUser;
use App\Models\Technician;
use App\Policies\TechnicianPolicy;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

/**
 * Turns the technician or verifier role of a department member on or off, then sends the change to AppSheet.
 */
class MemberRoles
{
    public function __construct(private readonly TechnicianPolicy $policy) {}

    /**
     * @throws AuthorizationException when the user may not change this member
     * @throws ValidationException when the role is not technician / verifier, or it is the member's last role
     */
    public function set(Technician $member, string $role, bool $granted, AppUser $by): void
    {
        if (! $this->policy->update($by, $member)) {
            throw new AuthorizationException('You may only change the technicians and verifiers of your own maintenance department.');
        }

        if (! in_array($role, AppSheetMemberPusher::ROLES, true)) {
            throw ValidationException::withMessages(['role' => 'Only the Technician and Verifier roles can be changed here.']);
        }

        if ($member->hasRole($role) === $granted) {
            return;
        }

        if (! $granted && $member->roles->pluck('name')->intersect(AppSheetMemberPusher::ROLES)->count() <= 1) {
            throw ValidationException::withMessages(['role' => 'A member needs at least one role. Deactivate the account instead.']);
        }

        $granted ? $member->assignRole($role) : $member->removeRole($role);

        activity('Member')
            ->performedOn($member)
            ->causedBy($by)
            ->event('updated')
            ->withProperties(['role' => $role, 'granted' => $granted])
            ->log(($granted ? 'Gave ' : 'Took away ')."the {$role} role ".($granted ? 'to ' : 'from ')."{$member->user_email}");

        PushMemberToAppSheet::dispatch([(string) $member->user_email])->afterCommit();
    }
}
