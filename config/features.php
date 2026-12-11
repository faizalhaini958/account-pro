<?php

return [
    // Real LHDN MyInvois submission. Keep false until a real API client exists (P1-04 / P3-12).
    'einvoice_submission' => (bool) env('FEATURE_EINVOICE_SUBMISSION', false),
];
