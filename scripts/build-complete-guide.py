#!/usr/bin/env python
"""Assemble docs/complete-system-guide.md — every module's page docs in
one file, in the canonical module order, each doc starting on a new page.

Usage:
    python scripts/build-complete-guide.py
    python scripts/docs-to-pdf.py docs/complete-system-guide.md docs/complete-system-guide.pdf

Module order is fixed below; per-module doc order follows each folder's
README table. Findings trackers are internal working documents and stay
out of the guide.
"""
import html as html_lib
import os
import re
import sys

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))

# (module section title, docs folder, ordered page docs, blurb)
MODULES = [
    ("POS", "pos", [
        "sales", "create-sale", "view-sale", "pos-terminal", "pos-dashboard",
        "products", "product-lookups", "product-imports", "opening-stock",
        "print-labels", "stock-movement", "sales-returns", "quotations",
        "proformas", "purchases", "stock-transfers", "stock-adjustments",
        "expenses", "suppliers", "customers", "reports-financial",
        "reports-products", "reports-stock", "reports-parties",
        "reports-registry", "recycle-bin",
    ], "Point-of-sale, inventory, purchasing and party management."),
    ("HRM", "hrm", [
        "hrm-dashboard", "employees", "departments", "payslips",
        "payroll-periods", "allowances", "deductions", "advance-salary",
        "leave-management", "calendar", "weekly-plan", "deliveries",
        "meetings", "documents", "activities", "shifts", "attendance",
        "reports",
    ], "Human resources: staff, payroll, attendance, leave and HR tooling."),
    ("Employee Portal", "portal", [
        "employee-portal",
    ], "The employee self-service portal: payslips, leave, attendance, plans, deliveries, sales, documents, meetings, activities and notifications — every record scoped to the caller's own employee identity."),
    ("CRM", "crm", [
        "module-lifecycle", "contacts", "followups", "proposals",
        "campaigns", "client-portal", "dashboard-reports", "settings",
        "security-and-retention",
    ], "Customer relationship management: pipeline, follow-ups, proposals, campaigns and the client portal."),
    ("Repairs", "repair", [
        "module-lifecycle", "job-sheets", "invoices", "catalog", "settings",
    ], "Repair workshop: job sheets, technician flow, invoicing and deposits."),
    ("Notification Center", "notifications", [
        "module-lifecycle", "templates", "delivery", "settings", "inbox",
        "scheduled-alerts", "security",
    ], "Templated notifications across email, SMS, WhatsApp, in-app and push — plus the core inbox."),
    ("Accounting", "accounting", [
        "module-lifecycle", "ledger-engine", "posting-map",
        "chart-of-accounts", "journals-transfers", "payment-accounts",
        "reports", "periods-integrity",
    ], "Double-entry ledger: chart of accounts, journals, mappings, reports and posting integrity."),
    ("Assets", "assets", [
        "assets",
    ], "Physical asset register: allocations, revocations, maintenance and company-level settings."),
    ("System Monitor", "system-monitor", [
        "module-lifecycle", "system-monitor-page",
    ], "Live operations dashboard: online users, terminals, activity feed, server resources, alerts and security events."),
    ("Administration — Users", "admin", ["users"], "User accounts, membership and branch assignment."),
    ("Administration — Roles", "admin", ["roles"], "Role definitions and grant controls."),
    ("Administration — Permissions", "admin", ["permissions"], "Permission catalog, implication and exact-match rules."),
    ("Administration — Currencies", "admin", ["currency"], "Currency setup and exchange handling."),
    ("Administration — Settings", "admin", ["settings"], "System-wide and per-company configuration."),
    ("Administration — Companies", "admin", ["companies"], "Tenant companies and their lifecycle."),
    ("Administration — Branches", "admin", ["branches"], "Branch management and user scoping."),
    ("Administration — Audit Trail", "admin", ["audit-trail"], "The append-only audit log and how to read it."),
]

PAGE_BREAK = '<div style="page-break-before: always;"></div>'

LINK_RE = re.compile(r"(\[[^\]]*\]\()([^)]+?)(\))")


def make_link_rewriter(cur_folder, anchor_map, sec_map):
    """Rewrite relative .md links to internal #anchors so the PDF's
    cross-doc links jump instead of pointing at dead file:// URIs."""
    def rep(m):
        url = m.group(2)
        if ".md" not in url:
            return m.group(0)
        norm = url.split("#", 1)[0].replace("\\", "/")
        while norm.startswith("./") or norm.startswith("../"):
            norm = norm.split("/", 1)[1]
        slug = norm[:-3] if norm.endswith(".md") else norm
        if "/" in slug:
            f, s = slug.rsplit("/", 1)
            target = anchor_map.get((f, s)) or sec_map.get(f)
        else:
            target = anchor_map.get((cur_folder, slug)) or sec_map.get(cur_folder)
        if target is None:
            return m.group(0)
        return f"{m.group(1)}#{target}{m.group(3)}"
    return rep


def doc_title(path):
    with open(path, encoding="utf-8") as f:
        for line in f:
            m = re.match(r"^#\s+(.+)$", line.strip())
            if m:
                return m.group(1).strip()
    return os.path.splitext(os.path.basename(path))[0].replace("-", " ").title()


def main():
    parts = [
        "# Sehacore — Complete System Documentation\n",
        "> One combined guide covering every module of the system, in the "
        "canonical order: POS, HRM, Employee Portal, CRM, Repairs, "
        "Notification Center, Accounting, Assets, System Monitor, then "
        "Administration (Users, Roles, Permissions, Currencies, Settings, "
        "Companies, Branches, Audit Trail). Each section starts on a new "
        "page.\n",
        "\n## Contents\n",
    ]

    anchor_map = {}  # (folder, slug) -> doc anchor
    sec_map = {}     # folder -> section anchor
    for i, (name, folder, docs, blurb) in enumerate(MODULES, start=1):
        sec_map[folder] = f"sec-{i}"
        for slug in docs:
            anchor_map[(folder, slug)] = f"{i}-{slug}"

    toc = []
    sections = []
    missing = []
    for i, (name, folder, docs, blurb) in enumerate(MODULES, start=1):
        titles = []
        files = []
        for slug in docs:
            path = os.path.join(ROOT, "docs", folder, slug + ".md")
            if not os.path.exists(path):
                missing.append(path)
                continue
            anchor = anchor_map[(folder, slug)]
            titles.append((doc_title(path), anchor))
            files.append((path, anchor))
        toc.append((i, name, blurb, titles))
        sections.append((i, name, folder, blurb, files))

    for i, name, blurb, titles in toc:
        parts.append(f"\n### {i}. [{name}](#sec-{i})\n")
        for t, a in titles:
            parts.append(f"- [{t}](#{a})\n")

    for i, name, folder, blurb, files in sections:
        # Centered module title page — keep the HTML contiguous (no blank
        # lines) so python-markdown emits it as one raw block.
        parts.append(
            f'\n{PAGE_BREAK}\n\n<div class="divider">\n'
            f'<a name="sec-{i}"></a>\n'
            f'<div class="divider-num">Section {i}</div>\n'
            f'<h1>{html_lib.escape(name)}</h1>\n'
            f'<div class="divider-rule"></div>\n'
            f'<p class="blurb">{html_lib.escape(blurb)}</p>\n'
            f'</div>\n'
        )
        rewrite = make_link_rewriter(folder, anchor_map, sec_map)
        for path, a in files:
            with open(path, encoding="utf-8") as f:
                text = f.read().strip()
            parts.append(f'\n{PAGE_BREAK}\n\n<a name="{a}"></a>\n\n{LINK_RE.sub(rewrite, text)}\n')

    out = os.path.join(ROOT, "docs", "complete-system-guide.md")
    with open(out, "w", encoding="utf-8") as f:
        f.write("".join(parts))

    total_docs = sum(len(s[4]) for s in sections)
    print(f"{out}  ({len(sections)} sections, {total_docs} documents)")
    if missing:
        print("MISSING:", file=sys.stderr)
        for m in missing:
            print(f"  {m}", file=sys.stderr)
        sys.exit(1)


if __name__ == "__main__":
    main()
