<?php

namespace App\Services\WorkOrders;

use App\Models\WorkOrder;
use App\Models\WorkOrderLog;
use App\Models\WorkOrderLogUpdate;
use Barryvdh\DomPDF\Facade\Pdf;
use Barryvdh\DomPDF\PDF as DomPdfDocument;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The printable work order: the company's paper form (Doc ID MINT-WO-NCrn, rev. 1) on Letter paper, filled in
 * with what EMS knows. Everything else on the form is left blank to be written by hand. Written-in values are never
 * cut: their boxes grow, and the form continues on a second page when it has to.
 */
class WorkOrderPrintForm
{
    /** Size of the written-in text, in points. */
    public const FONT_SIZE = 8;

    /** Safety limit on the lines of one value, so that a runaway text cannot make an endless PDF. */
    private const MAX_LINES = 400;

    /** The form's coordinates are pixels of the 300 dpi paper form; a PDF is measured in points. */
    private const POINTS_PER_PIXEL = 0.24;

    /** Seconds spent in each step of the last pdf() call, for the timing log. @var array<string, float> */
    private array $timings = [];

    public function download(WorkOrder $workOrder): StreamedResponse
    {
        $pdf = $this->pdf($workOrder);

        return response()->streamDownload(
            function () use ($pdf, $workOrder): void {
                $startedAt = microtime(true);
                $output = $pdf->output();
                $this->logTimings('export', $workOrder, microtime(true) - $startedAt);

                echo $output;
            },
            $workOrder->wo_no.'.pdf',
            ['Content-Type' => 'application/pdf'],
        );
    }

    public function pdf(WorkOrder $workOrder): DomPdfDocument
    {
        $startedAt = microtime(true);

        $pdf = Pdf::setOption(['isRemoteEnabled' => false, 'defaultFont' => 'Helvetica'])->setPaper('letter', 'portrait');

        $measure = $this->measure($pdf);

        $this->timings = ['setup' => microtime(true) - $startedAt];

        $dataStartedAt = microtime(true);
        $form = $this->fields($workOrder);
        $this->timings['data'] = microtime(true) - $dataStartedAt;

        $viewStartedAt = microtime(true);

        $pdf->loadView('reports.work-order-report', $this->viewData($workOrder, $form, $measure));

        $this->timings['view'] = microtime(true) - $viewStartedAt;

        return $pdf;
    }

    /**
     * The same form as a web page, to be read on screen only: there is no file to download, and it does not print.
     */
    public function previewHtml(WorkOrder $workOrder): string
    {
        $measure = $this->measure(Pdf::setOption(['defaultFont' => 'Helvetica']));

        return view('reports.work-order-report', [
            ...$this->viewData($workOrder, $this->fields($workOrder), $measure),
            'isPreview' => true,
        ])->render();
    }

    /**
     * The width of a text in points, in the form's own font, so both the PDF and the preview wrap it the same way.
     *
     * @return callable(string): float
     */
    private function measure(DomPdfDocument $pdf): callable
    {
        $fontMetrics = $pdf->getDomPDF()->getFontMetrics();
        $font = $fontMetrics->getFont('Helvetica');

        return fn (string $text): float => $fontMetrics->getTextWidth($text, $font, self::FONT_SIZE);
    }

    /**
     * @param  array<string, mixed>  $form
     * @param  callable(string): float  $measure
     * @return array<string, mixed>
     */
    private function viewData(WorkOrder $workOrder, array $form, callable $measure): array
    {
        return [
            'workOrder' => $workOrder,
            'form' => $form,
            'wrap' => fn (string|array|null $text, float $width): array => $this->wrapLines($text, $width, $measure),
            // Fills the first lines at one width and the rest at another, for a box that carries on overleaf.
            'split' => function (array $entries, int $lines, float $width, float $restWidth) use ($measure): array {
                $wrapped = $this->fitEntries($entries, [...array_fill(0, $lines, $width), ...array_fill(0, self::MAX_LINES, $restWidth)], $measure);

                return [array_slice($wrapped, 0, $lines), array_slice($wrapped, $lines)];
            },
            'logo' => 'data:image/png;base64,'.base64_encode((string) file_get_contents(resource_path('images/work-order-logo.png'))),
        ];
    }

    /**
     * One log line with where the time went (milliseconds), so a slow export on the server can be traced: building
     * the data, drawing the form (view), and rendering the PDF. It also notes the server settings that matter.
     */
    public function logTimings(string $via, WorkOrder $workOrder, float $renderSeconds): void
    {
        $ms = fn (float $seconds): int => (int) round($seconds * 1000);

        Log::info('Work order PDF timing', [
            'wo_no' => $workOrder->wo_no,
            'via' => $via,
            'setup_ms' => $ms($this->timings['setup'] ?? 0),
            'data_ms' => $ms($this->timings['data'] ?? 0),
            'view_ms' => $ms($this->timings['view'] ?? 0),
            'render_ms' => $ms($renderSeconds),
            'total_ms' => $ms(array_sum($this->timings) + $renderSeconds),
            'since_request_start_ms' => defined('LARAVEL_START') ? $ms(microtime(true) - LARAVEL_START) : null,
            'peak_mb' => (int) round(memory_get_peak_usage(true) / 1048576),
            'gd' => extension_loaded('gd'),
            'opcache' => (bool) ini_get('opcache.enable'),
            'storage_writable' => is_writable(storage_path()),
            'fonts_dir_writable' => is_dir(storage_path('fonts')) ? is_writable(storage_path('fonts')) : null,
        ]);
    }

    /**
     * What goes in the blanks of the form. The requester's own words are the "work requested"; a manager's
     * description on top of them is the "problem found". Completion details only show once completed (a cancelled
     * or rejected work order is closed too, but not completed).
     *
     * @return array{requested: list<string>, problem: ?string, solution: list<string>, cause: ?string, remarks: list<string>, machine: ?string, date_requested: ?string, requested_by: list<string>, priority: ?string, workers: list<string>, location: ?string, approved_by: ?string, date_completed: ?string, work_type: ?string, critical_type: ?string, parts_replaced: ?bool, parts_details: ?string, defective_parts: ?bool, defective_returned_to: ?string, failure_codes: list<string>, time_begin: ?string, time_end: ?string, time_total: ?string}
     */
    public function fields(WorkOrder $workOrder): array
    {
        $workOrder->loadMissing(['equipment', 'priority', 'createdBy', 'completionRequestedBy', 'workers', 'logs.by', 'logUpdates.by']);

        $logs = $workOrder->logs->sortByDesc('wol_id');
        $isCompleted = $workOrder->wo_status_id === 'cmp';

        /** @var ?WorkOrderLog $assignment */
        $assignment = $logs->firstWhere('wol_a_id', 'as');
        /** @var ?WorkOrderLog $completion */
        $completion = $isCompleted ? $logs->first(fn (WorkOrderLog $log): bool => in_array($log->wol_a_id, ['approve', 'cwo'], true)) : null;

        $requester = $workOrder->createdBy?->full_name;
        $reviewer = $assignment?->by?->full_name;
        $hasRequesterDescription = filled($workOrder->wo_req_desc);
        $equipment = $workOrder->equipment;

        return [
            'requested' => array_values(array_filter([
                $workOrder->wo_title,
                $hasRequesterDescription ? $workOrder->wo_req_desc : $workOrder->wo_desc,
            ], filled(...))),
            // What the technician found; older work orders only have the manager's description on top of the request.
            'problem' => filled($workOrder->wo_problem_found) ? $workOrder->wo_problem_found : ($hasRequesterDescription ? $workOrder->wo_desc : null),
            'solution' => $this->solution($workOrder),
            'cause' => $workOrder->wo_root_cause,
            'remarks' => $this->remarks($workOrder, $logs, $completion),
            // By its asset code; equipment that has none is still named.
            'machine' => $equipment?->eqm_prc_code ?: $equipment?->eqm_name,
            'date_requested' => ($workOrder->wo_requested_dt ?? $workOrder->wo_created_dt)?->format('M d, Y'),
            'requested_by' => filled($reviewer) && $reviewer !== $requester
                ? ["Requested: {$requester}", "Reviewed: {$reviewer}"]
                : array_values(array_filter([$requester])),
            'priority' => $workOrder->priority?->prio_name,
            'workers' => $workOrder->workers->map->full_name->values()->all(),
            'location' => $equipment?->effectiveLocation()?->full_path,
            'approved_by' => $completion?->by?->full_name,
            'work_type' => filled($workOrder->wo_work_type) ? $workOrder->wo_work_type.' - '.config("work_orders.work_types.{$workOrder->wo_work_type}") : null,
            'critical_type' => $workOrder->wo_critical_type,
            'parts_replaced' => $workOrder->wo_parts_replaced,
            'parts_details' => $workOrder->wo_parts_details,
            'defective_parts' => $workOrder->wo_defective_parts,
            'defective_returned_to' => $workOrder->wo_defective_returned_to,
            'failure_codes' => array_values($workOrder->wo_failure_codes ?? []),
            'time_begin' => $workOrder->wo_work_started_at?->format('H:i'),
            'time_end' => $workOrder->wo_work_ended_at?->format('H:i'),
            'time_total' => $workOrder->wo_work_started_at !== null && $workOrder->wo_work_ended_at !== null
                ? intdiv($minutes = (int) $workOrder->wo_work_started_at->diffInMinutes($workOrder->wo_work_ended_at), 60).':'.str_pad((string) ($minutes % 60), 2, '0', STR_PAD_LEFT)
                : null,
            'date_completed' => $isCompleted && $workOrder->wo_closed_dt
                ? Carbon::parse($workOrder->wo_closed_dt)->format('M d, Y h:i A')
                : null,
        ];
    }

    /**
     * "Remarks/Testing": why the work order was cancelled or rejected, the technician's remarks and the manager's note
     * at completion. Each says who wrote it: "Name; remark".
     *
     * @param  Collection<int, WorkOrderLog>  $logs  Newest first.
     * @return list<string>
     */
    private function remarks(WorkOrder $workOrder, Collection $logs, ?WorkOrderLog $completion): array
    {
        [$action, $label] = match (true) {
            $workOrder->wo_status_id === 'cnc' => ['cancel', 'Cancelled'],
            $workOrder->wo_status_id === 'rej' => ['reject', 'Rejected'],
            $workOrder->wasSentBack() => ['reject', 'Completion rejected'],
            default => [null, null],
        };

        /** @var ?WorkOrderLog $refusal */
        $refusal = $action === null ? null : $logs->firstWhere('wol_a_id', $action);

        $signed = fn (?string $writer, ?string $remark): ?string => filled($remark) && filled($writer) ? "{$writer}; {$remark}" : $remark;

        return array_values(array_filter([
            $refusal ? trim("{$label} by {$refusal->by?->full_name}").(filled($refusal->wol_note) ? "; {$refusal->wol_note}" : '') : null,
            $signed($workOrder->completionRequestedBy?->full_name, $workOrder->wo_completion_remarks),
            $signed($completion?->by?->full_name, $completion?->wol_note),
        ], filled(...)));
    }

    /**
     * "Solusyon": what was done to fix it, then the updates along the way (added in EMS or replied by email), oldest
     * first, each saying when and by whom. What does not fit on the front of the form carries on at the back.
     *
     * @return list<string>
     */
    private function solution(WorkOrder $workOrder): array
    {
        $updates = $workOrder->logUpdates->sortBy('wolu_id')->map(fn (WorkOrderLogUpdate $update): string => trim(
            ($update->wolu_dt ? Carbon::parse($update->wolu_dt)->format('M d h:i A') : '').' '.$update->by?->full_name
        ).'; '.$update->wolu_update_note);

        return array_values(array_filter([$workOrder->wo_corrective_action, ...$updates->values()->all()], filled(...)));
    }

    /**
     * Word-wraps text to a width, with no limit on the number of lines: the box it goes into grows with it. A list
     * starts each of its entries on a new line.
     *
     * @param  string|list<string>|null  $text
     * @param  float  $width  Points.
     * @param  callable(string): float  $measure
     * @return list<string>
     */
    public function wrapLines(string|array|null $text, float $width, callable $measure): array
    {
        $widths = array_fill(0, self::MAX_LINES, $width);

        return is_array($text) ? $this->fitEntries($text, $widths, $measure) : $this->fit($text, $widths, $measure);
    }

    /**
     * Puts each entry on its own line (or lines) of a box. When the box is full, its last line ends in "…".
     *
     * @param  list<string>  $entries
     * @param  list<float>  $widths
     * @param  callable(string): float  $measure
     * @return list<string>
     */
    public function fitEntries(array $entries, array $widths, callable $measure): array
    {
        $lines = [];

        foreach ($entries as $entry) {
            $remaining = array_slice($widths, count($lines));

            if ($remaining === []) {
                $last = array_key_last($lines);

                if ($last !== null && ! str_ends_with($lines[$last], '…')) {
                    $lines[$last] = $this->markAsCut($lines[$last], $widths[$last], $measure);
                }

                break;
            }

            array_push($lines, ...$this->fit($entry, $remaining, $measure));
        }

        return $lines;
    }

    /**
     * Word-wraps text onto the ruled lines of a box. The form has a fixed number of lines, so text that does not
     * fit ends in "…" (the whole text stays in EMS).
     *
     * @param  list<float>  $widths  The width of each line available, in points.
     * @param  callable(string): float  $measure
     * @return list<string>
     */
    public function fit(?string $text, array $widths, callable $measure): array
    {
        $words = preg_split('/\s+/u', trim((string) $text), -1, PREG_SPLIT_NO_EMPTY);
        $lines = [];

        foreach ($widths as $width) {
            if ($words === []) {
                break;
            }

            $line = '';

            while ($words !== []) {
                $candidate = ltrim($line.' '.$words[0]);

                if ($measure($candidate) > $width) {
                    break;
                }

                $line = $candidate;
                array_shift($words);
            }

            // A single word wider than the line is cut where the line ends.
            if ($line === '') {
                $length = 1;

                while ($length < mb_strlen($words[0]) && $measure(mb_substr($words[0], 0, $length + 1)) <= $width) {
                    $length++;
                }

                $line = mb_substr($words[0], 0, $length);
                $words[0] = mb_substr($words[0], $length);
                $words = array_values(array_filter($words, fn (string $word): bool => $word !== ''));
            }

            $lines[] = $line;
        }

        if ($words !== [] && $lines !== []) {
            $last = array_key_last($lines);
            $lines[$last] = $this->markAsCut($lines[$last], $widths[$last], $measure);
        }

        return $lines;
    }

    /**
     * @param  callable(string): float  $measure
     */
    private function markAsCut(string $line, float $width, callable $measure): string
    {
        while (mb_strlen($line) > 1 && $measure($line.'…') > $width) {
            $line = mb_substr($line, 0, -1);
        }

        return $line.'…';
    }
}
