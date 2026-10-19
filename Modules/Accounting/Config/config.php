<?php

return [
    /*
    | When true, a journal posting failure aborts the operational
    | transaction — the whole sale/payment/expense rolls back and the caller
    | receives a 422. When false (default), operations flag-and-continue: the
    | failure is recorded in acc_posting_failures, surfaced on the integrity
    | screen and recoverable via repost, but never stops the register.
    */
    'required' => env('ACCOUNTING_REQUIRED', false),
];
