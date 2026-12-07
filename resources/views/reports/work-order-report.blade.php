@php
    // The paper form, redrawn. Every x and y below is a pixel of the 300 dpi Letter-size original (2550 x 3300).
    $pt = fn (float $pixels): string => round($pixels * 0.24, 2).'pt';

    $rect = fn (float $x, float $y, float $width, float $height, string $color = '#000') => '<div style="position:absolute;left:'.$pt($x).';top:'.$pt($y).';width:'.$pt($width).';height:'.$pt($height).';background:'.$color.'"></div>';
    $across = fn (float $x1, float $x2, float $y, float $weight = 3) => $rect($x1, $y - $weight / 2, $x2 - $x1, $weight);
    $down = fn (float $x, float $y1, float $y2, float $weight = 3) => $rect($x - $weight / 2, $y1, $weight, $y2 - $y1);
    $box = fn (float $x, float $y, float $size = 62) => $across($x, $x + $size, $y, 5).$across($x, $x + $size, $y + $size, 5).$down($x, $y, $y + $size, 5).$down($x + $size, $y, $y + $size, 5);

    // Text centred on the height $y, starting at $x, or centred in $width when one is given.
    $text = function (float $x, float $y, float $size, string $content, string $style = '', ?float $width = null) use ($pt): string {
        $position = 'position:absolute;white-space:nowrap;left:'.$pt($x).';top:'.round($y * 0.24 - $size * 0.56, 2).'pt;font-size:'.$size.'pt;line-height:'.$size.'pt;';

        return '<div style="'.$position.($width === null ? '' : 'width:'.$pt($width).';text-align:center;').$style.'">'.e($content).'</div>';
    };

    $bold = 'font-weight:bold;';
    $italic = 'font-style:italic;';
    $hint = 'font-family:Times;font-weight:bold;font-style:italic;';

    // Written-in values: one wrapped line of text on each ruled line of a box.
    // A list starts each of its entries on a new line.
    $write = function (string|array|null $value, array $slots) use ($fit, $text): string {
        $lines = $fit($value, array_column($slots, 2));
        $html = '';

        foreach ($lines as $index => $line) {
            $html .= $text($slots[$index][0], $slots[$index][1], \App\Services\WorkOrders\WorkOrderPrintForm::FONT_SIZE, $line);
        }

        return $html;
    };
@endphp
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <title>Work Order - {{ $workOrder->wo_no }}</title>
    <style>
        @page {
            margin: 0;
        }

        body {
            margin: 0;
            font-family: Helvetica, Arial, sans-serif;
            color: #000;
        }
    </style>
</head>

<body>
    {{-- Heading --}}
    <img src="{{ $logo }}" style="position: absolute; left: {{ $pt(50) }}; top: {{ $pt(47) }}; width: {{ $pt(134) }}; height: {{ $pt(125) }};">
    {!! $text(190, 158, 6.4, 'RAVAGO EQUIPMENT RENTALS INC.') !!}
    {!! $text(967, 128, 19, 'Work Order', '', 400) !!}

    {{-- Work requested and time --}}
    @foreach ([176, 260, 354, 449, 544, 637] as $y)
        {!! $across(49, 1908, $y, 5) !!}
    @endforeach
    {!! $down(51, 176, 2721) !!}
    {!! $down(1905, 176, 2721) !!}
    {!! $down(156, 176, 640, 5) !!}
    {!! $down(1615, 176, 640, 5) !!}
    {!! $down(1710, 260, 640, 5) !!}
    {!! $down(1804, 260, 640, 5) !!}
    {!! $text(51, 202, 7.6, 'No.', '', 105) !!}
    {!! $text(156, 202, 7.6, 'Work Requested:', '', 1459) !!}
    {!! $text(156, 245, 6, 'Ano ang nilapit na problema ng driver/operator/checker?', $hint, 1459) !!}
    {!! $text(1615, 202, 7.6, 'TIME', '', 290) !!}
    {!! $text(1615, 242, 6.4, 'Begin End Total', '', 290) !!}

    @foreach ($form['requested'] as $index => $request)
        @php($top = [260, 354, 449, 544][$index])
        {!! $text(51, $top + 47, 8, (string) ($index + 1), '', 105) !!}
        {!! $write($request, [[175, $top + 28, 1420], [175, $top + 66, 1420]]) !!}
    @endforeach

    {{-- Problem, solution, cause, parts and remarks --}}
    @foreach ([735, 825, 921, 1012, 1107, 1203, 1314, 1417, 1509, 1601, 1693, 1786, 1878, 2023, 2144, 2237, 2329, 2421, 2514, 2606] as $y)
        {!! $across(51, 1907, $y) !!}
    @endforeach

    {!! $text(75, 668, 7.6, 'Ano ang nakitang problema:') !!}
    {!! $text(72, 717, 6.2, '(Saang parte ng equipment? Paki detalye.)', $hint) !!}
    {!! $write($form['problem'], [[620, 668, 1270], [75, 780, 1810]]) !!}

    {!! $text(75, 848, 7.6, 'Solusyon:') !!}
    {!! $write($form['solution'], [[260, 873, 1630], [75, 966, 1810], [75, 1060, 1810], [75, 1155, 1810], [75, 1258, 1810], [75, 1366, 1810], [75, 1463, 1810], [75, 1555, 1810]]) !!}

    {!! $text(75, 1627, 7.6, 'Dahilan ng Sira:') !!}
    {!! $write($form['cause'], [[370, 1647, 1520], [75, 1740, 1810]]) !!}

    {!! $text(75, 1843, 7.6, 'May sira bang pyesa?') !!}
    {!! $box(444, 1825, 50) !!}
    {!! $text(514, 1843, 7.6, 'None') !!}
    {!! $box(698, 1825, 50) !!}
    {!! $text(790, 1843, 7.6, 'Yes:') !!}

    {!! $text(75, 1950, 7.6, 'Part Number/Pyesa na Pinalitan:') !!}
    {!! $text(75, 1990, 5.8, '(Pakilagay ang PN o details ng pyesa)', $italic) !!}

    {!! $text(75, 2170, 7.6, 'Remarks/Testing:') !!}
    {{-- Two lines of text on each ruled line, so more updates fit. --}}
    {!! $write($form['remarks'], [[390, 2190, 1500], [75, 2264, 1810], [75, 2303, 1810], [75, 2356, 1810], [75, 2395, 1810], [75, 2448, 1810], [75, 2487, 1810]]) !!}

    {!! $text(70, 2549, 8, 'Defective Parts:') !!}
    {!! $box(355, 2532, 50) !!}
    {!! $text(423, 2549, 8, 'None') !!}
    {!! $box(569, 2532, 50) !!}
    {!! $text(626, 2549, 8, 'Returned to: ___________') !!}

    {{-- Location, failure code and completion --}}
    @foreach ([2729, 2845, 2957] as $y)
        {!! $across(48, 1910, $y, 5) !!}
    @endforeach
    @foreach ([50, 996, 1908] as $x)
        {!! $down($x, 2729, 2960, 5) !!}
    @endforeach
    {!! $text(78, 2758, 7.4, 'Location') !!}
    {!! $write($form['location'], [[260, 2758, 715], [75, 2808, 900]]) !!}
    {!! $text(1058, 2758, 7.4, 'Failure Code') !!}
    {!! $text(1058, 2804, 7.4, '1.') !!}
    {!! $text(1283, 2804, 7.4, '2.') !!}
    {!! $text(1482, 2804, 7.4, '3.') !!}
    {!! $text(1700, 2804, 7.4, '4.') !!}
    {!! $text(78, 2872, 7.4, 'Completion Approval') !!}
    {!! $write($form['approved_by'], [[75, 2922, 900]]) !!}
    {!! $text(1058, 2872, 7.4, 'Date Completed') !!}
    {!! $write($form['date_completed'], [[1058, 2922, 830]]) !!}

    {!! $text(51, 3006, 5.5, '*Ang pumirma ng COMPLETION APPROVAL ang magiging responsable kung may kulang o maling detalye na nilagay ang nagsulat ng WORK ORDER na ito.', $hint) !!}

    {{-- Copy control --}}
    {!! $box(68, 3130) !!}
    {!! $text(145, 3153, 8, 'Controlled Copy') !!}
    {!! $box(448, 3123) !!}
    {!! $text(450, 3154, 18, 'X', 'color:#d40000;', 62) !!}
    {!! $text(533, 3153, 8, 'Uncontrolled Copy') !!}
    {!! $text(877, 3153, 8, 'Rev. 1  Doc ID. MINT-WO-NCrn   July 26,2022') !!}

    {{-- Side panel: work order details --}}
    @foreach ([177, 283, 386, 490, 594, 696, 802] as $y)
        {!! $across(1924, 2509, $y) !!}
    @endforeach
    {!! $down(1925, 177, 803) !!}
    {!! $down(2508, 177, 803) !!}
    {!! $down(2263, 283, 388) !!}
    {!! $text(1947, 200, 7, 'Work Order No.') !!}
    {!! $text(1947, 250, 10, $workOrder->wo_no, $bold) !!}
    {!! $text(1947, 305, 7, 'Machine Description') !!}
    {!! $write($form['machine'], [[1940, 336, 315], [1940, 366, 315]]) !!}
    {!! $text(2288, 305, 7, 'Critical Type') !!}
    {!! $text(2288, 347, 7, 'A1') !!}
    {!! $box(2333, 332, 32) !!}
    {!! $text(2385, 347, 7, 'A2') !!}
    {!! $box(2429, 332, 32) !!}
    {!! $text(1947, 409, 7, 'Date Requested') !!}
    {!! $write($form['date_requested'], [[1947, 457, 550]]) !!}
    {!! $text(1947, 512, 7, 'Requested and Reviewed By') !!}
    @foreach ($form['requested_by'] as $index => $name)
        {!! $write($name, [[1947, [544, 574][$index], 550]]) !!}
    @endforeach
    {!! $text(1947, 616, 7, 'Priority') !!}
    {!! $write($form['priority'], [[1947, 662, 550]]) !!}
    {!! $text(1947, 719, 7, 'Work Type Code') !!}

    {{-- Side panel: workers (the form has room for five) --}}
    @foreach ([845, 951, 1054, 1158, 1262, 1366] as $y)
        {!! $across(1924, 2512, $y) !!}
    @endforeach
    {!! $down(1925, 845, 1368) !!}
    {!! $down(2511, 845, 1368) !!}
    {!! $text(1947, 869, 7, 'Name of Worker', $bold) !!}
    @foreach ([915, 1030, 1133, 1237, 1341] as $index => $y)
        {!! $text(1947, $y, 8.4, (string) ($index + 1)) !!}
        @php($name = $index === 4 && count($form['workers']) > 5 ? $form['workers'][4].' +'.(count($form['workers']) - 5).' more' : ($form['workers'][$index] ?? null))
        {!! $write($name, [[1995, $y, 505]]) !!}
    @endforeach

    {{-- Side panel: work order number and priority guide --}}
    @foreach ([1446, 1490, 1532, 1573, 1615] as $y)
        {!! $across(1923, 2515, $y, 5) !!}
    @endforeach
    {!! $across(1923, 2336, 1678, 5) !!}
    {!! $down(1925, 1446, 1681, 5) !!}
    {!! $down(2333, 1446, 1681, 5) !!}
    {!! $down(2513, 1446, 1678, 5) !!}
    {!! $text(1948, 1468, 5.2, 'WORK ORDER NO.', $bold) !!}
    {!! $text(2356, 1468, 5.2, 'PRIORITY', $bold) !!}
    @foreach (['10-Month (October)' => 'Emergency', '22- Year (2022)' => 'Urgent', '0001-Sequence no. (0001-0099)' => 'Normal'] as $number => $priority)
        {!! $text(1948, [1511, 1553, 1594][$loop->index], 5.4, $number) !!}
        {!! $text(2356, [1511, 1553, 1594][$loop->index], 5.4, $priority) !!}
    @endforeach
    {!! $text(1948, 1636, 5.4, 'Sample:') !!}
    {!! $text(2036, 1636, 5.4, '1022-0001', $bold) !!}
    {!! $text(2356, 1636, 5.4, 'Programmed') !!}

    {{-- Side panel: critical types --}}
    @foreach ([1754, 1795, 1950, 1996] as $y)
        {!! $across(1923, 2513, $y) !!}
    @endforeach
    {!! $down(1924, 1754, 1998) !!}
    {!! $down(2511, 1754, 1998) !!}
    {!! $down(1999, 1795, 1998) !!}
    {!! $text(1947, 1771, 5.4, 'CRITICAL TYPES', $bold) !!}
    {!! $text(1947, 1818, 5.4, 'A1') !!}
    @foreach (['Equipment failure will cause a catastrophe', 'and critical production equipment for which', 'there is few back-ups (at least 2) or', 'substitute whose downtime may result in', 'loss of sales.'] as $line)
        {!! $text(2018, 1818 + $loop->index * 29.5, 5.4, $line) !!}
    @endforeach
    {!! $text(1947, 1969, 5.4, 'A2') !!}
    {!! $text(2018, 1969, 5.4, 'Equipment failure will cause a catastrophe.') !!}

    {{-- Side panel: work type codes --}}
    @foreach ([2034, 2066, 2099, 2193, 2225, 2258, 2290, 2324] as $y)
        {!! $across(1927, 2516, $y) !!}
    @endforeach
    {!! $across(1927, 2231, 2131) !!}
    {!! $down(1928, 2034, 2325) !!}
    {!! $down(2514, 2034, 2325) !!}
    @foreach ([2070, 2232, 2307] as $x)
        {!! $down($x, 2099, 2193, 4) !!}
        {!! $down($x, 2225, 2325, 4) !!}
    @endforeach
    {!! $text(1950, 2051, 5.4, 'WORK TYPE CODES', $bold) !!}
    {!! $text(1950, 2084, 5.4, 'Repairs & Maintenance', $bold) !!}
    {!! $text(1927, 2117, 5.4, '1', '', 143) !!}
    {!! $text(2092, 2117, 5.4, 'Mechanical') !!}
    {!! $text(1927, 2149, 5.4, '2', '', 143) !!}
    {!! $text(2092, 2149, 5.4, 'Electrical') !!}
    {!! $text(2232, 2117, 5.4, '3', '', 75) !!}
    {!! $text(2325, 2117, 5.4, 'Welding (HOT', $italic) !!}
    {!! $text(2325, 2149, 5.4, 'WORK PERMIT', $italic) !!}
    {!! $text(2325, 2178, 5.4, 'NEEDED)', $italic) !!}
    {!! $text(1950, 2210, 5.4, 'Preventive Maintenance', $bold) !!}
    @foreach ([[4, 'Battery', 7, 'Tire'], [5, 'Lubrication', 8, 'Washing'], [6, 'Painting', 9, 'Others']] as [$code, $type, $secondCode, $secondType])
        @php($y = [2243, 2275, 2308][$loop->index])
        {!! $text(1927, $y, 5.4, (string) $code, '', 143) !!}
        {!! $text(2092, $y, 5.4, $type) !!}
        {!! $text(2232, $y, 5.4, (string) $secondCode, '', 75) !!}
        {!! $text(2325, $y, 5.4, $secondType) !!}
    @endforeach

    {{-- Side panel: failure codes --}}
    @php($failureCodes = [
        'ARLK' => 'Air Leak', 'ALRM' => 'Alarm or Problem Indicator', 'BRNG' => 'Bearing Problem', 'CALB' => 'Calibration Problem',
        'DIRT' => 'Dirt or Foreign Matter Problem', 'ADJS' => 'Equipment Adjustment Required', 'XLUB' => 'Excessive Lubrication',
        'NOIS' => 'Excessive Noise', 'VIBR' => 'Excessive Vibration', 'LLUB' => 'Lack of Lubrication', 'WIRE' => 'Loose or Broken Connection or Wire',
        'ALIN' => 'Misalignment', 'NAIR' => 'No Air', 'NPWR' => 'No Power', 'OLLK' => 'Oil Leak', 'XHOT' => 'Overheating or Smoking',
        'BROK' => 'Part of Equipment is Physically Broken', 'SHRT' => 'Short Circuit', 'OTHERS' => '',
    ])
    @for ($row = 0; $row <= 20; $row++)
        {!! $across(1927, 2518, 2355 + $row * 32.65, 4) !!}
    @endfor
    @foreach ([1929, 2070, 2516] as $x)
        {!! $down($x, $x === 2070 ? 2388 : 2355, 3010, 4) !!}
    @endforeach
    {!! $text(1952, 2372, 5.4, 'FAILURE CODES AND DESCRIPTION', $bold) !!}
    @foreach ($failureCodes as $code => $description)
        @php($y = 2405 + $loop->index * 32.65)
        {!! $text(1929, $y, 5.4, $code, '', 141) !!}
        {!! $text(2092, $y, 5.4, $description) !!}
    @endforeach
</body>

</html>
