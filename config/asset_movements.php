<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Yards where a returning unit goes to Trip In by itself
    |--------------------------------------------------------------------------
    |
    | When a deployed equipment unit times in (a scan at the Valenzuela gate, or a time in typed by hand for any yard),
    | it is marked Trip In at the yard it came back to, until the asset team verifies it (Available) or rejects it. Leave
    | AVAILABLE_YARD_IDS empty for every yard (default), or list location ids, comma-separated, to limit it to those yards.
    |
    */

    'available_yard_ids' => array_values(array_filter(array_map(
        'intval',
        explode(',', (string) env('AVAILABLE_YARD_IDS', '')),
    ))),

];
