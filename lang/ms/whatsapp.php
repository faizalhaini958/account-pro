<?php

// G2-01: WhatsApp messages. {link} is replaced by a fresh customer link when the user sends.
// Keep keys in step with lang/en/whatsapp.php. Per-tenant wording arrives with G2-02 (message_templates).
return [
    'invoice' => "Salam :customer, ini invois :number daripada :company berjumlah :amount, perlu dibayar sebelum :due_date.\n\nLihat & bayar: {link}\n\nTerima kasih.",
    'invoice_paid' => "Salam :customer, ini invois :number daripada :company untuk rekod anda. Bayaran telah diterima, terima kasih.\n\nLihat: {link}",
];
