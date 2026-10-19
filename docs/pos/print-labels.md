# Print Labels

> Barcode label printing — pick products, choose a paper preset, and
> print sticker sheets or thermal-roll labels. Ships as the optional
> **Labels** module.

**Status:** draft
**Navigation:** Sidebar → Print Labels — *visible only when the
**Labels** module is enabled* (`enabledModules.includes('Labels')`)
**Key:** `pos.labels`
**Frontend:** `Modules/Labels/Resources/assets/js/pages/` —
`LabelsTabbedPage.jsx` (shell) · `PrintLabelsPage.jsx` ·
`LabelSettingsPage.jsx` · `lib/barcodes.js` + `lib/printDocument.js`
(JsBarcode SVG rendering)
**Permissions:** `label.view` (page + both tabs) · `label.manage`
(settings CRUD) — enforced server-side by the module's own
`label.permission:` middleware
**Scope:** Products are shared company masters; no branch input.

---

## Purpose & Scope

**Purpose.** Generate printable barcode / price labels for products and
configure the barcode format the labels (and scanners) use.

**In scope**

- The Print Labels tab — picking products and quantities, choosing which
  product information prints on the label, paper layout, preview and
  print
- The Barcode Settings tab — symbology/format options and defaults

**Out of scope**

- Setting a product's barcode or SKU value — [products.md](products.md)
- Receipt / invoice printing — [view-sale.md](view-sale.md),
  [pos-terminal.md](pos-terminal.md)

## Page shell

Two tabs — **Print Labels** and **Barcode Settings** — both behind
`label.view`; settings writes additionally need `label.manage`.

## Print Labels tab

### 1 · Products section

- **Search** — debounced (300 ms) autocomplete on
  `labels/api/products/search?query=` matching name, SKU, or barcode;
  dropdown rows show name + barcode/SKU. Selecting an already-queued
  product **increments its label qty** instead of duplicating.
- **Queue handoff** — the page can be pre-filled from elsewhere via
  `sessionStorage['labels:queue']`, consumed once on mount:
  - `{ product_ids: [...] }` — from **Products → Print Labels** row
    action (fetches the products by id).
  - `{ purchase_id }` — from a purchase view
    (`labels/api/purchases/{id}/items`).
  - `{ grn_id }` — from a GRN view (`labels/api/grns/{id}/items`).
- **Queue table** per item: Product (name + SKU) · Barcode (falls back
  to SKU) · **No. of Labels** (1–9999) · **Packing Date** · **Expiry
  Date** (per-label date pickers) · remove.

### 2 · Information to show

Eight per-label toggles (defaults on except noted): Product name ·
Product price (default currency) · Business name · Barcode graphic ·
Barcode number · Brand (off) · Packing date (off) · Expiry date (off).

### 3 · Paper layout + actions

- **Barcode setting** — preset picker (`labels/api/settings`); the
  default preset is preselected; roll presets are labelled "(roll)".
- **Barcode type** — `AUTO` (each sticker uses the product's stored
  `barcode_type`, falling back to the preset's) or force one of
  **CODE128 (auto) · EAN-13 · UPC-A · Code 39**. Invalid values for a
  symbology fall back to CODE128, then to text-only.
- **Preview** — renders the exact print HTML (`buildLabelsHtml`) into an
  iframe; **Print** opens the print document in a popup window
  (`printLabels`) — **popup blockers must be allowed**. The button
  shows the total sticker count; both are disabled at 0 labels.

## Barcode Settings tab

Paper presets list (`DataTable`): Name (★ on the default) · Type
(**Sheet** blue / **Continuous roll** purple) · Sticker `W" × H"` ·
Paper `W" × H"` (sheets only) · Stickers per row · Barcode type.
Row actions (`label.manage`): Edit · **Set Default**
(`POST labels/api/settings/{id}/default`, hidden on the current
default) · Delete.

**Preset form** (list | form views): **Setting name\*** · Description ·
**Continuous feed** (thermal roll — hides and nulls paper
width/height, per-row, margins, gaps) · Default preset · Barcode type
(optional — labels fall back to CODE128).
Dimensions in **inches**: **sticker W/H\*** (required, 0.1–20) · paper
W/H (optional — sheets only) · stickers per row (optional, 1–20) ·
top/left margins (optional, ≤5) · row/column gaps (optional, ≤5).

## Rules & edge cases

- The **whole nav item vanishes** when the Labels module is disabled —
  and the Print Labels action on the Products list does too
  (`label.view` + module check).
- Barcode value is `product.barcode || product.sku` — a product with
  neither prints text-only.
- Duplicate selects merge onto the existing row's qty.
- Packing/expiry dates live on the **label item**, not the product —
  useful for repacked goods.
- All endpoints are under `labels/api/*` (separate from `api/*`) and
  carry their own `label.permission:` middleware.
- Printing is client-side HTML → popup window; there is no server PDF.

## Errors — Print Labels & Barcode Settings

The Labels module lives outside `api/*`, so `CheckPermission` never
sees these routes — its own `label.permission:` middleware enforces
`label.view` (read/print data) and `label.manage` (settings writes);
admins bypass; unauthenticated → 401, denied → the generic
"You do not have permission to perform this action." 403.

### Print Labels tab

| Guard/error | Trigger | Result |
|---|---|---|
| Empty queue | print with no products | "Add at least one product with a label quantity first." |
| Popup blocked | `window.open` returns null | "Popup blocked — allow popups for this site to print labels." — the only true blocker in the print path |
| Settings load | `GET labels/api/settings` fails | "Failed to load label settings" |
| Prefill loads | queued purchase/GRN/products fetch fails | "Failed to load purchase items" / "GRN items" / "queued products" |
| `meta` load | `labels/api/meta` fails | silent — barcode types fall back to CODE128 |

Print itself is a rendered popup document — no server-side print
request exists, so there are no print-time 4xxs.

### Barcode Settings tab — 422 validation

| Field | Rule |
|---|---|
| `name` | required, ≤255 |
| `width` / `height` | required numeric 0.1–20" |
| `paper_width` / `paper_height` | nullable numeric 0.1–50" — null on continuous feed |
| `top_margin`/`left_margin`/`row_distance`/`col_distance` | nullable numeric 0–5" |
| `stickers_in_one_row` | nullable integer 1–20 |
| `barcode_type` | must be in `BARCODE_TYPES` |
| `description` ≤1000; `is_continuous`/`is_default` boolean | — |

The settings page is the one lookup-style screen that **renders field
errors**: the toast appends the first `errors` payload line to the
server message. Other failures: "Failed to load label settings",
"Failed to set default", "Failed to delete label setting".

### Non-error behaviors

- `setAsDefault` atomically demotes the previous default — no error,
  always one default.
- Settings deletes are unconditional hard deletes — deleting the
  default leaves no default; `meta` then falls back to CODE128.
- `company_id`/`created_by` stamped server-side on create.
- Label qty from a PO prefill uses **received** qty (falling back to
  ordered); GRN prefill uses `quantity_received` — never an error when
  either is zero, the row just carries `qty: 0`.

## API endpoints (`labels/api/*`)

| Endpoint | Purpose |
|---|---|
| `GET settings` · `POST/PUT/DELETE settings/{id}` · `POST settings/{id}/default` | Presets (`.view` / `.manage`) |
| `GET meta` | Company name + currency for labels |
| `GET products/search` (`?query=` / `?ids[]=`) | Product picker + queue ids |
| `GET purchases/search` · `GET purchases/{id}/items` | PO prefill |
| `GET grns/{id}/items` | GRN prefill |

## Related pages

[Products](products.md) (Print Labels row action, barcode/symbology
fields) · [Purchases](purchases.md) (label items from a received GRN).
