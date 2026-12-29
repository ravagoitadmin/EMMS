@php
    /*
     * The company's paper work order form (Doc ID MINT-WO-NCrn, rev. 1) on Letter paper, filled in with what EMS knows.
     * Nothing has a fixed height: every written-in value is word-wrapped (see WorkOrderPrintForm::wrapLines) and its box
     * grows with it, so long text is never cut. The back (page 2) is a full page that carries on the solution.
     * DomPDF has no grid or flex, so the layout is made of tables. Do not give them "table-layout: fixed": DomPDF then
     * ignores the column widths and makes every column equally wide, so the left column runs under the right one.
     */
    $mainWidth = 387;   // points: width of the left column. With its borders, the gap and the right column it fills the 564pt page
    $sideWidth = 168;   // points: width of the right column
    $pad = 6;           // points: left and right padding of a box

    // Written-in text on ruled lines: one div per wrapped line, at least $min lines so the form still has room to write by hand.
    $ruledLines = function (array $lines, int $min = 1): string {
        $html = '';

        for ($i = 0; $i < max($min, count($lines)); $i++) {
            $html .= '<div class="rule">'.(isset($lines[$i]) ? e($lines[$i]) : '&nbsp;').'</div>';
        }

        return $html;
    };

    $ruled = fn (string|array|null $value, float $width, int $min = 1): string => $ruledLines($wrap($value, $width - 2 * $pad), $min);

    // Written-in text in a plain box (right column): the wrapped lines, or nothing.
    $plain = function (string|array|null $value, float $width) use ($wrap, $pad): string {
        $html = '';

        foreach ($wrap($value, $width - 2 * $pad) as $line) {
            $html .= '<div class="plain">'.e($line).'</div>';
        }

        return $html ?: '<div class="plain">&nbsp;</div>';
    };

    // A box on the form, with a cross in it when the answer is yes.
    $tick = fn (?bool $on, string $style = ''): string => '<i class="tick" style="'.$style.'">'.($on ? 'X' : '').'</i>';

    $requested = array_values($form['requested']);
    $requestedRows = max(4, count($requested));
    $workWidth = $mainWidth - 24 - 3 * 26;
    $workers = $form['workers'];

    // The front keeps to one page: the solution gets the lines the other boxes leave, and the rest goes to the back.
    $extraLines = max(0, count($wrap($form['problem'], $mainWidth - 2 * $pad)) - 2)
        + max(0, count($wrap($form['cause'], $mainWidth - 2 * $pad)) - 2)
        + max(0, count($wrap($form['parts_details'], $mainWidth - 2 * $pad)) - 2)
        + max(0, count($wrap($form['remarks'], $mainWidth - 2 * $pad)) - 4)
        + collect($requested)->sum(fn (?string $entry): int => max(0, count($wrap($entry, $workWidth - 2 * $pad)) - 2));
    $solutionLines = max(3, 12 - $extraLines);
    $backWidth = 562;    // points: the whole page, less its borders
    $backLines = 47;     // ruled lines that fill the back
    [$solutionFront, $solutionBack] = $split($form['solution'], $solutionLines, $mainWidth - 2 * $pad, $backWidth - 2 * $pad);

    $priorityCodes = [['10-Month (October)', 'Emergency'], ['22- Year (2022)', 'Urgent'], ['0001-Sequence no. (0001-0099)', 'Normal'], ['Sample: <b>1022-0001</b>', 'Programmed']];
    $failureCodes = [
        'ARLK' => 'Air Leak', 'ALRM' => 'Alarm or Problem Indicator', 'BRNG' => 'Bearing Problem', 'CALB' => 'Calibration Problem',
        'DIRT' => 'Dirt or Foreign Matter Problem', 'ADJS' => 'Equipment Adjustment Required', 'XLUB' => 'Excessive Lubrication',
        'NOIS' => 'Excessive Noise', 'VIBR' => 'Excessive Vibration', 'LLUB' => 'Lack of Lubrication',
        'WIRE' => 'Loose or Broken Connection or Wire', 'ALIN' => 'Misalignment', 'NAIR' => 'No Air', 'NPWR' => 'No Power',
        'OLLK' => 'Oil Leak', 'XHOT' => 'Overheating or Smoking', 'BROK' => 'Part of Equipment is Physically Broken',
        'SHRT' => 'Short Circuit', 'OTHERS' => '',
    ];
@endphp
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <title>Work Order - {{ $workOrder->wo_no }}</title>
    <style>
        @page { margin: 22pt 24pt 20pt 24pt; }

        body { margin: 0; font-family: Helvetica, Arial, sans-serif; font-size: 8pt; color: #000; }

        table { border-collapse: collapse; }
        td, th { vertical-align: top; }
        .form tr, .side tr { page-break-inside: avoid; }

        .frame { width: 100%; }
        .frame > tbody > tr > td { padding: 0; }

        .form { width: {{ $mainWidth }}pt; }
        .form td.num { width: 24pt; }
        .form td.work { width: {{ $workWidth - 4 }}pt; } /* less the column borders */
        .form td.time { width: 26pt; }
        .form td, .form th { border: 0.8pt solid #000; padding: 0; }
        .form th { font-weight: normal; font-size: 9pt; padding: 3pt 2pt; text-align: center; }
        .form th small { font-family: Times, serif; font-style: italic; font-weight: bold; font-size: 6pt; }

        .cell { padding: 2pt {{ $pad }}pt; }
        .num { text-align: center; padding-top: 3pt; }
        .time { text-align: center; font-size: 6pt; padding-top: 4pt; }
        .label { font-size: 10pt; padding: 3pt {{ $pad }}pt 0; }
        .label i { display: block; font-family: Times, serif; font-weight: bold; font-size: 6.5pt; }

        /* One written-in line: the ruled line is its bottom border */
        .rule { height: 14pt; line-height: 14pt; padding: 0 {{ $pad }}pt; border-bottom: 0.5pt solid #888; white-space: nowrap; overflow: hidden; font-size: 8pt; }
        .plain { padding: 0 {{ $pad }}pt; line-height: 10pt; white-space: nowrap; overflow: hidden; font-size: 8pt; }

        .tick { display: inline-block; width: 9pt; height: 9pt; border: 0.8pt solid #000; vertical-align: middle; text-align: center; font-style: normal; font-weight: bold; font-size: 8pt; line-height: 9pt; }
        .checks { padding: 6pt {{ $pad }}pt; font-size: 10pt; }
        .checks span { margin-right: 14pt; }

        .side { width: {{ $sideWidth }}pt; }
        .side td, .side th { border: 0.8pt solid #000; padding: 0; }
        .caption { font-size: 7.5pt; padding: 3pt {{ $pad }}pt 1pt; }
        .gap td { border: 0; height: 6pt; }

        .back { page-break-before: always; }
        .back-box { width: {{ $backWidth }}pt; border: 0.8pt solid #000; padding-bottom: 6pt; }

        .ref { width: {{ $sideWidth }}pt; font-size: 5pt; margin-bottom: 4pt; }
        .ref td, .ref th { border: 0.5pt solid #000; padding: 0.4pt 3pt; line-height: 6.4pt; text-align: left; font-weight: normal; }
        .ref th { font-weight: bold; }
        .center { text-align: center; }

        @if ($isPreview ?? false)
            /* On screen: the margins of the paper, and nothing clipped when a phone uses another font. */
            html { overflow: hidden; }
            body { width: 564pt; padding: 8pt; }
            .rule { height: auto; min-height: 14pt; white-space: normal; }
            .plain { white-space: normal; }
            .back { margin-top: 24pt; border-top: 1pt dashed #888; padding-top: 16pt; }
            @media print { body { display: none; } }
        @endif
    </style>
</head>

<body>
    {{-- Heading --}}
    <table style="width: 100%; margin-bottom: 4pt;">
        <tr>
            <td style="width: 150pt; vertical-align: bottom;">
                <img src="{{ $logo }}" style="width: 32pt; height: 30pt;">
                <span style="font-size: 6.4pt; font-weight: bold; color: #444;">RAVAGO EQUIPMENT RENTALS INC.</span>
            </td>
            <td style="font-size: 19pt; vertical-align: bottom; padding-left: 40pt;">Work Order</td>
        </tr>
    </table>

    <table class="frame">
        <tr>
            {{-- ============ Left: the form ============ --}}
            <td style="width: {{ $mainWidth }}pt;">
                <table class="form">
                    <tr>
                        <th>No.</th>
                        <th>Work Requested:<br><small>Ano ang nilapit na problema ng driver/operator/checker?</small></th>
                        <th colspan="3">TIME<br><span style="font-size: 6pt;">Begin&nbsp;&nbsp;End&nbsp;&nbsp;Total</span></th>
                    </tr>
                    @for ($i = 0; $i < $requestedRows; $i++)
                        <tr>
                            <td class="num">{{ isset($requested[$i]) ? $i + 1 : '' }}</td>
                            <td class="work">@php $lines = $wrap($requested[$i] ?? null, $workWidth - 2 * $pad); @endphp
                                @for ($l = 0; $l < max(2, count($lines)); $l++)
                                    <div class="plain" style="height: 14pt; line-height: 14pt;">{{ $lines[$l] ?? '' }}&nbsp;</div>
                                @endfor
                            </td>
                            <td class="time">{{ $i === 0 ? $form['time_begin'] : '' }}</td><td class="time">{{ $i === 0 ? $form['time_end'] : '' }}</td><td class="time">{{ $i === 0 ? $form['time_total'] : '' }}</td>
                        </tr>
                    @endfor

                    <tr><td colspan="5"><div class="label">Ano ang nakitang problema:<i>(Saang parte ng equipment? Paki detalye.)</i></div>{!! $ruled($form['problem'], $mainWidth, 2) !!}</td></tr>
                    <tr><td colspan="5"><div class="label">Solusyon:</div>{!! $ruledLines($solutionFront, $solutionLines) !!}</td></tr>
                    <tr><td colspan="5"><div class="label">Dahilan ng Sira:</div>{!! $ruled($form['cause'], $mainWidth, 2) !!}</td></tr>
                    <tr>
                        <td colspan="5">
                            <div class="checks"><span>May sira bang pyesa?</span><span>{!! $tick($form['parts_replaced'] === false) !!} None</span><span>{!! $tick($form['parts_replaced'] === true) !!} Yes:</span></div>
                            <div class="label">Part Number/Pyesa na Pinalitan:<i>(Pakilagay ang PN o details ng pyesa)</i></div>
                            {!! $ruled($form['parts_details'], $mainWidth, 2) !!}
                        </td>
                    </tr>
                    <tr>
                        <td colspan="5">
                            <div class="label">Remarks/Testing:</div>
                            {!! $ruled($form['remarks'], $mainWidth, 4) !!}
                            <div class="checks">Defective Parts: <span style="margin-left: 6pt;">{!! $tick($form['defective_parts'] === false) !!} None</span><span>{!! $tick($form['defective_parts'] === true) !!} Returned to: <u>{{ $form['defective_returned_to'] ?: '____________' }}</u></span></div>
                        </td>
                    </tr>
                    <tr>
                        <td colspan="5" style="padding: 0;">
                            <table style="width: 100%; table-layout: fixed;">
                                <tr>
                                    <td style="width: 50%; border: 0; border-right: 0.8pt solid #000; padding: 3pt {{ $pad }}pt; font-size: 10pt;">Location{!! $plain($form['location'], $mainWidth / 2) !!}</td>
                                    <td style="width: 50%; border: 0; padding: 3pt {{ $pad }}pt; font-size: 10pt;">Failure Code<div style="font-size: 9pt; padding-top: 3pt;">@foreach ([0, 1, 2, 3] as $n)<span style="margin-right: 8pt;">{{ $n + 1 }}. {{ $form['failure_codes'][$n] ?? '' }}</span>@endforeach</div></td>
                                </tr>
                                <tr>
                                    <td style="border: 0; border-top: 0.8pt solid #000; border-right: 0.8pt solid #000; padding: 3pt {{ $pad }}pt; font-size: 10pt;">Completion Approval{!! $plain($form['approved_by'], $mainWidth / 2) !!}</td>
                                    <td style="border: 0; border-top: 0.8pt solid #000; padding: 3pt {{ $pad }}pt; font-size: 10pt;">Date Completed{!! $plain($form['date_completed'], $mainWidth / 2) !!}</td>
                                </tr>
                            </table>
                        </td>
                    </tr>
                </table>

                <div style="font-family: Times, serif; font-style: italic; font-size: 6pt; margin-top: 4pt;">*Ang pumirma ng <b><u>COMPLETION APPROVAL</u></b> ang magiging responsable kung may kulang o maling detalye na nilagay ang nagsulat ng <b>WORK ORDER</b> na ito.</div>
                <div style="font-size: 9pt; margin-top: 12pt;"><i class="tick" style="width: 12pt; height: 12pt;"></i> Controlled Copy &nbsp;&nbsp;<i class="tick" style="width: 12pt; height: 12pt; text-align: center; line-height: 12pt; color: #d00; border-color: #d00;">X</i> Uncontrolled Copy &nbsp;&nbsp;<span style="font-size: 8pt;">Rev. 1 Doc ID. MINT-WO-NCrn July 26,2022</span></div>
            </td>

            <td style="width: 8pt;"></td>

            {{-- ============ Right: details ============ --}}
            <td style="width: {{ $sideWidth }}pt;">
                <table class="side">
                    <tr><td><div class="caption">Work Order No.</div>{!! $plain($workOrder->wo_no, $sideWidth) !!}<div style="height: 3pt;"></div></td></tr>
                    <tr>
                        <td style="padding: 0;">
                            <table style="width: 100%;">
                                <tr>
                                    <td style="border: 0; border-right: 0.8pt solid #000; width: 106pt;"><div class="caption">Machine Description</div>{!! $plain($form['machine'], 106) !!}<div style="height: 3pt;"></div></td>
                                    <td style="border: 0; padding: 3pt 4pt; font-size: 7pt;">Critical Type<br>A1 {!! $tick($form['critical_type'] === 'A1', 'width: 7pt; height: 7pt; line-height: 7pt; font-size: 6pt;') !!} A2 {!! $tick($form['critical_type'] === 'A2', 'width: 7pt; height: 7pt; line-height: 7pt; font-size: 6pt;') !!}</td>
                                </tr>
                            </table>
                        </td>
                    </tr>
                    <tr><td><div class="caption">Date Requested</div>{!! $plain($form['date_requested'], $sideWidth) !!}<div style="height: 3pt;"></div></td></tr>
                    <tr><td><div class="caption">Requested and Reviewed By</div>{!! $plain($form['requested_by'], $sideWidth) !!}<div style="height: 3pt;"></div></td></tr>
                    <tr><td><div class="caption">Priority</div>{!! $plain($form['priority'], $sideWidth) !!}<div style="height: 3pt;"></div></td></tr>
                    <tr><td><div class="caption">Work Type Code</div>{!! $plain($form['work_type'], $sideWidth) !!}<div style="height: 3pt;"></div></td></tr>
                    <tr class="gap"><td></td></tr>
                    <tr><td style="border-bottom: 0;"><div class="caption" style="font-weight: bold; font-size: 8pt;">Name of Worker</div></td></tr>
                    @for ($w = 0; $w < max(5, count($workers)); $w++)
                        @php $nameLines = $wrap($workers[$w] ?? null, $sideWidth - 2 * $pad - 12); @endphp
                        <tr>
                            <td style="border-top: 0; {{ $w < max(5, count($workers)) - 1 ? 'border-bottom: 0.4pt solid #000;' : '' }} padding: 3pt 0;">
                                <div class="plain" style="height: 11pt;"><span style="display: inline-block; width: 12pt; font-size: 9pt;">{{ $w + 1 }}</span>{{ $nameLines[0] ?? '' }}&nbsp;</div>
                                @foreach (array_slice($nameLines, 1) as $more)
                                    <div class="plain" style="padding-left: {{ $pad + 12 }}pt;">{{ $more }}</div>
                                @endforeach
                            </td>
                        </tr>
                    @endfor
                </table>

                <div style="height: 6pt;"></div>

                <table class="ref">
                    <tr><th>WORK ORDER NO.</th><th>PRIORITY</th></tr>
                    @foreach ($priorityCodes as [$left, $right])
                        <tr><td>{!! $left !!}</td><td>{{ $right }}</td></tr>
                    @endforeach
                </table>

                <table class="ref">
                    <tr><th colspan="2">CRITICAL TYPES</th></tr>
                    <tr><td class="center" style="width: 14pt;">A1</td><td>Equipment failure will cause a catastrophe and critical production equipment for which there is few back-ups (at least 2) or substitute whose downtime may result in loss of sales.</td></tr>
                    <tr><td class="center">A2</td><td>Equipment failure will cause a catastrophe.</td></tr>
                </table>

                <table class="ref">
                    <tr><th colspan="4">WORK TYPE CODES</th></tr>
                    <tr><th colspan="4">Repairs &amp; Maintenance</th></tr>
                    <tr><td class="center" style="width: 10pt;">1</td><td>Mechanical</td><td class="center" style="width: 10pt;">3</td><td>Welding <i>(HOT WORK PERMIT NEEDED)</i></td></tr>
                    <tr><td class="center">2</td><td>Electrical</td><td></td><td></td></tr>
                    <tr><th colspan="4">Preventive Maintenance</th></tr>
                    <tr><td class="center">4</td><td>Battery</td><td class="center">7</td><td>Tire</td></tr>
                    <tr><td class="center">5</td><td>Lubrication</td><td class="center">8</td><td>Washing</td></tr>
                    <tr><td class="center">6</td><td>Painting</td><td class="center">9</td><td>Others</td></tr>
                </table>

                <table class="ref">
                    <tr><th colspan="2">FAILURE CODES AND DESCRIPTION</th></tr>
                    @foreach ($failureCodes as $code => $description)
                        <tr><td style="width: 26pt;">{{ $code }}</td><td>{{ $description }}&nbsp;</td></tr>
                    @endforeach
                </table>
            </td>
        </tr>
    </table>

    {{-- ============ Back of the form: the rest of the solution, and room to write ============ --}}
    <div class="back">
        <div style="font-size: 9pt; margin-bottom: 4pt;">Work Order No. {{ $workOrder->wo_no }}</div>
        <div class="back-box">
            <div class="label" style="padding-bottom: 2pt;">Solusyon (karugtong):</div>
            {!! $ruledLines($solutionBack, $backLines) !!}
        </div>
    </div>
</body>

</html>
