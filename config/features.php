<?php

return [
    // Real LHDN MyInvois submission. Keep false until a real API client exists (P1-04 / P3-12).
    'einvoice_submission' => (bool) env('FEATURE_EINVOICE_SUBMISSION', false),

    // P3-10: new sign-ups must verify their email before using the app. Set false to go back to
    // verifying them automatically at registration.
    // G4: "Pay now" through each company's own CHIP account (DG-1). Off until the sandbox run and
    // pilot (G4-07) are done.
    'online_payments' => (bool) env('FEATURE_ONLINE_PAYMENTS', false),

    'require_email_verification' => (bool) env('FEATURE_REQUIRE_EMAIL_VERIFICATION', true),
];
