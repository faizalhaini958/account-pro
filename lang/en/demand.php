<?php

// G3-03: Letter of Demand (PDF, link page, email). ⚠ DG-10: wording to be reviewed by a Malaysian
// lawyer before release. No "without prejudice", no small-claims wording, interest only when the
// company enters its contractual rate. Keep keys in step with lang/ms/demand.php.
return [
    'title' => 'Letter of Demand',
    'reference' => 'Our ref',
    'date' => 'Date',
    'delivery_mode' => 'By Registered Post / Email',
    'salutation' => 'Dear Sir/Madam,',
    'subject' => 'DEMAND FOR PAYMENT OF DEBT OF RM :amount',
    'intro' => 'We refer to the above matter. According to our records, you owe :company the sum of RM :amount for goods and/or services supplied, under the following invoices, which are past their due date:',
    'invoice_no' => 'Invoice No.',
    'invoice_date' => 'Invoice Date',
    'due_date' => 'Due Date',
    'outstanding' => 'Outstanding (RM)',
    'total' => 'Total',
    'demand' => 'We therefore demand that you pay the sum of RM :amount within :days days of the date of this letter, that is, by :deadline at the latest.',
    'interest' => 'Interest at :rate% per annum is also chargeable on the outstanding amount from the due date until the date of full payment, under :basis.',
    'pay_to' => 'Payment can be made to:',
    'holder' => 'Account name',
    'bank' => 'Bank',
    'account_no' => 'Account no.',
    'pay_reference' => 'Please quote :number as the payment reference and send us proof of payment.',
    'no_payment_details' => 'Please contact us for payment details.',
    'legal' => 'Please note that if full payment is not received within that time, we are entitled to commence legal proceedings against you without further notice and to claim all related costs and expenses.',
    'already_paid' => 'If you have already paid, please disregard this letter and let us know, with proof of payment.',
    'closing' => 'Yours faithfully,',
    'on_behalf' => 'for and on behalf of :company',

    // Link page
    'amount_demanded' => 'Amount demanded',
    'pay_by' => 'Pay by',
    'download_pdf' => 'Download letter (PDF)',
    'switch_language' => 'Bahasa Melayu',
    'contact' => 'Questions? Contact :company',
    'status_settled' => 'Settled',
    'status_withdrawn' => 'Withdrawn',
    'letter_language_note' => 'This letter was issued in :language.',

    // Email
    'email_subject' => 'Letter of Demand :number from :company',
    'email_body' => "Dear Sir/Madam,\n\nPlease find attached Letter of Demand :number for the outstanding balance of :amount. Please make payment by :deadline at the latest.\n\nIf you have already paid, please disregard this email and send us proof of payment.\n\n:company",
    'view_letter' => 'View letter',
    'sent_by' => 'This email was sent by :company. Reply to this email to contact them.',
];
