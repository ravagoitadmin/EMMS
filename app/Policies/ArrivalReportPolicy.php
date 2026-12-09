<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\ArrivalReport;
use App\Services\ArrivalReports\ArrivalReportService;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User as AuthUser;

class ArrivalReportPolicy
{
    use HandlesAuthorization;

    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser->can('ViewAny:ArrivalReportResource');
    }

    public function view(AuthUser $authUser, ArrivalReport $arrivalReport): bool
    {
        return $authUser->can('View:ArrivalReportResource');
    }

    /**
     * Making a report is the asset team's job (the operators hand them the paper form).
     */
    public function create(AuthUser $authUser): bool
    {
        return $authUser->can('Create:ArrivalReportResource');
    }

    /**
     * Whether the person may edit reports. Whether this report can still be edited (no department has answered) is
     * a state check on the model.
     */
    public function update(AuthUser $authUser, ArrivalReport $arrivalReport): bool
    {
        return $authUser->can('Update:ArrivalReportResource');
    }

    /**
     * A manager of a maintenance department answers for their own department only.
     */
    public function respond(AuthUser $authUser, ArrivalReport $arrivalReport): bool
    {
        return $authUser->can('Respond:ArrivalReportResource')
            && (bool) ($authUser->is_active ?? true)
            && app(ArrivalReportService::class)->isMaintenanceDepartment($authUser->user_dep_id !== null ? (int) $authUser->user_dep_id : null);
    }

    public function delete(AuthUser $authUser, ArrivalReport $arrivalReport): bool
    {
        return false;
    }

    public function deleteAny(AuthUser $authUser): bool
    {
        return false;
    }
}
