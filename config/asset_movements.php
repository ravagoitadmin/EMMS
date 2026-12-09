<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Yards where a returning unit becomes Available by itself
    |--------------------------------------------------------------------------
    |
    | When a deployed unit times in at one of these locations (a scan or a hand-typed time in), it is marked
    | Available at that yard. The defaults are the two Valenzuela locations the scanners report. Any other yard
    | stays a manual change.
    |
    | Comma-separated location ids in AVAILABLE_YARD_IDS.
    |
    */

    'available_yard_ids' => array_values(array_filter(array_map(
        'intval',
        explode(',', (string) env('AVAILABLE_YARD_IDS', '1,12')),
    ))),

];
