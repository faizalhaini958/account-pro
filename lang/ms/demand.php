<?php

// G3-03: Surat Tuntutan (PDF, halaman pautan, e-mel). ⚠ DG-10: wording to be reviewed by a Malaysian
// lawyer before release. No "without prejudice", no small-claims wording, interest only when the
// company enters its contractual rate. Keep keys in step with lang/en/demand.php.
return [
    'title' => 'Surat Tuntutan',
    'reference' => 'Rujukan',
    'date' => 'Tarikh',
    'delivery_mode' => 'Pos Berdaftar / E-mel',
    'salutation' => 'Tuan/Puan,',
    'subject' => 'TUNTUTAN BAYARAN HUTANG SEBANYAK RM :amount',
    'intro' => 'Kami merujuk kepada perkara di atas. Mengikut rekod kami, tuan/puan berhutang kepada :company sebanyak RM :amount bagi barangan dan/atau perkhidmatan yang telah dibekalkan, menurut invois berikut yang telah melepasi tarikh akhir bayaran:',
    'invoice_no' => 'No. Invois',
    'invoice_date' => 'Tarikh Invois',
    'due_date' => 'Tarikh Akhir Bayaran',
    'outstanding' => 'Baki Tertunggak (RM)',
    'total' => 'Jumlah',
    'demand' => 'Oleh itu, kami menuntut tuan/puan menjelaskan jumlah RM :amount dalam tempoh :days hari dari tarikh surat ini, iaitu selewat-lewatnya pada :deadline.',
    'interest' => 'Faedah pada kadar :rate% setahun turut dikenakan ke atas jumlah tertunggak dari tarikh akhir bayaran sehingga tarikh bayaran penuh, menurut :basis.',
    'pay_to' => 'Bayaran boleh dibuat kepada:',
    'holder' => 'Nama akaun',
    'bank' => 'Bank',
    'account_no' => 'No. akaun',
    'pay_reference' => 'Sila nyatakan :number sebagai rujukan bayaran dan kemukakan bukti bayaran kepada kami.',
    'no_payment_details' => 'Sila hubungi kami untuk butiran bayaran.',
    'legal' => 'Sila ambil perhatian bahawa sekiranya bayaran penuh tidak diterima dalam tempoh tersebut, kami berhak memulakan prosiding undang-undang terhadap tuan/puan tanpa sebarang notis lanjut dan menuntut segala kos dan perbelanjaan yang berkaitan.',
    'already_paid' => 'Sekiranya bayaran telah dibuat, sila abaikan surat ini dan maklumkan kepada kami bersama bukti bayaran.',
    'closing' => 'Yang benar,',
    'on_behalf' => 'bagi pihak :company',

    // Halaman pautan
    'amount_demanded' => 'Jumlah dituntut',
    'pay_by' => 'Bayar sebelum',
    'download_pdf' => 'Muat turun surat (PDF)',
    'switch_language' => 'English',
    'contact' => 'Ada pertanyaan? Hubungi :company',
    'status_settled' => 'Telah dijelaskan',
    'status_withdrawn' => 'Ditarik balik',
    'letter_language_note' => 'Surat ini dikeluarkan dalam :language.',

    // E-mel
    'email_subject' => 'Surat Tuntutan :number daripada :company',
    'email_body' => "Tuan/Puan,\n\nBersama-sama ini dilampirkan Surat Tuntutan :number berkenaan baki tertunggak sebanyak :amount. Sila jelaskan bayaran selewat-lewatnya pada :deadline.\n\nSekiranya bayaran telah dibuat, sila abaikan e-mel ini dan kemukakan bukti bayaran kepada kami.\n\n:company",
    'view_letter' => 'Lihat Surat',
    'sent_by' => 'E-mel ini dihantar oleh :company. Balas e-mel ini untuk menghubungi mereka.',
];
