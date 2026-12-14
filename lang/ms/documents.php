<?php

// G0-03: labels on documents sent to customers (invoice PDF, payment details, PDF footer).
// Keep keys in step with lang/en/documents.php (LangParityTest).
return [
    'invoice' => 'Invois',
    'invoice_no' => 'No. Invois',
    'date' => 'Tarikh',
    'due_date' => 'Tarikh Akhir Bayaran',
    'supplier' => 'Pembekal',
    'customer' => 'Pelanggan',
    'product_details' => 'Butiran',
    'price' => 'Harga',
    'qty' => 'Kuantiti',
    'tax' => 'Cukai',
    'subtotal' => 'Jumlah Kecil',
    'net_total' => 'Jumlah Bersih',
    'total' => 'Jumlah',
    'paid' => 'Telah Dibayar',
    'amount_due' => 'Jumlah Perlu Dibayar',
    'notes' => 'Catatan',
    'authorized_signatory' => 'Penandatangan Diberi Kuasa',
    'computer_generated' => 'Dokumen ini dijana oleh komputer.',
    'no_signature' => 'Tandatangan tidak diperlukan.',
    'lhdn_validated' => 'Disahkan LHDN',
    'payment_details' => 'Butiran Bayaran',
    'pay_to' => 'Sila buat bayaran kepada:',
    'bank' => 'Bank',
    'account' => 'No. Akaun',
    'generated_on' => 'Dijana pada :date',
    // G4-06: online payment and the company's bank QR
    'pay_online' => 'Bayar dalam talian',
    'pay_online_methods' => '(FPX, DuitNow, kad)',
    'payment_qr' => 'QR bayaran',
    'qr_scan' => 'Imbas dan masukkan RM :amount.',
    'qr_scan_ref' => 'Imbas dan masukkan RM :amount, rujukan :reference.',
    'einvoice_qr' => 'Pengesahan e-Invois (LHDN)',
];
