<?php

namespace App\Http\Controllers;

use App\Models\WorkOrder;
use App\Services\WorkOrders\WorkOrderPrintForm;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

/**
 * The preview of a printable work order: the same PDF as "Export PDF", shown in the browser with the print dialog
 * already open. Like the export, it is for managers who may view the work order, once it is completed and closed.
 */
class WorkOrderPrintController extends Controller
{
    public function __invoke(WorkOrder $workOrder, WorkOrderPrintForm $printForm): Response
    {
        abort_unless(Auth::user()?->is_active && Auth::user()->hasRole('manager'), 403);
        Gate::authorize('view', $workOrder);
        abort_unless($workOrder->isCompleted(), 403, 'A work order can be printed once it is completed.');

        $pdf = $printForm->pdf($workOrder);
        $renderStartedAt = microtime(true);
        $pdf->render();
        $printForm->logTimings('preview', $workOrder, microtime(true) - $renderStartedAt);
        // Run by the browser's PDF viewer when the file opens, like pressing Ctrl+P.
        $pdf->getDomPDF()->getCanvas()->javascript('this.print();');

        return $pdf->stream($workOrder->wo_no.'.pdf');
    }
}
