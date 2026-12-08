#!/usr/bin/env python3
"""Fill SUSOA appendices 1A, 1B and 1C for Buku Kira."""

from __future__ import annotations

from pathlib import Path

from docx import Document
from docx.enum.text import WD_ALIGN_PARAGRAPH
from docx.shared import Pt


ROOT = Path(__file__).resolve().parents[1]
DOCS = ROOT / "docs/geran-susoa"
DATE = "19 Jun 2026"

PATENT_SOURCE = DOCS / "1A_LAMPIRAN 1 _ BORANG CARIAN PATEN.docx"
MARKETING_SOURCE = DOCS / "1B_LAMPIRAN_5_PELAN_PEMASARAN_SUSOA.docx"
RISK_SOURCE = DOCS / "1C_LAMPIRAN_6_PENGURUSAN_RISIKO_SUSOA.docx"

PATENT_OUTPUT = DOCS / "1A_LAMPIRAN 1 _ BORANG CARIAN PATEN - Buku Kira FILLED.docx"
MARKETING_OUTPUT = DOCS / "1B_LAMPIRAN_5_PELAN_PEMASARAN_SUSOA - Buku Kira FILLED.docx"
RISK_OUTPUT = DOCS / "1C_LAMPIRAN_6_PENGURUSAN_RISIKO_SUSOA - Buku Kira FILLED.docx"

TITLE = "Buku Kira: Platform Perakaunan Awan Mampu Milik untuk PKS Malaysia dan Pematuhan e-Invois LHDN"
LEADER = "FAIZAL HAINI BIN FADZIL"
INSTITUTION = "Universiti Teknologi MARA (UiTM), Cawangan Kelantan"
SUSO = "Digit360 Sdn Bhd"


def set_cell(cell, text: str, bold: bool = False, size: float = 8.5) -> None:
    cell.text = ""
    paragraph = cell.paragraphs[0]
    paragraph.alignment = WD_ALIGN_PARAGRAPH.LEFT
    run = paragraph.add_run(text)
    run.bold = bold
    run.font.name = "Arial"
    run.font.size = Pt(size)


def set_paragraph(paragraph, text: str, bold: bool = False, size: float = 9) -> None:
    paragraph.text = ""
    paragraph.alignment = WD_ALIGN_PARAGRAPH.JUSTIFY
    run = paragraph.add_run(text)
    run.bold = bold
    run.font.name = "Arial"
    run.font.size = Pt(size)


def fill_project_details(table, include_date: bool = False) -> None:
    values = [TITLE, LEADER, INSTITUTION, SUSO]
    if include_date:
        values.append(DATE)
    for row, value in zip(table.rows, values):
        set_cell(row.cells[1], value)


def fill_patent() -> None:
    doc = Document(PATENT_SOURCE)
    keywords = (
        "1. Perakaunan awan PKS (SME cloud accounting)\n"
        "2. Pematuhan e-Invois LHDN (LHDN e-Invoice compliance)\n"
        "3. Automasi simpan kira perniagaan (automated business bookkeeping)\n"
        "4. Perisian langganan tempatan (local subscription software)\n"
        "5. Analitik kewangan dan cukai (financial and tax analytics)"
    )
    lens_link = (
        "https://www.lens.org/lens/search/patent/list?q=%22cloud%20accounting%22%20OR%20"
        "%22automated%20bookkeeping%22%20OR%20%22electronic%20invoice%22"
    )
    table = doc.tables[0]
    set_cell(table.cell(0, 1), keywords, size=8)
    set_cell(
        table.cell(0, 4),
        "3 relevant patent families shortlisted and reviewed. This is not represented as the total Lens result count; capture the live total from Lens.org immediately before submission.",
        size=8,
    )
    set_cell(table.cell(1, 1), "Search date: 19 June 2026. Search used the five proposal keywords with English equivalents.", size=8)
    set_cell(table.cell(1, 3), lens_link, size=7.5)

    answers = {
        3: (
            "YES",
            "Indicative upward activity was observed from earlier cloud-accounting families to newer automated classification filings. Relevant examples reviewed: US10803533B2/US11393045B2 and US20250173782A1. A live Lens trend chart should be attached before submission.",
        ),
        4: (
            "NO",
            "The limited review does not show a clear downward trend. Digital accounting, transaction classification and e-Invoice-related filings remain active.",
        ),
        6: (
            "N/A",
            "Not applicable because Buku Kira is submitted under Information and Communication Technology (ICT).",
        ),
        7: (
            "N/A",
            "Not applicable to the Humanities, Arts and Social Sciences section. Relevant ministries are recorded in the main SUSOA application.",
        ),
        9: (
            "NO",
            "No confirmed patent applicant has agreed to collaborate. Potential technology/industry partners must be approached separately and supported by an LOI or MoU.",
        ),
        10: (
            "YES",
            "Potential competitors/prior applicants include Intuit Inc. and assignees of automated bookkeeping, transaction-classification and cloud-accounting patent families. Commercial competitors also include Bukku, SQL Account and Xero.",
        ),
        11: (
            "NO",
            "No reviewed family was found to claim the complete Buku Kira combination of Malaysian SME workflows, local SaaS packaging, multi-tenant accounting and MyInvois-oriented implementation. This is a preliminary landscape review, not a legal freedom-to-operate opinion.",
        ),
        12: (
            "NO",
            "No exact equivalent was identified in the limited family review for Thailand, Indonesia or Singapore. Country-family filtering must be rechecked in Lens.org before final submission.",
        ),
    }
    qtable = doc.tables[1]
    for row_idx, (answer, remarks) in answers.items():
        set_cell(qtable.cell(row_idx, 2), answer, bold=True)
        set_cell(qtable.cell(row_idx, 3), remarks, size=8)

    set_paragraph(
        doc.paragraphs[34],
        "Relevant families reviewed: US10803533B2 / US11393045B2 (automated bookkeeping and accounting services); US20250173782A1 (machine-learning transaction classification); and US20210103994A1 / US11361390B2 (invoice-derived cash-flow and payment scheduling). Prepared by: FAIZAL HAINI BIN FADZIL. Date: 19 June 2026.",
        size=8,
    )
    doc.save(PATENT_OUTPUT)


def fill_marketing() -> None:
    doc = Document(MARKETING_SOURCE)
    fill_project_details(doc.tables[1])
    set_cell(doc.tables[1].cell(4, 1), "Buku Kira")
    set_cell(doc.tables[1].cell(5, 1), "TRL 6 semasa; sasaran akhir TRL 9")

    set_paragraph(
        doc.paragraphs[8],
        "Buku Kira ialah platform perakaunan awan berbilang penyewa untuk PKS Malaysia. Produk menyatukan jualan, sebut harga, invois, resit, pembelian, carta akaun, jurnal, lejar, rekonsiliasi bank, inventori, aset tetap, laporan kewangan, rekod audit, langganan, bayaran digital dan aliran e-Invois. Kelebihan utamanya ialah reka bentuk berasaskan pelayar, kawalan peranan dan syarikat, harga berperingkat, sokongan tempatan, dokumentasi dwibahasa serta pengalaman penggunaan yang sesuai untuk pemilik perniagaan bukan akauntan.",
    )
    set_paragraph(
        doc.paragraphs[12],
        "Produk menyelesaikan masalah rekod manual, hamparan berasingan, data berulang, laporan lambat dan kesukaran menyediakan data transaksi untuk e-Invois. Berbanding penyelesaian matang yang lebih mahal atau kompleks, Buku Kira menawarkan laluan Free-to-Paid pada RM49 hingga RM249 sebulan, fungsi perakaunan dan operasi dalam satu platform, sokongan tempatan dan pengurusan berbilang syarikat. Perbezaan ini mesti dibuktikan melalui kadar penggunaan, penukaran berbayar, kepuasan pelanggan dan kos pemilikan sebenar semasa rintis.",
    )
    set_paragraph(
        doc.paragraphs[21],
        "Bukti semasa merangkumi prototaip web TRL 6 yang boleh dijalankan, seni bina berbilang penyewa, modul perakaunan/jualan/pembelian/inventori/aset, pelan langganan, pembayaran digital dan pusat e-Invois, serta tangkap layar dan kod terpilih dalam dokumen sokongan hak cipta. Sasaran SUSOA ialah 30 temu bual pelanggan, 30 organisasi rintis, produksi berbayar mulai bulan 7, sekurang-kurangnya 50 pelanggan berbayar dan 150 akaun aktif, uptime 99.5% selama tiga bulan dan kepuasan sekurang-kurangnya 80%. LOI pelanggan dan surat sokongan industri masih perlu diperoleh; prototaip dan data demonstrasi tidak dianggap sebagai bukti jualan sebenar.",
    )
    set_paragraph(
        doc.paragraphs[29],
        "Pasaran disokong oleh 1,086,386 PMKS Malaysia pada 2024, termasuk 761,897 perusahaan mikro dan 306,764 perusahaan kecil. Pelaksanaan e-Invois, pertumbuhan perisian awan, kerja jarak jauh dan keperluan data kewangan masa nyata meningkatkan permintaan. Peluang Buku Kira terletak pada pemilik bisnes yang memerlukan bimbingan tempatan, firma perakaunan kecil yang mengurus ramai pelanggan dan perniagaan yang mahukan pilihan lebih mampu milik. Sumber rasmi pasaran: SME Corp Malaysia/DOSM, profil PMKS 2015-2024, dikemas kini Ogos 2025.",
    )
    set_paragraph(
        doc.paragraphs[40],
        "Proses jualan bermula dengan kandungan pendidikan atau rujukan rakan, diikuti pendaftaran percubaan, demonstrasi 30-45 minit, onboarding data asas, penggunaan invois pertama dan susulan dalam 7 serta 30 hari. Akaun yang menunjukkan penggunaan berulang ditawarkan Basic, Professional atau Enterprise. Kitaran jualan sasaran ialah 7-30 hari bagi mikro/PKS dan 30-60 hari bagi firma perakaunan atau integrasi khusus. Pasukan menjejak lead, aktivasi, percubaan-ke-bayar, CAC, churn, hasil berulang dan penggunaan fungsi teras.",
    )

    swot = doc.tables[2]
    set_cell(swot.cell(1, 0), "• Harga mampu milik dan model freemium\n• Modul perakaunan, operasi dan e-Invois dalam satu platform\n• Multi-company, RBAC dan audit trail\n• Sokongan tempatan serta rekod pengkomersialan Digit360")
    set_cell(swot.cell(1, 1), "• Jenama baharu dan kepercayaan pasaran belum matang\n• Integrasi MyInvois produksi masih perlu dilayakkan\n• Kebergantungan kepada pembangun utama\n• Bukti LOI, SLA dan penggunaan berbayar masih terhad")
    set_cell(swot.cell(3, 0), "• 1.086 juta PMKS Malaysia\n• Pelaksanaan e-Invois dan digitalisasi rekod\n• Saluran firma perakaunan dan agensi usahawan\n• Upsell latihan, migrasi data dan sokongan premium")
    set_cell(swot.cell(3, 1), "• Persaingan Bukku, SQL Account, Xero dan penyedia lain\n• Perubahan spesifikasi MyInvois\n• Sensitiviti harga dan churn PMKS\n• Insiden keselamatan atau gangguan cloud menjejaskan kepercayaan")

    market = doc.tables[3]
    set_cell(market.cell(1, 0), "RM638.8 juta setahun\n1,086,386 PMKS × RM49 × 12 bulan\nSumber: SME Corp/DOSM 2024; andaian harga minimum berbayar Buku Kira.")
    set_cell(market.cell(1, 1), "RM107.8 juta setahun\n20% daripada 917,070 PMKS sektor perkhidmatan × RM49 × 12.\nSumber: SME Corp/DOSM; 20% ialah andaian pasaran boleh dicapai.")
    set_cell(market.cell(1, 2), "RM850,000 pada Tahun 3\n600 pelanggan aktif serta hasil latihan, migrasi dan sokongan.\nSumber: sasaran kewangan permohonan SUSOA.")

    segments = [
        ("Perusahaan mikro", "761,897 firma", "Harga rendah, invois mudah, rekod tunai dan panduan e-Invois", "1"),
        ("Perusahaan kecil", "306,764 firma", "Perakaunan penuh, multi-user, inventori, laporan dan kawalan akses", "1"),
        ("Firma perakaunan kecil/rakan saluran", "50 firma sasaran awal", "Urus banyak pelanggan, onboarding, eksport laporan dan sokongan", "2"),
    ]
    for row, values in zip(doc.tables[4].rows[1:], segments):
        for cell, value in zip(row.cells[1:], values):
            set_cell(cell, value)

    competitors = [
        ("Bukku", "Cloud accounting; Seed RM35, Grow RM65, Prime RM95, Elite RM135/bulan", "Produk tempatan matang, e-Invois, automasi dan sokongan", "Jenama kuat; tier fungsi dan kos meningkat mengikut keperluan", "Multi-company dan fungsi operasi pada harga Buku Kira RM49/RM99; onboarding tempatan"),
        ("SQL Account Cloud", "Essential RM79; Pro RM109/bulan", "Installed base besar, latihan, sokongan, e-Invois dan inventori", "Kos pengguna tambahan dan pilihan hybrid boleh lebih kompleks bagi mikro", "SaaS pelayar ringkas, freemium, harga masuk rendah dan pengalaman pemilik bisnes"),
        ("Xero", "Lite USD7; Starter USD29; Standard USD50; Premium USD75/bulan", "Jenama global, bank feeds, laporan dan ekosistem integrasi", "Harga USD, add-on dan konteks global boleh menambah kos/kerumitan", "Harga MYR, sokongan tempatan, fokus MyInvois dan aliran kerja PKS Malaysia"),
    ]
    for row, values in zip(doc.tables[5].rows[1:], competitors):
        for cell, value in zip(row.cells, values):
            set_cell(cell, value, size=7.8)

    pricing = [
        "Freemium dan langganan SaaS bulanan/tahunan; perkhidmatan tambahan untuk onboarding, latihan, migrasi dan integrasi.",
        "Free RM0; Basic RM49/bulan; Professional RM99/bulan; Enterprise RM249/bulan.",
        "Minimum 70% margin kasar langganan selepas kos cloud, sokongan dan fi pembayaran.",
        "Harga berada dalam julat tempatan tetapi memberi pilihan masuk percuma dan tier berbayar di bawah/sekitar pesaing utama. Nilai diuji melalui willingness-to-pay, conversion dan churn.",
    ]
    for row, value in zip(doc.tables[6].rows, pricing):
        set_cell(row.cells[1], value)

    distribution = [
        ("Laman web Buku Kira, percubaan dan demo langsung", "Langsung", "Malaysia", "1"),
        ("Rujukan firma perakaunan dan pelanggan Digit360", "Tidak langsung", "Malaysia; fokus Pantai Timur dahulu", "1"),
        ("RMC/TTO, agensi usahawan, webinar dan pameran", "Gabungan", "Malaysia", "2"),
    ]
    for row, values in zip(doc.tables[7].rows[1:], distribution):
        for cell, value in zip(row.cells[1:], values):
            set_cell(cell, value)

    promotions = [
        ("Kandungan pendidikan dan iklan digital", "Facebook, TikTok, LinkedIn, Google", "PMKS mikro/kecil", "RM24,000", "Bulan 1-12"),
        ("Webinar dan demonstrasi e-Invois", "Zoom/Google Meet/UiTM", "Pemilik bisnes dan akauntan", "RM6,000", "Bulanan"),
        ("Pameran dan demo day", "Program usahawan/industri", "PMKS dan agensi", "RM6,000", "Bulan 5-12"),
        ("Business matching dan program rujukan", "Firma perakaunan/Digit360", "Rakan saluran", "RM8,000", "Bulan 4-12"),
        ("Bahan pemasaran, penjenamaan dan perjalanan", "Digital/fizikal", "Lead dan pelanggan rintis", "RM16,000", "Bulan 1-12"),
    ]
    for row, values in zip(doc.tables[8].rows[1:], promotions):
        for cell, value in zip(row.cells[1:], values):
            set_cell(cell, value, size=8)

    budget_rows = [
        ("RM10,000", "RM14,000", "RM0", "RM24,000"),
        ("RM2,000", "RM4,000", "RM0", "RM6,000"),
        ("RM3,000", "RM3,000", "RM0", "RM6,000"),
        ("RM3,000", "RM5,000", "RM0", "RM8,000"),
        ("RM4,000", "RM2,000", "RM0", "RM6,000"),
        ("RM4,000", "RM6,000", "RM0", "RM10,000"),
        ("RM26,000", "RM34,000", "RM0", "RM60,000"),
    ]
    for row, values in zip(doc.tables[9].rows[1:], budget_rows):
        for cell, value in zip(row.cells[1:], values):
            set_cell(cell, value)

    projections = [
        ("150", "350", "600", "1,500"),
        ("RM180,000", "RM420,000", "RM850,000", "RM2,400,000"),
        ("RM150", "RM135", "RM120", "RM100"),
        ("RM1,200", "RM1,500", "RM1,800", "RM2,200"),
        ("Asas", "133%", "102%", "68% CAGR Tahun 3-5"),
    ]
    for row, values in zip(doc.tables[10].rows[1:], projections):
        for cell, value in zip(row.cells[1:], values):
            set_cell(cell, value)

    kpis = [
        ("Temu bual pelanggan", "30", "Bulan 1-2", "Rekod temu bual dan analisis masalah"),
        ("Organisasi rintis", "30", "Menjelang Bulan 6", "Akaun rintis, log penggunaan dan laporan validasi"),
        ("Pelanggan berbayar / akaun aktif", "≥50 / 150", "Bulan 12", "Rekod langganan, pembayaran dan aktiviti"),
        ("Kadar percubaan-ke-bayar", "≥20%", "Bulan 7-12", "Funnel pendaftaran, aktivasi dan pembayaran"),
        ("CAC dan kepuasan pelanggan", "CAC <RM150; kepuasan ≥80%", "Bulan 12", "Kos kempen, pelanggan baharu dan soal selidik"),
    ]
    for row, values in zip(doc.tables[11].rows[1:], kpis):
        for cell, value in zip(row.cells[1:], values):
            set_cell(cell, value)

    set_paragraph(
        doc.paragraphs[47],
        "Sumber disemak 19 Jun 2026: SME Corp Malaysia, Profile of MSMEs 2015-2024 (https://smecorp.gov.my/index.php/en/policies/2020-02-11-08-01-24/profile-and-importance-to-the-economy); Bukku pricing (https://bukku.my/splash-bm); SQL Account pricing (https://www.sql.com.my/pricing/); Xero Malaysia pricing (https://www.xero.com/my/pricing-plans/). Angka TAM/SAM ialah model bottom-up dan bukan laporan saiz pasaran pihak ketiga.",
        size=8,
    )
    set_cell(doc.tables[12].cell(0, 0), f"Disediakan oleh / Prepared by:\nNama / Name: {LEADER}\n(Ketua Projek / Pengasas SUSO)\nTarikh / Date: {DATE}")
    set_cell(doc.tables[12].cell(0, 1), "Disemak oleh / Reviewed by:\nNama / Name: UNTUK DIISI OLEH PENGARAH TTO/RMC\nTarikh / Date: ______________________")
    doc.save(MARKETING_OUTPUT)


def fill_risk() -> None:
    doc = Document(RISK_SOURCE)
    fill_project_details(doc.tables[1], include_date=True)
    set_paragraph(
        doc.paragraphs[7],
        "Profil keseluruhan ialah sederhana hingga tinggi kerana sasaran meningkat daripada TRL 6 kepada TRL 9 dalam 12 bulan. Risiko tertinggi ialah perubahan atau kegagalan integrasi MyInvois, kebergantungan kepada pembangun utama, keselamatan/data kewangan, penyelesaian IP/pelesenan serta penukaran pelanggan berbayar. Kawalan utama ialah gerbang TRL 7/8/9, ujian keselamatan dan prestasi, sandaran serta pemulihan, dokumentasi dan NAL, rintis 30 organisasi, pemantauan SLA, semakan funnel jualan dan tadbir urus RMC/TTO. Risiko disemak bulanan dan dilaporkan sekurang-kurangnya setiap suku tahun.",
    )

    risk_sets = [
        [
            ("T1", "Perubahan/kegagalan API MyInvois menyebabkan penghantaran atau status dokumen gagal.", "4", "5", "20", "Gunakan sandbox/pre-production, adapter berasingan, retry queue, log ralat, regression test dan pemantauan panduan LHDN.", "Faizal Haini / Jurutera"),
            ("T2", "Prestasi atau uptime merosot apabila akaun dan transaksi bertambah.", "3", "4", "12", "Load test, pemantauan APM, indeks pangkalan data, kapasiti autoscale dan sasaran uptime 99.5%.", "Faizal Haini"),
            ("T3", "Kehilangan data, pencerobohan atau akses silang penyewa.", "2", "5", "10", "RBAC, tenant isolation test, encryption, audit log, vulnerability scan, backup harian dan ujian restore.", "Faizal Haini / Mohamad Rahimi"),
        ],
        [
            ("P1", "Kadar percubaan-ke-bayar di bawah sasaran 20%.", "3", "4", "12", "Uji harga dan onboarding, temu bual churn, demo berfokus masalah, susulan hari 7/30 dan tawaran tier sesuai.", "Izzatil Husna"),
            ("P2", "Persaingan Bukku, SQL Account, Xero dan produk lain menekan harga.", "4", "3", "12", "Fokus multi-company, sokongan tempatan, segmen Pantai Timur, firma perakaunan dan kos pemilikan jelas.", "Izzatil Husna / Mohamad Rahimi"),
            ("P3", "Pengguna bukan akauntan sukar menggunakan fungsi teras dan berhenti awal.", "4", "3", "12", "Wizard onboarding, video ringkas, templat carta akaun, klinik pengguna dan pemantauan aktivasi invois pertama.", "Mohd Zafian"),
        ],
        [
            ("K1", "Pendapatan Tahun 1 tidak mencapai RM180,000.", "3", "4", "12", "Dashboard MRR, semakan bulanan, tingkatkan saluran firma perakaunan, latihan/migrasi berbayar dan kawal churn.", "Mohamad Sayuti"),
            ("K2", "CAC melebihi RM150 dan kempen tidak menghasilkan pelanggan berkualiti.", "3", "3", "9", "Jejak CAC mengikut saluran, hentikan kempen lemah, perkuat referral, webinar dan kandungan organik.", "Izzatil Husna / Mohamad Sayuti"),
            ("K3", "Kelewatan tranche menjejaskan cloud, jurutera atau aktiviti rintis.", "2", "4", "8", "Ramalan tunai 90 hari, komitmen kos berfasa, buffer operasi dan kelulusan awal perolehan institusi.", "Mohamad Rahimi / Mohamad Sayuti"),
        ],
        [
            ("U1", "Spesifikasi, polisi atau jadual e-Invois berubah.", "3", "4", "12", "Pantau portal rasmi LHDN, konfigurasi boleh ubah, versioned adapter dan regression test setiap kemas kini.", "Faizal Haini"),
            ("U2", "Ketidakpatuhan PDPA, keselamatan atau pengendalian data kewangan.", "2", "5", "10", "Privacy notice, data minimisation, akses berperanan, log audit, retention policy dan semakan keselamatan berkala.", "Mohamad Rahimi / Faizal Haini"),
            ("U3", "Pendaftaran, pemilikan atau lesen IP UiTM kepada SUSO belum dimuktamadkan.", "3", "4", "12", "Libatkan RMC/TTO bulan 1, sahkan pemilik, daftar hak cipta/cap dagangan dan sediakan perjanjian lesen/royalti.", "Mohamad Rahimi / RMC-TTO"),
        ],
        [
            ("O1", "Kebergantungan tinggi kepada pembangun utama melambatkan projek.", "3", "5", "15", "Dokumentasi, code review, repositori terkawal, runbook, pemindahan ilmu dan NAL/backup teknikal.", "Mohamad Rahimi"),
            ("O2", "Skop TRL 9 melebihi kapasiti tempoh 12 bulan.", "3", "4", "12", "Gerbang bulanan, kawalan skop, utamakan fungsi teras, freeze perubahan bukan kritikal dan eskalasi awal.", "Faizal Haini / Mohamad Rahimi"),
            ("O3", "PKS/firma perakaunan rintis tidak aktif atau menarik diri.", "3", "4", "12", "Ambil pipeline 45 calon untuk 30 rintis, tetapkan komitmen, onboarding berjadual dan gantian dalam 14 hari.", "Izzatil Husna / Mohd Zafian"),
        ],
        [
            ("L1", "Perubahan dasar kerajaan mengurangkan urgensi pasaran.", "3", "3", "9", "Kekalkan nilai produk pada simpan kira, tunai, laporan dan operasi; jangan bergantung pada e-Invois sahaja.", "Mohamad Rahimi"),
            ("L2", "Gangguan vendor cloud, pembayaran atau e-mel menjejaskan operasi.", "2", "4", "8", "Status monitoring, retry, export data, backup vendor-independent dan pelan pertukaran penyedia.", "Faizal Haini"),
            ("L3", "Kelembapan ekonomi meningkatkan sensitiviti harga dan tunggakan.", "3", "3", "9", "Pelan Free/Basic, bil tahunan diskaun, kawalan kredit, fokus segmen tahan lasak dan kos sokongan terkawal.", "Mohamad Sayuti / Izzatil Husna"),
        ],
    ]
    for table_idx, risks in zip(range(3, 9), risk_sets):
        table = doc.tables[table_idx]
        for row, values in zip(table.rows[1:], risks):
            for cell, value in zip(row.cells, values):
                set_cell(cell, value, size=7.5)

    contingencies = [
        ("1", "MyInvois/API tidak stabil", "Aktifkan queue dan retry, simpan payload, sediakan eksport/manual fallback, maklum pelanggan dan jalankan semula selepas pulih.", "Kegagalan >4 jam atau kadar berjaya <95%."),
        ("2", "Insiden keselamatan atau kehilangan data", "Asingkan sistem, sekat credential, aktifkan incident response, pulihkan backup, nilai impak dan maklum pihak berkaitan mengikut keperluan.", "Pengesanan akses tidak sah, kebocoran atau penemuan kritikal."),
        ("3", "Adopsi/hasil di bawah sasaran", "Fokus segmen paling aktif, ubah onboarding/harga, tambah saluran firma perakaunan dan hentikan kempen CAC tinggi.", "Conversion <20% atau pelanggan berbayar <25 pada Bulan 9."),
        ("4", "Ketua teknikal tidak tersedia atau tranche lewat", "NAL mengambil alih, aktifkan dokumentasi/runbook, beku skop tidak kritikal dan gunakan jadual kos minimum sementara.", "Tidak tersedia >14 hari atau dana lewat >30 hari."),
    ]
    for row, values in zip(doc.tables[9].rows[1:], contingencies):
        for cell, value in zip(row.cells, values):
            set_cell(cell, value, size=7.8)

    monitoring = [
        ("Semakan Daftar Risiko", "Bulanan dan apabila insiden berlaku", "Ketua Projek dan semua pemilik risiko", "Jawatankuasa Projek"),
        ("Mesyuarat Jawatankuasa Risiko", "Setiap suku tahun", "Ketua Projek, NAL, kewangan dan pemasaran", "RMC/TTO"),
        ("Laporan Risiko kepada JPT", "Mengikut jadual pemantauan/tranche", "Ketua Projek dan RMC/TTO", "JPT"),
        ("Audit Risiko Bersama Agensi Pelaburan", "Suku tahunan selepas agensi dilantik", "RMC/TTO, SUSO dan agensi", "Jawatankuasa Projek/JPT"),
    ]
    for row, values in zip(doc.tables[10].rows[1:], monitoring):
        for cell, value in zip(row.cells, values):
            set_cell(cell, value)

    set_cell(doc.tables[11].cell(0, 0), f"Disediakan oleh / Prepared by:\nNama / Name: {LEADER}\n(Ketua Projek / Pengasas SUSO)\nTarikh / Date: {DATE}")
    set_cell(doc.tables[11].cell(0, 1), "Disemak oleh / Reviewed by:\nNama / Name: UNTUK DIISI OLEH PENGARAH TTO/RMC\nTarikh / Date: ______________________")
    doc.save(RISK_OUTPUT)


def main() -> None:
    fill_patent()
    fill_marketing()
    fill_risk()
    print(PATENT_OUTPUT)
    print(MARKETING_OUTPUT)
    print(RISK_OUTPUT)


if __name__ == "__main__":
    main()
