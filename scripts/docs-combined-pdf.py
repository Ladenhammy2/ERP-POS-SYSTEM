#!/usr/bin/env python
"""Render several docs/*.md pages into ONE branded, continuously-numbered PDF.

Usage:
    python scripts/docs-combined-pdf.py docs/pos/pos-user-guide.pdf \
        docs/pos/sales.md docs/pos/create-sale.md ...

Each document starts on a new page; one cover + contents page up front and
a single "Page N of M" footer run across the whole file.
"""
import datetime
import importlib.util
import os
import sys
import tempfile

import markdown
from pypdf import PdfReader, PdfWriter

_spec = importlib.util.spec_from_file_location(
    "docs_to_pdf", os.path.join(os.path.dirname(os.path.abspath(__file__)), "docs-to-pdf.py")
)
d2p = importlib.util.module_from_spec(_spec)
_spec.loader.exec_module(d2p)

EXTRA_CSS = """
.doc-break { page-break-before: always; }
.toc h1 { border: none; }
.toc ol { padding-left: 24px; font-size: 11.5pt; }
.toc li { margin: 6px 0; }
"""


def combined_cover(title, module, count):
    logo_uri = "file:///" + d2p.LOGO.replace("\\", "/") if os.path.exists(d2p.LOGO) else ""
    logo = f'<img class="logo" src="{logo_uri}" alt="">' if logo_uri else ""
    today = datetime.date.today().strftime("%d %b %Y")
    return d2p.HTML.format(
        title=title,
        css=d2p.COVER_CSS,
        body=f"""<div class="cover">
  <div class="band top"></div><div class="band bottom"></div>
  {logo}
  <div class="brand">{d2p.BRAND}</div>
  <div class="title">{title}</div>
  <div class="sub">{module} &mdash; User Guide</div>
  <div class="meta">
    <b>{count} pages documented</b><br>
    Generated: {today}<br>
    Source: docs/ &mdash; regenerate after edits
  </div>
</div>""",
    )


def main(dst, srcs):
    module = os.path.basename(os.path.dirname(os.path.abspath(srcs[0]))).upper()
    title = f"{module} Module User Guide"

    parts = []
    toc_items = []
    for src in srcs:
        text = open(src, encoding="utf-8").read()
        doc_title = d2p.page_title(text, os.path.splitext(os.path.basename(src))[0])
        toc_items.append(doc_title)
        body = markdown.markdown(text, extensions=["tables", "fenced_code", "sane_lists"])
        cls = "doc-break" if parts else ""
        parts.append(f'<div class="{cls}">{body}</div>')

    content_html = d2p.HTML.format(title=title, css=d2p.CSS + EXTRA_CSS, body="\n".join(parts))
    toc_html = d2p.HTML.format(
        title="Contents", css=d2p.CSS,
        body='<div class="toc"><h1>Contents</h1><ol>'
             + "".join(f"<li>{t}</li>" for t in toc_items) + "</ol></div>",
    )

    tmpdir = tempfile.mkdtemp()
    paths = [os.path.join(tmpdir, n) for n in ("cover.pdf", "toc.pdf", "content.pdf")]
    try:
        d2p.chrome_pdf(combined_cover(title, module, len(srcs)), paths[0])
        d2p.chrome_pdf(toc_html, paths[1])
        d2p.chrome_pdf(content_html, paths[2])

        writer = PdfWriter()
        writer.add_page(PdfReader(paths[0]).pages[0])
        body_pages = list(PdfReader(paths[1]).pages) + list(PdfReader(paths[2]).pages)
        total = 1 + len(body_pages)
        for i, p in enumerate(body_pages, start=2):
            writer.add_page(d2p.stamp_footer(p, i, total, title))

        out = os.path.abspath(dst)
        os.makedirs(os.path.dirname(out), exist_ok=True)
        with open(out, "wb") as f:
            writer.write(f)
        print(f"{out}  ({os.path.getsize(out) / 1024:.0f} KB, {total} pages, {len(srcs)} docs)")
    finally:
        for p in paths:
            if os.path.exists(p):
                os.unlink(p)
        os.rmdir(tmpdir)


if __name__ == "__main__":
    if len(sys.argv) < 3:
        sys.exit(__doc__)
    main(sys.argv[1], sys.argv[2:])
