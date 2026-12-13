<?php

// G2-02: default wording for messages to customers. A company can override each one on
// Settings → Message templates (message_templates table). Placeholders are listed in
// App\Services\Messaging\MessageTemplates::PLACEHOLDERS. Keep keys in step with lang/ms/templates.php.
return [
    'invoice_share' => [
        'email' => [
            'subject' => 'Invoice {invoice_number} from {company_name}',
            'body' => "Dear {customer_name},\n\nHere is invoice {invoice_number} for {amount_due}, due by {due_date}.\n\nThank you.\n{company_name}",
        ],
        'whatsapp' => [
            'body' => "Hi {customer_name}, here is invoice {invoice_number} from {company_name} for {amount_due}, due by {due_date}.\n\nView & pay: {link}\n\nThank you.",
        ],
    ],
    'invoice_paid' => [
        'email' => [
            'subject' => 'Invoice {invoice_number} from {company_name}',
            'body' => "Dear {customer_name},\n\nHere is invoice {invoice_number} for your records. Payment received, thank you.\n\n{company_name}",
        ],
        'whatsapp' => [
            'body' => "Hi {customer_name}, here is invoice {invoice_number} from {company_name} for your records. Payment received, thank you.\n\nView: {link}",
        ],
    ],
    'reminder_before_due' => [
        'email' => [
            'subject' => 'Reminder: invoice {invoice_number} is due on {due_date}',
            'body' => "Dear {customer_name},\n\nA friendly reminder that invoice {invoice_number} for {amount_due} is due on {due_date}.\n\nIf you have already paid, please ignore this message.\n\nThank you.\n{company_name}",
        ],
        'whatsapp' => [
            'body' => "Hi {customer_name}, a friendly reminder: invoice {invoice_number} from {company_name} for {amount_due} is due on {due_date}.\n\nView & pay: {link}\n\nIf you have already paid, please ignore this message. Thank you.",
        ],
    ],
    'reminder_due' => [
        'email' => [
            'subject' => 'Invoice {invoice_number} is due today',
            'body' => "Dear {customer_name},\n\nInvoice {invoice_number} for {amount_due} is due today ({due_date}).\n\nIf you have already paid, please ignore this message.\n\nThank you.\n{company_name}",
        ],
        'whatsapp' => [
            'body' => "Hi {customer_name}, invoice {invoice_number} from {company_name} for {amount_due} is due today ({due_date}).\n\nView & pay: {link}\n\nIf you have already paid, please ignore this message. Thank you.",
        ],
    ],
    'reminder_overdue' => [
        'email' => [
            'subject' => 'Payment reminder: invoice {invoice_number} is {days_overdue} days overdue',
            'body' => "Dear {customer_name},\n\nOur records show that invoice {invoice_number} for {amount_due}, due on {due_date}, is still unpaid ({days_overdue} days overdue).\n\nPlease arrange payment as soon as possible. If you have already paid, please ignore this message or reply with the payment details.\n\nThank you.\n{company_name}",
        ],
        'whatsapp' => [
            'body' => "Hi {customer_name}, invoice {invoice_number} from {company_name} for {amount_due} is now {days_overdue} days overdue (due {due_date}).\n\nView & pay: {link}\n\nIf you have already paid, please ignore this message. Thank you.",
        ],
    ],
];
