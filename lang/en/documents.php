<?php

// G0-03: labels on documents sent to customers (invoice PDF, payment details, PDF footer).
// Keep keys in step with lang/ms/documents.php (LangParityTest).
return [
    'invoice' => 'Invoice',
    'invoice_no' => 'Invoice #',
    'date' => 'Date',
    'due_date' => 'Due Date',
    'supplier' => 'Supplier',
    'customer' => 'Customer',
    'product_details' => 'Product Details',
    'price' => 'Price',
    'qty' => 'Qty.',
    'tax' => 'Tax',
    'subtotal' => 'Subtotal',
    'net_total' => 'Net Total',
    'total' => 'Total',
    'paid' => 'Paid',
    'amount_due' => 'Amount Due',
    'notes' => 'Notes',
    'authorized_signatory' => 'Authorized Signatory',
    'computer_generated' => 'This is a computer-generated document.',
    'no_signature' => 'No signature is required.',
    'lhdn_validated' => 'LHDN Validated',
    'payment_details' => 'Payment Details',
    'pay_to' => 'Please make payment to:',
    'bank' => 'Bank',
    'account' => 'Account',
    'generated_on' => 'Generated on :date',
    // G4-06: online payment and the company's bank QR
    'pay_online' => 'Pay online',
    'pay_online_methods' => '(FPX, DuitNow, card)',
    'payment_qr' => 'Payment QR',
    'qr_scan' => 'Scan and enter RM :amount.',
    'qr_scan_ref' => 'Scan and enter RM :amount, reference :reference.',
    'einvoice_qr' => 'e-Invoice validation (LHDN)',
];
