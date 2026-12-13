<?php

// G2-02: default wording for messages to customers. A company can override each one on
// Settings → Message templates (message_templates table). Placeholders are listed in
// App\Services\Messaging\MessageTemplates::PLACEHOLDERS. Keep keys in step with lang/en/templates.php.
return [
    'invoice_share' => [
        'email' => [
            'subject' => 'Invois {invoice_number} daripada {company_name}',
            'body' => "Salam {customer_name},\n\nBerikut ialah invois {invoice_number} berjumlah {amount_due}, perlu dibayar sebelum {due_date}.\n\nTerima kasih.\n{company_name}",
        ],
        'whatsapp' => [
            'body' => "Salam {customer_name}, ini invois {invoice_number} daripada {company_name} berjumlah {amount_due}, perlu dibayar sebelum {due_date}.\n\nLihat & bayar: {link}\n\nTerima kasih.",
        ],
    ],
    'invoice_paid' => [
        'email' => [
            'subject' => 'Invois {invoice_number} daripada {company_name}',
            'body' => "Salam {customer_name},\n\nBerikut ialah invois {invoice_number} untuk rekod anda. Bayaran telah diterima, terima kasih.\n\n{company_name}",
        ],
        'whatsapp' => [
            'body' => "Salam {customer_name}, ini invois {invoice_number} daripada {company_name} untuk rekod anda. Bayaran telah diterima, terima kasih.\n\nLihat: {link}",
        ],
    ],
    'reminder_before_due' => [
        'email' => [
            'subject' => 'Peringatan: invois {invoice_number} perlu dibayar pada {due_date}',
            'body' => "Salam {customer_name},\n\nIni peringatan mesra bahawa invois {invoice_number} berjumlah {amount_due} perlu dibayar pada {due_date}.\n\nJika anda telah membuat bayaran, sila abaikan mesej ini.\n\nTerima kasih.\n{company_name}",
        ],
        'whatsapp' => [
            'body' => "Salam {customer_name}, peringatan mesra: invois {invoice_number} daripada {company_name} berjumlah {amount_due} perlu dibayar pada {due_date}.\n\nLihat & bayar: {link}\n\nJika sudah dibayar, sila abaikan mesej ini. Terima kasih.",
        ],
    ],
    'reminder_due' => [
        'email' => [
            'subject' => 'Invois {invoice_number} perlu dibayar hari ini',
            'body' => "Salam {customer_name},\n\nInvois {invoice_number} berjumlah {amount_due} perlu dibayar hari ini ({due_date}).\n\nJika anda telah membuat bayaran, sila abaikan mesej ini.\n\nTerima kasih.\n{company_name}",
        ],
        'whatsapp' => [
            'body' => "Salam {customer_name}, invois {invoice_number} daripada {company_name} berjumlah {amount_due} perlu dibayar hari ini ({due_date}).\n\nLihat & bayar: {link}\n\nJika sudah dibayar, sila abaikan mesej ini. Terima kasih.",
        ],
    ],
    'reminder_overdue' => [
        'email' => [
            'subject' => 'Peringatan bayaran: invois {invoice_number} tertunggak {days_overdue} hari',
            'body' => "Salam {customer_name},\n\nRekod kami menunjukkan invois {invoice_number} berjumlah {amount_due}, yang perlu dibayar pada {due_date}, masih belum dijelaskan ({days_overdue} hari tertunggak).\n\nSila buat bayaran secepat mungkin. Jika anda telah membuat bayaran, sila abaikan mesej ini atau balas dengan butiran bayaran.\n\nTerima kasih.\n{company_name}",
        ],
        'whatsapp' => [
            'body' => "Salam {customer_name}, invois {invoice_number} daripada {company_name} berjumlah {amount_due} telah tertunggak {days_overdue} hari (tarikh akhir {due_date}).\n\nLihat & bayar: {link}\n\nJika sudah dibayar, sila abaikan mesej ini. Terima kasih.",
        ],
    ],
];
