#!/usr/bin/env python3
"""Create a TRL 9-aligned SUSOA application from the current final DOCX."""

from __future__ import annotations

import io
import os
import tempfile
import textwrap
import zipfile
from pathlib import Path

from PIL import Image, ImageDraw, ImageFont
from docx import Document
from docx.enum.table import WD_CELL_VERTICAL_ALIGNMENT
from docx.enum.text import WD_ALIGN_PARAGRAPH
from docx.oxml import OxmlElement
from docx.oxml.ns import qn
from docx.shared import Inches, Pt, RGBColor


ROOT = Path(__file__).resolve().parents[1]
SOURCE = ROOT / "docs/geran-susoa/1. BORANG_PERMOHONAN SUSOA 2026 - Buku Kira final.docx"
COPYRIGHT = ROOT / "docs/geran-susoa/copyright-purpose.docx"
OUTPUT = ROOT / "docs/geran-susoa/1. BORANG_PERMOHONAN SUSOA 2026 - Buku Kira TRL9.docx"

FONT_REGULAR = "/System/Library/Fonts/Supplemental/Arial.ttf"
FONT_BOLD = "/System/Library/Fonts/Supplemental/Arial Bold.ttf"


def font(size: int, bold: bool = False) -> ImageFont.FreeTypeFont:
    return ImageFont.truetype(FONT_BOLD if bold else FONT_REGULAR, size)


def fit_text(draw: ImageDraw.ImageDraw, text: str, width: int, size: int, bold: bool = False) -> list[str]:
    words = text.split()
    lines: list[str] = []
    current = ""
    f = font(size, bold)
    for word in words:
        trial = f"{current} {word}".strip()
        if draw.textbbox((0, 0), trial, font=f)[2] <= width:
            current = trial
        else:
            if current:
                lines.append(current)
            current = word
    if current:
        lines.append(current)
    return lines


def centered_multiline(draw: ImageDraw.ImageDraw, box: tuple[int, int, int, int], text: str, size: int, bold: bool = False, fill: str = "#17212d") -> None:
    x1, y1, x2, y2 = box
    lines = fit_text(draw, text, x2 - x1 - 24, size, bold)
    f = font(size, bold)
    line_h = size + 7
    y = y1 + ((y2 - y1) - line_h * len(lines)) // 2
    for line in lines:
        bbox = draw.textbbox((0, 0), line, font=f)
        draw.text((x1 + ((x2 - x1) - (bbox[2] - bbox[0])) // 2, y), line, font=f, fill=fill)
        y += line_h


def create_flowchart(path: Path) -> None:
    image = Image.new("RGB", (1800, 1120), "white")
    d = ImageDraw.Draw(image)
    title = "Carta Alir Pecutan dan Pengesahan TRL 9 Buku Kira"
    subtitle = "Laluan berperingkat daripada prototaip TRL 6 kepada sistem terbukti dalam operasi pasaran"
    centered_multiline(d, (100, 25, 1700, 95), title, 46, True)
    centered_multiline(d, (180, 90, 1620, 145), subtitle, 28, False, "#526174")

    phases = [
        ("FASA 1: Asas & TRL 7", "#dceafb", "#5d8fca", [
            "Pengesahan TRL 6, IP dan skop",
            "Penstabilan fungsi teras & MyInvois",
            "Rintis 30 PKS dalam persekitaran operasi",
            "TRL 7: prototaip terbukti secara operasi",
        ]),
        ("FASA 2: Kelayakan Produk & TRL 8", "#e2f2e7", "#5b9b73", [
            "Ujian keselamatan, prestasi & pemulihan",
            "Dokumentasi operasi, sokongan & DevOps",
            "Pelancaran produksi berbayar berbilang pelanggan",
            "TRL 8: sistem lengkap dan layak",
        ]),
        ("FASA 3: Bukti Pasaran & TRL 9", "#fff0d6", "#d39a2f", [
            "Operasi produksi mampan dan pemantauan SLA",
            "50 pelanggan berbayar; 150 akaun aktif",
            "Pengesahan prestasi, keselamatan & kepuasan",
            "TRL 9: sistem terbukti di pasaran",
        ]),
    ]

    top = 175
    for phase_idx, (label, bg, accent, boxes) in enumerate(phases):
        y1 = top + phase_idx * 285
        y2 = y1 + 245
        d.rounded_rectangle((60, y1, 1740, y2), radius=26, fill=bg, outline=accent, width=3)
        d.text((88, y1 + 18), label, font=font(27, True), fill="#17212d")
        gap = 34
        box_w = 370
        bx = 88
        by1 = y1 + 70
        by2 = y2 - 28
        for i, text in enumerate(boxes):
            d.rounded_rectangle((bx, by1, bx + box_w, by2), radius=18, fill="white", outline="#344154", width=3)
            d.ellipse((bx + 14, by1 + 14, bx + 66, by1 + 66), fill=accent)
            step = phase_idx * 4 + i + 1
            num = f"{step:02d}"
            nb = d.textbbox((0, 0), num, font=font(18, True))
            d.text((bx + 40 - (nb[2] - nb[0]) / 2, by1 + 28 - (nb[3] - nb[1]) / 2), num, font=font(18, True), fill="white")
            centered_multiline(d, (bx + 50, by1 + 25, bx + box_w - 12, by2 - 8), text, 23, True)
            if i < len(boxes) - 1:
                ax1 = bx + box_w + 5
                ax2 = bx + box_w + gap - 5
                ay = (by1 + by2) // 2
                d.line((ax1, ay, ax2, ay), fill="#526174", width=5)
                d.polygon([(ax2, ay), (ax2 - 15, ay - 10), (ax2 - 15, ay + 10)], fill="#526174")
            bx += box_w + gap

    centered_multiline(
        d,
        (150, 1040, 1650, 1105),
        "Output akhir: sistem produksi selamat, berprestasi, digunakan pelanggan berbayar dan disokong bukti operasi TRL 9.",
        27,
        False,
        "#526174",
    )
    image.save(path, quality=95)


def create_gantt(path: Path) -> None:
    image = Image.new("RGB", (1900, 1180), "white")
    d = ImageDraw.Draw(image)
    centered_multiline(d, (120, 25, 1780, 90), "Visual Gantt Pecutan TRL 6 ke TRL 9 Buku Kira", 44, True)
    centered_multiline(d, (180, 88, 1720, 140), "Jadual 12 bulan: pembangunan, kelayakan produk, produksi berbayar dan bukti operasi", 27, False, "#526174")

    activities = [
        ("Pengesahan TRL 6, IP dan pelan", 1, 1, "#6092c7"),
        ("Kajian pelanggan dan keperluan", 1, 2, "#6092c7"),
        ("Fungsi teras dan integrasi MyInvois", 1, 5, "#6092c7"),
        ("Rintis operasi dan pengesahan TRL 7", 4, 6, "#5f9b72"),
        ("Ujian keselamatan, prestasi dan DR", 5, 8, "#5f9b72"),
        ("Kelayakan produk dan pengesahan TRL 8", 7, 9, "#5f9b72"),
        ("Pelancaran produksi dan jualan berbayar", 7, 12, "#d39a2f"),
        ("Pemantauan SLA, keselamatan dan kepuasan", 9, 12, "#d39a2f"),
        ("Laporan pasca-penempatan dan TRL 9", 11, 12, "#d39a2f"),
    ]

    left = 65
    label_w = 620
    grid_x = left + label_w
    grid_w = 1190
    month_w = grid_w / 12
    top = 175
    header_h = 72
    row_h = 91

    d.rectangle((left, top, left + label_w + grid_w, top + header_h), fill="#e9f0f8")
    d.text((left + 24, top + 21), "Aktiviti", font=font(25, True), fill="#17212d")
    for month in range(1, 13):
        x = grid_x + (month - 1) * month_w
        d.line((x, top, x, top + header_h + row_h * len(activities)), fill="#b7c5d5", width=2)
        centered_multiline(d, (int(x), top, int(x + month_w), top + header_h), f"B{month}", 24, True)
    d.line((grid_x + grid_w, top, grid_x + grid_w, top + header_h + row_h * len(activities)), fill="#344154", width=3)

    for idx, (label, start, end, color) in enumerate(activities):
        y1 = top + header_h + idx * row_h
        y2 = y1 + row_h
        fill = "#fbfcfe" if idx % 2 == 0 else "#f5f8fb"
        d.rectangle((left, y1, left + label_w + grid_w, y2), fill=fill)
        d.line((left, y2, left + label_w + grid_w, y2), fill="#d8e0ea", width=2)
        d.text((left + 20, y1 + 18), f"{idx + 1:02d}", font=font(20, True), fill=color)
        lines = fit_text(d, label, label_w - 90, 23, True)
        yy = y1 + (row_h - len(lines) * 28) // 2
        for line in lines:
            d.text((left + 82, yy), line, font=font(23, True), fill="#17212d")
            yy += 28
        bx1 = int(grid_x + (start - 1) * month_w + 10)
        bx2 = int(grid_x + end * month_w - 10)
        by1 = y1 + 24
        by2 = y2 - 24
        d.rounded_rectangle((bx1, by1, bx2, by2), radius=14, fill=color, outline="#344154", width=1)
        d.text((bx1 + 14, by1 + 8), f"B{start}" if start == end else f"B{start}-B{end}", font=font(19, True), fill="white")

    legend_y = top + header_h + row_h * len(activities) + 42
    for x, color, label in [
        (160, "#6092c7", "Pembangunan produk"),
        (710, "#5f9b72", "Validasi dan kelayakan"),
        (1280, "#d39a2f", "Produksi dan bukti TRL 9"),
    ]:
        d.rounded_rectangle((x, legend_y, x + 42, legend_y + 28), radius=10, fill=color)
        d.text((x + 58, legend_y - 2), label, font=font(22), fill="#17212d")

    image.save(path, quality=95)


def set_cell_text(cell, text: str, bold: bool = False) -> None:
    cell.text = ""
    p = cell.paragraphs[0]
    p.alignment = WD_ALIGN_PARAGRAPH.LEFT
    run = p.add_run(text)
    run.bold = bold
    run.font.name = "Arial"
    run.font.size = Pt(9)
    cell.vertical_alignment = WD_CELL_VERTICAL_ALIGNMENT.CENTER


def shade_cell(cell, fill: str) -> None:
    tc_pr = cell._tc.get_or_add_tcPr()
    shd = tc_pr.find(qn("w:shd"))
    if shd is None:
        shd = OxmlElement("w:shd")
        tc_pr.append(shd)
    shd.set(qn("w:fill"), fill)


def add_table_borders(table) -> None:
    tbl_pr = table._tbl.tblPr
    borders = tbl_pr.find(qn("w:tblBorders"))
    if borders is None:
        borders = OxmlElement("w:tblBorders")
        tbl_pr.append(borders)
    for edge in ("top", "left", "bottom", "right", "insideH", "insideV"):
        element = OxmlElement(f"w:{edge}")
        element.set(qn("w:val"), "single")
        element.set(qn("w:sz"), "6")
        element.set(qn("w:space"), "0")
        element.set(qn("w:color"), "9AA9B8")
        borders.append(element)


def insert_after(anchor, elements: list) -> None:
    current = anchor._p
    for element in elements:
        current.addnext(element)
        current = element


def add_picture_block(doc: Document, image_bytes: bytes, caption: str, width: float = 6.25):
    p = doc.add_paragraph()
    p.alignment = WD_ALIGN_PARAGRAPH.CENTER
    p.add_run().add_picture(io.BytesIO(image_bytes), width=Inches(width))
    c = doc.add_paragraph()
    c.alignment = WD_ALIGN_PARAGRAPH.CENTER
    r = c.add_run(caption)
    r.italic = True
    r.font.name = "Arial"
    r.font.size = Pt(8)
    r.font.color.rgb = RGBColor(80, 92, 108)
    return [p._p, c._p]


def replace_paragraph_text(doc: Document, starts_with: str, new_text: str) -> None:
    matches = [p for p in doc.paragraphs if p.text.strip().startswith(starts_with)]
    if len(matches) != 1:
        raise RuntimeError(f"Expected one paragraph starting with {starts_with!r}; found {len(matches)}")
    p = matches[0]
    p.text = new_text
    for run in p.runs:
        run.font.name = "Arial"
        run.font.size = Pt(9)


def replace_embedded_media(docx_path: Path, replacements: dict[str, Path]) -> None:
    fd, tmp_name = tempfile.mkstemp(suffix=".docx", dir=str(docx_path.parent))
    os.close(fd)
    tmp_path = Path(tmp_name)
    try:
        with zipfile.ZipFile(docx_path, "r") as zin, zipfile.ZipFile(tmp_path, "w", zipfile.ZIP_DEFLATED) as zout:
            for item in zin.infolist():
                if item.filename in replacements:
                    zout.writestr(item, replacements[item.filename].read_bytes())
                else:
                    zout.writestr(item, zin.read(item.filename))
        os.replace(tmp_path, docx_path)
    finally:
        if tmp_path.exists():
            tmp_path.unlink()


def main() -> None:
    doc = Document(SOURCE)

    replace_paragraph_text(
        doc,
        "Penyelidikan dan pembangunan terdahulu",
        "Penyelidikan dan pembangunan terdahulu telah menghasilkan prototaip Buku Kira, iaitu platform perakaunan awan untuk PKS Malaysia yang merangkumi jualan, pembelian, perakaunan, inventori, aset tetap, laporan, rekod audit, langganan, bayaran digital dan aliran awal e-Invois. Prototaip semasa berada pada TRL 6 dan boleh dipamerkan dalam persekitaran relevan. Sokongan SUSOA akan memacu produk melalui TRL 7 (rintis operasi), TRL 8 (sistem lengkap dan layak) hingga TRL 9, iaitu penggunaan produksi berbayar merentas pelbagai pelanggan dengan bukti kebolehpercayaan, keselamatan, prestasi, kepuasan pengguna dan nilai sistem selepas penempatan.",
    )
    replace_paragraph_text(
        doc,
        "Buku Kira ialah platform perakaunan awan untuk membantu PKS Malaysia",
        "Buku Kira ialah platform perakaunan awan untuk membantu PKS Malaysia mengurus simpan kira, laporan kewangan dan e-Invois LHDN dengan kos mampu milik. Projek SUSOA akan mematangkan prototaip TRL 6 melalui rintis operasi TRL 7 dan kelayakan produk TRL 8 sebelum mencapai TRL 9 melalui penggunaan produksi sebenar yang berterusan. Dalam 12 bulan, projek menyasarkan 30 temu bual pelanggan, 30 organisasi rintis, pelancaran produksi pada bulan 7, sekurang-kurangnya 50 pelanggan berbayar dan 150 akaun aktif, pendapatan Tahun 1 RM180,000, ketersediaan sistem sekurang-kurangnya 99.5% selama tiga bulan berturut-turut, kepuasan pelanggan sekurang-kurangnya 80% dan tiada penemuan keselamatan kritikal yang belum diselesaikan. Digit360 Sdn Bhd mempunyai rekod pengkomersialan 2022-2025 berjumlah RM1,205,247.10, menunjukkan kapasiti membawa produk digital UiTM ke pasaran.",
    )
    replace_paragraph_text(
        doc,
        "POC semasa ialah aplikasi web",
        "POC semasa ialah aplikasi web yang telah dibina dan boleh dijalankan. Fungsi tersedia merangkumi papan pemuka perniagaan, pengurusan beberapa syarikat, kawalan peranan pengguna, invois jualan, sebut harga, resit, pembelian, carta akaun, jurnal, lejar, rekonsiliasi bank, inventori, aset tetap, laporan, pelan langganan, bayaran digital dan aliran e-Invois. Tangkap layar berikut diekstrak daripada dokumen sokongan hak cipta sebagai bukti visual produk. Data pada skrin ialah data demonstrasi dan tidak dianggap sebagai bukti jualan atau penggunaan produksi TRL 9.",
    )
    replace_paragraph_text(
        doc,
        "Pelaksanaan menggunakan pendekatan pasaran awal",
        "Pelaksanaan menggunakan gerbang bukti TRL. Bulan 1-6 memantapkan fungsi teras, integrasi MyInvois dan rintis 30 organisasi dalam persekitaran operasi untuk mencapai TRL 7. Bulan 5-9 melaksanakan ujian keselamatan, prestasi, kebolehpercayaan, sandaran/pemulihan, dokumentasi teknikal, runbook operasi dan kesediaan sokongan untuk mencapai TRL 8. Produk dilancarkan dalam produksi berbayar mulai bulan 7 dan dipantau sehingga bulan 12. Pengesahan TRL 9 menggunakan rekod deployment, langganan dan pembayaran, log uptime dan insiden, laporan ujian keselamatan/prestasi, keputusan pemulihan sandaran, penggunaan MyInvois, maklum balas pelanggan serta laporan pasca-penempatan. Sasaran akhir ialah sekurang-kurangnya 50 pelanggan berbayar, 150 akaun aktif, uptime 99.5% selama tiga bulan, kepuasan pelanggan sekurang-kurangnya 80% dan tiada penemuan keselamatan kritikal belum diselesaikan.",
    )
    replace_paragraph_text(
        doc,
        "Hubungan industri akan dibina",
        "Hubungan industri akan dibina dengan firma perakaunan kecil, penyedia latihan keusahawanan, PKS rintis dan jaringan pelanggan Digit360. Mereka menyediakan tapak rintis dan penggunaan produksi, maklum balas pengguna, pengesahan harga, testimoni serta data kepuasan dan nilai selepas penempatan. Bukti penggunaan berbilang organisasi, rekod sokongan dan laporan prestasi operasi akan digunakan untuk pengesahan TRL 9.",
    )
    replace_paragraph_text(
        doc,
        "Buku Kira akan dipasarkan sebagai platform",
        "Buku Kira akan dipasarkan sebagai platform perakaunan dan e-Invois mampu milik untuk PKS Malaysia. Strategi merangkumi pemasaran digital, kandungan pendidikan e-Invois, webinar demonstrasi, rujukan akauntan, pameran usahawan, padanan perniagaan dan percubaan percuma. Sasaran ialah 30 temu bual pelanggan, 30 organisasi rintis, pelancaran produksi bulan 7, sekurang-kurangnya 50 pelanggan berbayar dan 150 akaun aktif pada bulan 12, kadar percubaan-ke-bayar minimum 20%, kos mendapatkan pelanggan di bawah RM150 dan kepuasan pelanggan sekurang-kurangnya 80%. Rekod langganan, pembayaran, penggunaan aktif dan maklum balas akan menjadi bukti penerimaan pasaran TRL 9.",
    )

    # Commercialization activity schedule.
    schedule = [
        ("Pengesahan TRL 6, IP, skop produk dan pelan bukti TRL 9", "Bulan 1", "Bulan 1"),
        ("Kajian pelanggan, segmentasi pasaran dan pengesahan masalah", "Bulan 1", "Bulan 2"),
        ("Penstabilan fungsi teras perakaunan dan integrasi MyInvois", "Bulan 1", "Bulan 5"),
        ("Rintis 30 organisasi dalam persekitaran operasi dan pengesahan TRL 7", "Bulan 4", "Bulan 6"),
        ("Ujian keselamatan, prestasi, sandaran/pemulihan dan dokumentasi operasi", "Bulan 5", "Bulan 8"),
        ("Kelayakan sistem lengkap, kesediaan operasi dan pengesahan TRL 8", "Bulan 7", "Bulan 9"),
        ("Pelancaran produksi berbayar, pemasaran dan pemerolehan pelanggan", "Bulan 7", "Bulan 12"),
        ("Pemantauan SLA, insiden, penggunaan MyInvois dan kepuasan pelanggan", "Bulan 9", "Bulan 12"),
    ]
    for row, values in zip(doc.tables[6].rows[1:], schedule):
        for cell, value in zip(row.cells, values):
            set_cell_text(cell, value)

    milestones = [
        ("TRL 6 disahkan RMC/TTO; IP, carian paten dan pelan bukti diluluskan", "Bulan 1", "10%", "1"),
        ("Fungsi teras stabil dan rintis 30 organisasi dimulakan dalam persekitaran operasi", "Bulan 4", "30%", "1"),
        ("TRL 7 disahkan melalui laporan rintis, penggunaan fungsi teras dan maklum balas pengguna", "Bulan 6", "50%", "2"),
        ("TRL 8 disahkan: sistem lengkap, ujian keselamatan/prestasi/DR dan runbook operasi siap", "Bulan 9", "70%", "2"),
        ("Produksi berbilang pelanggan: sekurang-kurangnya 50 pelanggan berbayar dan 150 akaun aktif", "Bulan 11", "85%", "3"),
        ("TRL 9 disahkan: uptime 99.5% tiga bulan, kepuasan 80%, tiada isu kritikal terbuka dan laporan pasca-penempatan siap", "Bulan 12", "100%", "3"),
    ]
    for row, values in zip(doc.tables[7].rows[1:], milestones):
        for cell, value in zip(row.cells, values):
            set_cell_text(cell, value)

    set_cell_text(doc.tables[10].cell(1, 1), "30 temu bual pelanggan; 30 organisasi rintis; pelancaran produksi bulan 7; sekurang-kurangnya 50 pelanggan berbayar dan 150 akaun aktif. Bukti TRL 9: rekod deployment/langganan/pembayaran, uptime 99.5% selama tiga bulan, laporan ujian keselamatan dan prestasi, keputusan pemulihan sandaran, penggunaan MyInvois, kepuasan pelanggan sekurang-kurangnya 80% serta laporan pasca-penempatan.")
    set_cell_text(doc.tables[12].cell(4, 1), "TRL 9 disahkan; 50 pelanggan berbayar dan 150 akaun aktif tahun pertama; 600 pelanggan aktif tahun ketiga; uptime minimum 99.5%; kepuasan pelanggan minimum 80%; sekurang-kurangnya 1,000 dokumen invois/e-Invois diproses sebulan menjelang tahun ketiga.")

    # Add an explicit TRL 9 evidence matrix immediately after the methodology paragraph.
    method_para = next(p for p in doc.paragraphs if p.text.strip().startswith("Pelaksanaan menggunakan gerbang bukti TRL"))
    heading = doc.add_paragraph()
    hrun = heading.add_run("Matriks Sasaran dan Bukti Pengesahan TRL 9")
    hrun.bold = True
    hrun.font.name = "Arial"
    hrun.font.size = Pt(10)
    evidence = doc.add_table(rows=1, cols=3)
    add_table_borders(evidence)
    headers = ["Kriteria TRL 9", "Sasaran", "Bukti Pengesahan"]
    for cell, value in zip(evidence.rows[0].cells, headers):
        set_cell_text(cell, value, True)
        shade_cell(cell, "DCEAFB")
    evidence_rows = [
        ("Penggunaan produksi sebenar", "Produksi mulai bulan 7", "Rekod deployment, akaun pelanggan, langganan dan pembayaran"),
        ("Operasi berbilang pelanggan", "30 organisasi rintis; 50 pelanggan berbayar; 150 akaun aktif", "Laporan penggunaan mengikut organisasi dan rekod transaksi produk"),
        ("Kebolehpercayaan dan prestasi", "Uptime sekurang-kurangnya 99.5% selama 3 bulan", "Dashboard pemantauan, log insiden, ujian beban dan masa respons"),
        ("Keselamatan dan daya tahan", "Tiada penemuan kritikal terbuka; pemulihan sandaran berjaya", "Laporan ujian keselamatan, daftar tindakan pembetulan dan laporan DR/restore"),
        ("Hasil dan kepuasan pengguna", "Kepuasan sekurang-kurangnya 80%; penggunaan fungsi teras berulang", "Soal selidik, log penggunaan, tiket sokongan dan testimoni"),
        ("Nilai selepas penempatan", "Laporan pasca-penempatan bulan 12", "Analisis SLA, insiden, churn, kos operasi, hasil dan nilai kepada pelanggan"),
    ]
    for values in evidence_rows:
        row = evidence.add_row()
        for cell, value in zip(row.cells, values):
            set_cell_text(cell, value)
    insert_after(method_para, [heading._p, evidence._tbl])

    # Insert four representative product snapshots after the POC evidence paragraph.
    poc_para = next(p for p in doc.paragraphs if p.text.strip().startswith("POC semasa ialah aplikasi web"))
    with zipfile.ZipFile(COPYRIGHT) as zf:
        screenshots = [
            ("word/media/image5.png", "Rajah POC 1: Papan pemuka pentadbir dan pemantauan platform (data demonstrasi)."),
            ("word/media/image7.png", "Rajah POC 2: Pelan langganan dan kawalan had produk (data demonstrasi)."),
            ("word/media/image9.png", "Rajah POC 3: Papan pemuka operasi syarikat dan ringkasan kewangan (data demonstrasi)."),
            ("word/media/image12.png", "Rajah POC 4: Pusat e-Invois dan status dokumen (data demonstrasi)."),
        ]
        blocks = []
        for name, caption in screenshots:
            blocks.extend(add_picture_block(doc, zf.read(name), caption))
    insert_after(poc_para, blocks)

    with tempfile.TemporaryDirectory() as temp_dir:
        temp = Path(temp_dir)
        flowchart = temp / "trl9-flowchart.png"
        gantt = temp / "trl9-gantt.png"
        create_flowchart(flowchart)
        create_gantt(gantt)
        doc.save(OUTPUT)
        replace_embedded_media(
            OUTPUT,
            {
                "word/media/image2.png": flowchart,
                "word/media/image3.png": gantt,
            },
        )

    print(OUTPUT)


if __name__ == "__main__":
    main()
