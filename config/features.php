<?php

return [
    // Real LHDN MyInvois submission. Keep false until a real API client exists (P1-04 / P3-12).
    'einvoice_submission' => (bool) env('FEATURE_EINVOICE_SUBMISSION', false),

    // P3-10: new sign-ups must verify their email before using the app. Set false to go back to
    // verifying them automatically at registration.
    'require_email_verification' => (bool) env('FEATURE_REQUIRE_EMAIL_VERIFICATION', true),
];
