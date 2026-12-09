<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Yards where a returning unit becomes Available by itself
    |--------------------------------------------------------------------------
    |
    | When a deployed equipment unit times in (a scan at the Valenzuela gate, or a time in typed by hand for any yard),
    | it is marked Available at the yard it came back to. Leave AVAILABLE_YARD_IDS empty for every yard (default), or
    | list location ids, comma-separated, to limit it to those yards.
    |
    */

    'available_yard_ids' => array_values(array_filter(array_map(
        'intval',
        explode(',', (string) env('AVAILABLE_YARD_IDS', '')),
    ))),

];
