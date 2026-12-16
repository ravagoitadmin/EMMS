<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Extra recipients of the new arrival report email
    |--------------------------------------------------------------------------
    |
    | Shared mailboxes that get the "new arrival report" email besides the maintenance managers, comma-separated.
    | They only receive that email: they have no account, and the user forms refuse to create one for them.
    | maintenance@ is the shared address of the Electrical and Mechanical departments.
    |
    */

    'emails' => env('ARRIVAL_REPORT_EMAILS', 'maintenance@ravago.com.ph'),

];
