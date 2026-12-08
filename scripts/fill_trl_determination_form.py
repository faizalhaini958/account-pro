#!/usr/bin/env python3
"""Fill the Buku Kira TRL determination checklist as current TRL 6."""

from __future__ import annotations

import io
from pathlib import Path

from PyPDF2 import PdfReader, PdfWriter
from reportlab.lib.colors import HexColor
from reportlab.pdfgen import canvas


ROOT = Path(__file__).resolve().parents[1]
SOURCE = ROOT / "docs/SUSUO - buku-kira/TRL_Determination_Sistem_Perisian_Awan_Edge_dan_Terbenam (1).pdf"
OUTPUT = ROOT / "docs/SUSUO - buku-kira/TRL_Determination_Sistem_Perisian_Awan_Edge_dan_Terbenam (1) - Buku Kira FILLED.pdf"

PAGE_SIZE = (595.2756, 841.8898)
ANSWER_X = 511

# Row y-coordinates are taken from the form text baseline positions. The form
# is not an AcroForm, so we overlay text in the existing Yes/No column.
PAGE_ROWS = {
    1: [
        # TRL 1
        (658, "Yes"),
        (626, "Yes"),
        (585, "Yes"),
        (544, "Yes"),
        (504, "Yes"),
        # TRL 2
        (414, "Yes"),
        (373, "Yes"),
        (332, "Yes"),
        (309, "Yes"),
        (268, "Yes"),
        # TRL 3, first four rows
        (170, "Yes"),
        (137, "Yes"),
        (88, "Yes"),
        (56, "Yes"),
    ],
    2: [
        # TRL 3, final row
        (760, "Yes"),
        # TRL 4
        (662, "Yes"),
        (627, "Yes"),
        (586, "Yes"),
        (539, "Yes"),
        (505, "Yes"),
        # TRL 5
        (407, "Yes"),
        (361, "Yes"),
        (320, "Yes"),
        (279, "Yes"),
        (249, "Yes"),
    ],
    3: [
        # TRL 6
        (713, "Yes"),
        (678, "Yes"),
        (637, "Yes"),
        (590, "Yes"),
        (552, "Yes"),
        # TRL 7
        (458, "No"),
        (420, "No"),
        (376, "No"),
        (338, "No"),
        (305, "No"),
        # TRL 8
        (214, "No"),
        (173, "No"),
        (132, "No"),
        (94, "No"),
        (50, "Yes"),
    ],
    4: [
        # TRL 9
        (704, "No"),
        (663, "No"),
        (621, "No"),
        (581, "No"),
        (540, "No"),
    ],
}


def build_overlay(page_number: int) -> io.BytesIO:
    packet = io.BytesIO()
    c = canvas.Canvas(packet, pagesize=PAGE_SIZE)
    c.setFont("Helvetica-Bold", 8.5)

    for y, answer in PAGE_ROWS[page_number]:
        if answer == "Yes":
            c.setFillColor(HexColor("#0f6b3f"))
        else:
            c.setFillColor(HexColor("#6b7280"))
        c.drawCentredString(ANSWER_X, y, answer)

    if page_number == 4:
        c.setFillColor(HexColor("#111827"))
        c.setFont("Helvetica-Bold", 9)
        c.drawString(58.9, 505, "Packet-consistent TRL determination for Buku Kira: TRL 6")
        c.setFont("Helvetica", 7.5)
        c.setFillColor(HexColor("#374151"))
        c.drawString(58.9, 492, "Basis: current prototype is stated as TRL 6; formal RMC/TTO support document remains part of submission.")
        c.drawString(58.9, 481, "TRL 7-9 are SUSOA project targets; commercial launch planning is already included in the packet.")

    c.save()
    packet.seek(0)
    return packet


def main() -> None:
    reader = PdfReader(str(SOURCE))
    writer = PdfWriter()

    for index, page in enumerate(reader.pages, start=1):
        overlay = PdfReader(build_overlay(index))
        page.merge_page(overlay.pages[0])
        writer.add_page(page)

    with OUTPUT.open("wb") as handle:
        writer.write(handle)

    print(OUTPUT)


if __name__ == "__main__":
    main()
