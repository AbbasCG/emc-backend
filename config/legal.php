<?php

/*
|--------------------------------------------------------------------------
| Legal / privacy settings
|--------------------------------------------------------------------------
*/

return [
    /**
     * The version (a date) of the terms and the privacy policy that a person accepts when registering. Keep it equal to the
     * «آخر تحديث» date shown on /terms and /privacy; it is stored with the acceptance so we can show which text was accepted.
     */
    'documents_version' => env('LEGAL_DOCUMENTS_VERSION', '2026-12-02'),

    /**
     * Whoever registers confirms they are at least this old, or that a parent / guardian is registering for them
     * (the Dutch age of digital consent under the AVG is 16).
     */
    'minimum_age' => 16,

    /**
     * Financial records (orders, invoices, payments, bookkeeping transactions) are kept for this many years: the Dutch
     * administration obligation (AWR art. 52, BW 2:10). Erasing an account therefore anonymizes the person; it never deletes these rows.
     */
    'financial_retention_years' => 7,
];
