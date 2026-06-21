# ERPGulf WooCommerce Product Importer

**Version:** 1.0.0  
**Author:** ERPGulf  
**Stack:** WordPress + WooCommerce + ACF + WPML  
**Companion to:** ERPGulf WooCommerce Product Exporter

---

## What It Does

Imports an **ERPNext Data Import CSV** into WooCommerce. For each product row in the CSV:
- **Matches by SKU** — if a product with that SKU already exists, it is **updated**
- **If no match** — a new product is **created**
- **Compatibility rows** are fully replaced (old rows deleted, new rows written from CSV)
- **Offer categories** are synced from the `offer_category` taxonomy
- Runs in AJAX batches of 50 — no timeouts on large files

---

## Installation

```bash
# 1. Create the plugin folder
mkdir /var/www/woocommerce/wp-content/plugins/erpgulf-woo-import

# 2. Copy erpgulf-woo-import.php into that folder (via VS Code / SCP)

# 3. Activate via WP-CLI
wp plugin activate erpgulf-woo-import --path=/var/www/woocommerce

# 4. Access in WP Admin → ERPGulf Import (left sidebar)
```

---

## How to Use

The import is a 3-step process inside the admin UI.

### Step 1 — Upload CSV
- Drag & drop your CSV file onto the upload zone, or click **Browse**
- File must be `.csv` in ERPNext Data Import format
- Click **Upload & Analyse**

### Step 2 — Preview
Before importing, the plugin shows you:

| Stat | Description |
|---|---|
| Total Products | Number of product rows found in the CSV |
| New (will create) | Products whose SKU does not exist in WooCommerce |
| Existing (will update) | Products whose SKU already exists |
| Compatibility Rows | Total compatibility entries across all products |

A preview table shows the first 5 products with their SKU, name, compatibility row count, and offer category count.

Click **Start Import** to proceed or **Cancel** to go back.

### Step 3 — Import
- Progress bar shows live batch progress
- Log window shows per-batch results: Created / Updated / Skipped / Errors
- **Stop Import** button halts after the current batch — partial results are shown
- When complete, a summary box shows total Created / Updated / Skipped / Errors

---

## CSV Format Expected

The plugin reads the **ERPNext Data Import CSV** format — the same format produced by the **ERPGulf WooCommerce Product Exporter**.

### Header rows (automatically detected and skipped)

| Row | Content |
|---|---|
| Row 0 | Section headers: `Item`, `~`, `Compatibility`, `custom_compatibility`... |
| Row 1 | Field labels: `ID`, `Item Name`, `Brand`... |
| Row 2 | API field names: `name`, `item_name`, `brand`... |
| Row 3 | Required flags: `Yes`, `No`... |
| Row 4 | Data types: `Data`, `Link`, `Int`... |
| Row 5 | Validation hints: `Valid Item Group`... (may be blank) |
| Row 6 | Blank row |
| Row 7+ | **Product data starts here** |

> The parser automatically detects where data starts — it skips any row where the first column is blank, a known meta keyword (`Data`, `Link`, `Yes`, `No`, etc.), or a validation hint (`Valid ...`).

### Data row structure (per product)

```
[Main row]         — all product fields (SKU, name, price, brand, etc.)
[Compat row 1]     — compatibility child row (brand, model, years, fuel, engine_size)
[Compat row 2]     — ...repeat for each compatibility entry
[Offer cat row]    — offer_category child row
[WooCommerce row]  — woocommerce_servers child row (ignored on import)
```

Child rows have an empty first column — the parser groups them under the last seen main row.

---

## What Gets Imported

### Product fields

| CSV Field | WooCommerce Field |
|---|---|
| `name` | SKU (`_sku`) — **primary match key** |
| `custom_woo_name__arabic` | Product title (preferred) |
| `item_name` | Product title (fallback if Arabic name empty) |
| `custom_woo__short_description` | Short description |
| `custom_woo_description` | Full description |
| `standard_rate` | Regular price |
| `disabled` | Post status (`1` = draft, `0` = publish) |
| `brand` / `manufacturer_brand` | `manufacturer_brand` meta |
| `custom_vin_required` | `mark_spare_part` meta |
| `custom_woo_image_url` | `custom_woo_image_url` meta |
| `custom_shipping_class` | `_shipping_class` meta |
| `custom_disable_sync` | `custom_disable_sync` meta |
| `item_group` / `custom_categories` | WooCommerce product categories |

### Compatibility (`custom_compatibility`)

Full replace on every import — existing ACF repeater rows are deleted and rewritten:

| CSV Column | ACF Meta Key |
|---|---|
| `brand` | `add_compactable_details_{N}_brand` |
| `model` | `add_compactable_details_{N}_model` |
| `years` | `add_compactable_details_{N}_years` |
| `fuel` | `add_compactable_details_{N}_variant` |
| `engine_size` | `add_compactable_details_{N}_engine_size` |
| `bodytype` | `add_compactable_details_{N}_bodytype` |

Row count is stored in `add_compactable_details` and ACF field reference `_add_compactable_details` = `field_68e38a56a4d82`.

### Offer Categories (`custom_offer_categories`)

Matched by name against the `offer_category` taxonomy. If the term exists it is assigned; if not found it is skipped (offer categories are not auto-created).

### WooCommerce Server rows

Ignored during import — these are for ERPNext reference only.

---

## SKU Matching Rules

1. The `name` column from the CSV is used as the SKU
2. Surrounding quotes are stripped automatically (e.g. `"A I 0015 000003"` → `A I 0015 000003`)
3. `wc_get_product_id_by_sku()` is used for lookup — exact match only
4. If no product found → **create**
5. If product found → **update**

---

## Updating the Plugin

```bash
# Backup
cp /var/www/woocommerce/wp-content/plugins/erpgulf-woo-import/erpgulf-woo-import.php \
   /var/www/woocommerce/wp-content/plugins/erpgulf-woo-import/erpgulf-woo-import.php.bak

# Then paste the new file via VS Code
```

No restart needed after updating.

---

## Troubleshooting

**Preview shows `Data` as a product row**  
→ The parser is reading a header row as data. Update to the latest version — the parser now auto-detects the data start row by skipping all `Data`, `Link`, blank, and `Valid ...` rows.

**SKU shows with quotes in preview (`"A I 0015 000003"`)**  
→ Update to the latest version — `erpgulf_clean_cell()` now strips surrounding quotes on every cell read.

**Product shows as New but already exists**  
→ Check the SKU matches exactly (case-sensitive, spaces included). Run:
```bash
wp post list --post_type=product --meta_key=_sku --meta_value="A I 0015 000003" \
  --path=/var/www/woocommerce --field=ID 2>/dev/null
```

**Compatibility not updating**  
→ Verify the CSV has compatibility child rows (rows with empty first column below the product row). Check the column fieldnames row contains `brand`, `model`, `years`, `fuel`, `engine_size`.

**Import session expired**  
→ Transient TTL is 1 hour. Re-upload the file and start again. For very large files, import in batches using the Limit/Offset filters in the Exporter.

**Offer categories not assigned**  
→ The `offer_category` taxonomy term must already exist in WooCommerce. The importer does not create new offer categories — only assigns existing ones by name.

---

## File Structure

```
erpgulf-woo-import/
└── erpgulf-woo-import.php    ← entire plugin in one file
```

No dependencies. No paid plugins required. No database tables created.

---

## Related Plugin

| Plugin | Purpose |
|---|---|
| **ERPGulf WooCommerce Product Exporter** | Exports WooCommerce products → ERPNext Data Import CSV |
| **ERPGulf WooCommerce Product Importer** | Imports ERPNext Data Import CSV → WooCommerce (this plugin) |

Typical workflow:
```
ERPNext → Export CSV (Exporter) → Edit in Excel → Import CSV (Importer) → WooCommerce
```