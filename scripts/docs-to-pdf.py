#!/usr/bin/env python
"""Render a docs/*.md page to a branded, page-numbered PDF.

Usage:
    python scripts/docs-to-pdf.py docs/pos/sales.md docs/pos/sales.pdf

Adds a company-branded cover page (public/app-logo.png) and stamps
"Page N of M" + a title footer on every content page.

Requires: pip install markdown pypdf reportlab, and Chrome or Edge.
"""
import datetime
import os
import re
import subprocess
import sys
import tempfile
import io

import markdown
from pypdf import PdfReader, PdfWriter
from reportlab.lib.colors import HexColor
from reportlab.lib.pagesizes import A4
from reportlab.pdfgen import canvas

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
LOGO = os.path.join(ROOT, "public", "app-logo.png")
BRAND = "Sehacore"

CSS = """
@page { size: A4; margin: 12mm 11mm 18mm; }
* { box-sizing: border-box; }
body {
    font-family: "Segoe UI", Calibri, Arial, sans-serif;
    font-size: 10.5pt; line-height: 1.55; color: #1e293b;
    margin: 0;
}
h1 { font-size: 20pt; color: #0f172a; border-bottom: 3px solid #4f46e5;
     padding-bottom: 6px; margin: 0 0 14px; }
h2 { font-size: 13.5pt; color: #312e81; margin: 22px 0 8px;
     border-bottom: 1px solid #e2e8f0; padding-bottom: 4px;
     page-break-after: avoid; }
h3 { font-size: 11.5pt; color: #334155; margin: 16px 0 6px;
     page-break-after: avoid; }
p { margin: 6px 0; }
blockquote { margin: 10px 0; padding: 8px 14px; background: #eef2ff;
             border-left: 4px solid #4f46e5; color: #3730a3;
             border-radius: 0 6px 6px 0; }
blockquote p { margin: 0; }
code { font-family: Consolas, "Courier New", monospace; font-size: 9pt;
       background: #f1f5f9; padding: 1px 5px; border-radius: 4px;
       color: #be185d; }
pre { background: #0f172a; color: #e2e8f0; padding: 12px 14px;
      border-radius: 8px; overflow-x: auto; page-break-inside: avoid; }
pre code { background: none; color: inherit; padding: 0; font-size: 9pt; }
table { border-collapse: collapse; width: 100%; margin: 10px 0;
        font-size: 9pt; }
th { background: #4f46e5; color: #fff; text-align: left;
     padding: 6px 9px; font-weight: 600; }
td { border: 1px solid #cbd5e1; padding: 5px 9px; vertical-align: top; }
tr:nth-child(even) td { background: #f8fafc; }
tr { page-break-inside: avoid; }
ul, ol { margin: 6px 0; padding-left: 22px; }
li { margin: 3px 0; }
hr { border: none; border-top: 1px solid #cbd5e1; margin: 18px 0; }
a { color: #4f46e5; text-decoration: none; }
strong { color: #0f172a; }
.divider { height: 258mm; display: flex; flex-direction: column;
           justify-content: center; align-items: center;
           text-align: center; }
.divider-num { font-size: 10pt; letter-spacing: 5px; color: #4f46e5;
               text-transform: uppercase; font-weight: 600;
               margin-bottom: 8mm; }
.divider h1 { font-size: 34pt; border: none; padding: 0; margin: 0;
              color: #0f172a; }
.divider-rule { width: 42mm; height: 1.6mm; border-radius: 2px;
                background: linear-gradient(90deg, #4f46e5, #818cf8);
                margin: 8mm 0; }
.divider .blurb { font-size: 11.5pt; color: #64748b; line-height: 1.7;
                  max-width: 130mm; margin: 0; }
"""

COVER_CSS = """
@page { size: A4; margin: 0; }
body { margin: 0; font-family: "Segoe UI", Calibri, Arial, sans-serif; }
.cover { height: 297mm; display: flex; flex-direction: column;
         justify-content: center; align-items: center; position: relative;
         text-align: center;
         background: linear-gradient(160deg, #eef2ff 0%, #ffffff 45%); }
.band { position: absolute; left: 0; right: 0; height: 8mm;
        background: #4f46e5; }
.band.top { top: 0; }
.band.bottom { bottom: 0; background: #312e81; }
.logo { width: 34mm; height: auto; margin-bottom: 10mm; }
.brand { font-size: 15pt; letter-spacing: 6px; color: #4f46e5;
         font-weight: 600; text-transform: uppercase; margin-bottom: 4mm; }
.title { font-size: 30pt; color: #0f172a; font-weight: 700;
         margin-bottom: 3mm; }
.sub { font-size: 11pt; color: #64748b; margin-bottom: 14mm; }
.meta { font-size: 9.5pt; color: #94a3b8; line-height: 1.9;
        text-align: center; }
.meta b { color: #475569; }
"""

HTML = """<!doctype html><html><head><meta charset="utf-8">
<title>{title}</title><style>{css}</style></head>
<body>{body}</body></html>"""

BROWSERS = [
    r"C:\Program Files\Google\Chrome\Application\chrome.exe",
    r"C:\Program Files (x86)\Google\Chrome\Application\chrome.exe",
    r"C:\Program Files (x86)\Microsoft\Edge\Application\msedge.exe",
]


def chrome_pdf(html, out_path):
    """Render an HTML string to PDF via headless Chrome/Edge."""
    browser = next((b for b in BROWSERS if os.path.exists(b)), None)
    if not browser:
        sys.exit("No Chrome/Edge found for PDF rendering.")
    with tempfile.NamedTemporaryFile(
        "w", suffix=".html", delete=False, encoding="utf-8"
    ) as f:
        f.write(html)
        tmp = f.name
    try:
        subprocess.run(
            [browser, "--headless=new", "--disable-gpu",
             "--no-pdf-header-footer", f"--print-to-pdf={out_path}",
             "file:///" + tmp.replace("\\", "/")],
            capture_output=True, timeout=120, check=False,
        )
    finally:
        os.unlink(tmp)
    if not os.path.exists(out_path):
        sys.exit(f"PDF not produced for {out_path}")


def page_title(md_text, fallback):
    m = re.search(r"^#\s+(.+)$", md_text, re.M)
    return m.group(1).strip() if m else fallback


def cover_html(title, module):
    logo_uri = "file:///" + LOGO.replace("\\", "/") if os.path.exists(LOGO) else ""
    logo = f'<img class="logo" src="{logo_uri}" alt="">' if logo_uri else ""
    today = datetime.date.today().strftime("%d %b %Y")
    sub = f"{module} &mdash; System Documentation" if module else "System Documentation"
    return HTML.format(
        title=title,
        css=COVER_CSS,
        body=f"""<div class="cover">
  <div class="band top"></div><div class="band bottom"></div>
  {logo}
  <div class="brand">{BRAND}</div>
  <div class="title">{title}</div>
  <div class="sub">{sub}</div>
  <div class="meta">
    <b>Updated on:</b> {today}<br>
    <b>Source:</b> docs/ source of truth &mdash; regenerate after edits
  </div>
</div>""",
    )


def stamp_footer(page, idx, total, title):
    """Overlay 'Page N of M' + doc title at the bottom of a page."""
    buf = io.BytesIO()
    c = canvas.Canvas(buf, pagesize=A4)
    w, _ = A4
    y = 10 * 72 / 25.4  # 10mm
    c.setStrokeColor(HexColor("#cbd5e1"))
    c.setLineWidth(0.5)
    c.line(16 * 72 / 25.4, y + 10, w - 16 * 72 / 25.4, y + 10)
    c.setFont("Helvetica", 7.5)
    c.setFillColor(HexColor("#64748b"))
    c.drawString(16 * 72 / 25.4, y, f"{BRAND} — {title}")
    c.drawRightString(w - 16 * 72 / 25.4, y, f"Page {idx} of {total}")
    c.save()
    buf.seek(0)
    page.merge_page(PdfReader(buf).pages[0])
    return page


def main(src, dst):
    text = open(src, encoding="utf-8").read()
    title = page_title(text, os.path.splitext(os.path.basename(src))[0])
    parent = os.path.basename(os.path.dirname(os.path.abspath(src)))
    module = "All Modules" if parent == "docs" else parent.upper()

    tmpdir = tempfile.mkdtemp()
    content_pdf = os.path.join(tmpdir, "content.pdf")
    cover_pdf = os.path.join(tmpdir, "cover.pdf")
    try:
        body = markdown.markdown(
            text, extensions=["tables", "fenced_code", "sane_lists"]
        )
        chrome_pdf(HTML.format(title=title, css=CSS, body=body), content_pdf)
        chrome_pdf(cover_html(title, module), cover_pdf)

        writer = PdfWriter()
        for p in PdfReader(cover_pdf).pages:
            writer.add_page(p)
        # append() (not per-page add_page) carries the /Names/Dests tree —
        # without it Chrome's #anchor links render as dead annotations.
        writer.append(PdfReader(content_pdf))
        total = len(writer.pages)
        for i in range(1, total):
            stamp_footer(writer.pages[i], i + 1, total, title)

        out = os.path.abspath(dst)
        os.makedirs(os.path.dirname(out), exist_ok=True)
        with open(out, "wb") as f:
            writer.write(f)
        print(f"{out}  ({os.path.getsize(out) / 1024:.0f} KB, {total} pages)")
    finally:
        for f in (content_pdf, cover_pdf):
            if os.path.exists(f):
                os.unlink(f)
        os.rmdir(tmpdir)


if __name__ == "__main__":
    if len(sys.argv) != 3:
        sys.exit(__doc__)
    main(sys.argv[1], sys.argv[2])
