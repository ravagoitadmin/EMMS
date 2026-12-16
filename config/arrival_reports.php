<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Extra recipients of the new arrival report email
    |--------------------------------------------------------------------------
    |
    | Shared mailboxes that get the "new arrival report" email besides the maintenance managers, comma-separated.
    | An address needs no account to get it, and one that also has an account still gets a single copy.
    | maintenance@ is the shared address of the Electrical and Mechanical departments.
    |
    */

    'emails' => env('ARRIVAL_REPORT_EMAILS', 'maintenance@ravago.com.ph'),

];
