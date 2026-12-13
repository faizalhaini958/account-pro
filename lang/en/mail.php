<?php

// G0-05: invoice email. Keep keys in step with lang/ms/mail.php.
return [
    'invoice_subject' => 'Invoice :number from :company',
    'invoice_body' => "Dear :customer,\n\nPlease find attached invoice :number for :amount, due by :due_date.\n\nThank you.\n:company",
    'invoice_number' => 'Invoice no.',
    'invoice_date' => 'Date',
    'due_date' => 'Due date',
    'amount_due' => 'Amount due',
    'view_invoice' => 'View invoice',
    'sent_by' => 'This email was sent by :company. Reply to this email to contact them.',
    'no_due_date' => 'the agreed date',
];
