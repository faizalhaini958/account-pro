<?php

// G2-01: WhatsApp messages. {link} is replaced by a fresh customer link when the user sends.
// Keep keys in step with lang/ms/whatsapp.php. Per-tenant wording arrives with G2-02 (message_templates).
return [
    'invoice' => "Hi :customer, here is invoice :number from :company for :amount, due by :due_date.\n\nView & pay: {link}\n\nThank you.",
    'invoice_paid' => "Hi :customer, here is invoice :number from :company for your records. Payment received, thank you.\n\nView: {link}",
];
