<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Default school code
    |--------------------------------------------------------------------------
    |
    | Used to build both family codes and student IDs when the teacher
    | does not override the prefix in the import form.
    |
    */

    'school_name' => env('PIBG_SCHOOL_NAME', 'Sekolah'),
    'school_code' => env('PIBG_SCHOOL_CODE', 'SCH'),
    'billing_year' => (int) env('PIBG_BILLING_YEAR', date('Y')),
    'annual_rate' => (float) env('PIBG_ANNUAL_RATE', 100),
    'announcements' => [],
];
