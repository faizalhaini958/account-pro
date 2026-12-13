<?php

// G0-05: invoice email. Keep keys in step with lang/en/mail.php.
return [
    'invoice_subject' => 'Invois :number daripada :company',
    'invoice_body' => "Salam :customer,\n\nBersama-sama ini dilampirkan invois :number berjumlah :amount, perlu dibayar sebelum :due_date.\n\nTerima kasih.\n:company",
    'invoice_number' => 'No. Invois',
    'invoice_date' => 'Tarikh',
    'due_date' => 'Tarikh Akhir Bayaran',
    'amount_due' => 'Jumlah Perlu Dibayar',
    'view_invoice' => 'Lihat Invois',
    'sent_by' => 'E-mel ini dihantar oleh :company. Balas e-mel ini untuk menghubungi mereka.',
    'no_due_date' => 'tarikh yang dipersetujui',
];
