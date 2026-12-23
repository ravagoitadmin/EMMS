<?php

namespace App\Filament\Resources\ArrivalReports\Support;

use App\Filament\Resources\WorkOrders\WorkOrderResource;
use App\Models\ArrivalReport;
use App\Models\ArrivalReportResponse;
use App\Models\WorkOrder;
use Illuminate\Support\Facades\Auth;

/**
 * How one department's answer reads in the report list and on the report: "Pending", "Not needed", "For
 * information", or its work order numbers (a link for the people who may open the work order).
 */
class DepartmentAnswer
{
    public static function response(ArrivalReport $report, int $departmentId): ?ArrivalReportResponse
    {
        return $report->responses->firstWhere('department_id', $departmentId);
    }

    public static function html(ArrivalReport $report, ?ArrivalReportResponse $response): string
    {
        if ($response === null) {
            return '—';
        }

        return match ($response->status) {
            ArrivalReportResponse::WORK_ORDER => self::workOrderLinks($report, $response),
            ArrivalReportResponse::NOT_NEEDED => '<span style="color:#6b7280">Not needed</span>',
            ArrivalReportResponse::FOR_INFO => '<span style="color:#6b7280">For information</span>',
            default => '<strong style="color:#d97706">Pending</strong>',
        };
    }

    private static function workOrderLinks(ArrivalReport $report, ArrivalReportResponse $response): string
    {
        $workOrders = $report->workOrders->where('wo_dep_id', $response->department_id);

        if ($workOrders->isEmpty()) {
            return 'Work order';
        }

        return $workOrders->map(fn (WorkOrder $workOrder): string => self::link($workOrder))->implode('<br>');
    }

    private static function link(WorkOrder $workOrder): string
    {
        $label = e($workOrder->wo_no);
        $ended = in_array($workOrder->wo_status_id, ['cnc', 'rej'], true);
        $style = $ended ? 'text-decoration:line-through;color:#6b7280' : 'color:#2563eb;font-weight:600';
        $suffix = $ended ? ' <span style="color:#6b7280">('.($workOrder->wo_status_id === 'cnc' ? 'cancelled' : 'rejected').')</span>' : '';

        if (Auth::user()?->can('view', $workOrder)) {
            return '<a href="'.e(WorkOrderResource::getUrl('view', ['record' => $workOrder])).'" style="'.$style.'">'.$label.'</a>'.$suffix;
        }

        return '<span style="'.$style.'">'.$label.'</span>'.$suffix;
    }
}
