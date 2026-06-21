<?php

/**
 * Plugin Name: ERPGulf WooCommerce Product Importer
 * Description: Import ERPNext Data Import CSV into WooCommerce. Matches by SKU — updates if exists, creates if not.
 * Version:     1.0.0
 * Author:      ERPGulf
 *
 * Install:
 *   mkdir /var/www/woocommerce/wp-content/plugins/erpgulf-woo-import
 *   Copy this file there, then:
 *   wp plugin activate erpgulf-woo-import --path=/var/www/woocommerce
 *   Access: WP Admin → ERPGulf Import
 */
if (!defined('ABSPATH'))
    exit;

// ── Admin menu ────────────────────────────────────────────────────────────────
add_action('admin_menu', function () {
    add_menu_page(
        'ERPGulf Importer',
        'ERPGulf Import',
        'manage_woocommerce',
        'erpgulf-import',
        'erpgulf_import_page',
        'dashicons-upload',
        57
    );
});

// ── Column map ────────────────────────────────────────────────────────────────
// Maps ERPNext CSV fieldname → how we use it in WooCommerce
// These are the API field names from row 3 of the CSV
define('ERPGULF_FIELD_MAP', [
    'name' => 'sku',
    'item_name' => 'post_title',
    'custom_woo_name__arabic' => 'post_title',  // preferred over item_name
    'custom_woo__short_description' => 'post_excerpt',
    'custom_woo_description' => 'post_content',
    'standard_rate' => '_regular_price',
    'custom_woo_image_url' => '_woo_image_url',
    'brand' => 'manufacturer_brand',
    'manufacturer_part_no' => '_sku_alt',
    'custom_vin_required' => 'mark_spare_part',
    'custom_shipping_class' => '_shipping_class',
    'disabled' => '_disabled',
    'woocommerce_id' => '_woocommerce_id_ref',  // reference only
]);

// ── CSV Parser ────────────────────────────────────────────────────────────────

/**
 * Parse the ERPNext Data Import CSV into structured product records.
 *
 * Format:
 *   Row 0: section headers  (Item, ~, Compatibility, custom_compatibility, ...)
 *   Row 1: field labels
 *   Row 2: field API names  ← we use this row as the column key map
 *   Row 3: required flags
 *   Row 4+: data rows
 *
 * Returns array of product records, each with:
 *   [
 *     'fields'        => [ fieldname => value, ... ],   // main item fields
 *     'compatibility' => [ [ brand, model, years, fuel, engine_size, bodytype ], ... ],
 *     'offer_cats'    => [ name, ... ],
 *     'woo_servers'   => [ [ woocommerce_server, woocommerce_id, enabled ], ... ],
 *   ]
 */
// Strip surrounding quotes and whitespace from any CSV cell value
function erpgulf_clean_cell($val)
{
    $val = trim((string) ($val ?? ''));
    if (strlen($val) >= 2 && $val[0] === '"' && $val[strlen($val) - 1] === '"') {
        $val = substr($val, 1, -1);
    }
    if (strlen($val) >= 2 && $val[0] === "'" && $val[strlen($val) - 1] === "'") {
        $val = substr($val, 1, -1);
    }
    return trim($val);
}

function erpgulf_parse_csv($filepath)
{
    $handle = fopen($filepath, 'r');
    if (!$handle)
        return ['error' => 'Cannot open file.'];

    // Strip UTF-8 BOM if present
    $bom = fread($handle, 3);
    if ($bom !== "\u{FEFF}")
        rewind($handle);

    $all_rows = [];
    while (($row = fgetcsv($handle)) !== false) {
        // Clean every cell on read — strips stray quotes and whitespace
        $all_rows[] = array_map('erpgulf_clean_cell', $row);
    }
    fclose($handle);

    if (count($all_rows) < 5)
        return ['error' => 'CSV has fewer than 5 rows — invalid format.'];

    // ── Parse section boundaries from row 0 ──────────────────────────────────
    $section_row = $all_rows[0];
    $fieldname_row = $all_rows[2];  // API field names

    $sections = [];
    $current_section = 'main';
    $current_child = '';
    $section_start = 0;

    for ($col = 0; $col < count($section_row); $col++) {
        $val = trim($section_row[$col]);
        if ($val === '~') {
            // Next cols define the child section
            $section_name = trim($section_row[$col + 1] ?? '');
            $section_field = trim($section_row[$col + 2] ?? '');
            // Record where previous section ends
            $sections[$current_section]['end'] = $col - 1;
            // Start new section
            $current_section = $section_field ?: $section_name;
            $sections[$current_section] = [
                'label' => $section_name,
                'field' => $section_field,
                'start' => $col + 1,
                'end' => count($section_row) - 1,  // will be overwritten if another ~ found
            ];
        }
    }
    // main section ends just before first ~
    if (!isset($sections['main']['start'])) {
        $sections['main'] = ['start' => 0, 'end' => count($section_row) - 1];
    }

    // Find main section end = index of first ~ minus 1
    $first_tilde = array_search('~', $section_row);
    if ($first_tilde !== false) {
        $sections['main']['end'] = $first_tilde - 1;
    }

    // ── Build column index maps per section ──────────────────────────────────
    // main: col_index => fieldname
    $main_col_map = [];
    $main_start = $sections['main']['start'] ?? 0;
    $main_end = $sections['main']['end'] ?? count($fieldname_row) - 1;
    for ($col = $main_start; $col <= $main_end; $col++) {
        $fn = trim($fieldname_row[$col] ?? '');
        if ($fn && $fn !== '~') {
            $main_col_map[$col] = $fn;
        }
    }

    // child sections
    $child_maps = [];
    foreach ($sections as $sec_key => $sec) {
        if ($sec_key === 'main')
            continue;
        $map = [];
        for ($col = $sec['start']; $col <= $sec['end']; $col++) {
            $fn = trim($fieldname_row[$col] ?? '');
            if ($fn && $fn !== '~') {
                $map[$col] = $fn;
            }
        }
        $child_maps[$sec_key] = ['map' => $map, 'label' => $sec['label']];
    }

    // ── Parse data rows ───────────────────────────────────────────────────────
    // ERPNext CSV structure (confirmed from real file):
    //   Row 0: section headers  (Item, ~, Compatibility...)
    //   Row 1: field labels     (ID, Item Name...)
    //   Row 2: API field names  (name, item_name...)
    //   Row 3: required flags   (Yes, No...)
    //   Row 4: data types       (Data, Link, Int...)   ← extra row
    //   Row 5: validation hints (Valid Item Group...)   ← extra row, may be blank
    //   Row 6: blank row
    //   Row 7: first real data row  ← actual products start here
    //
    // Strategy: scan from row 3, skip any row where col 0 is a known
    // meta keyword, blank, or starts with "Valid ". Stop at first real data row.
    $header_keywords = [
        'Item',
        'ID',
        'Yes',
        'No',
        'NaN',
        'Required',
        '',
        'Data',
        'Link',
        'Int',
        'Float',
        'Check',
        'Select',
        'Text',
        'Small Text',
        'Long Text',
        'Date',
        'Datetime',
        'Currency',
        'Read Only',
        'Table',
    ];
    $data_start_row = 4;  // safe default
    for ($r = 3; $r < min(15, count($all_rows)); $r++) {
        $col0 = trim($all_rows[$r][0] ?? '');
        // Skip: blank, known meta keyword, or validation hint (starts with "Valid ")
        if ($col0 === '' || in_array($col0, $header_keywords, true) || strpos($col0, 'Valid ') === 0) {
            $data_start_row = $r + 1;
        } else {
            break;  // found first real data row
        }
    }

    $products = [];
    $current = null;

    for ($r = $data_start_row; $r < count($all_rows); $r++) {
        $row = $all_rows[$r];

        // Detect if this is a main row (has a value in the SKU / name column)
        $sku_col = array_search('name', $main_col_map);
        $sku_val = erpgulf_clean_cell($row[$sku_col] ?? '');

        $is_main_row = $sku_val !== '';

        if ($is_main_row) {
            // Save previous product
            if ($current !== null) {
                $products[] = $current;
            }
            // Start new product
            $current = [
                'fields' => [],
                'compatibility' => [],
                'offer_cats' => [],
                'woo_servers' => [],
            ];
            // Read main fields
            foreach ($main_col_map as $col => $fn) {
                $current['fields'][$fn] = trim($row[$col] ?? '');
            }
        }

        if ($current === null)
            continue;

        // Read child section data for this row
        foreach ($child_maps as $sec_key => $sec_info) {
            $map = $sec_info['map'];
            if (empty($map))
                continue;

            // Check if this row has any data in this section
            $has_data = false;
            foreach ($map as $col => $fn) {
                if (trim($row[$col] ?? '') !== '') {
                    $has_data = true;
                    break;
                }
            }
            if (!$has_data)
                continue;

            // Read child row data
            $child = [];
            foreach ($map as $col => $fn) {
                $child[$fn] = trim($row[$col] ?? '');
            }

            // Route to correct child array
            if (strpos($sec_key, 'custom_compatibility') !== false || $sec_info['label'] === 'Compatibility') {
                $current['compatibility'][] = $child;
            } elseif (strpos($sec_key, 'offer') !== false) {
                if (!empty($child['offer_name'])) {
                    $current['offer_cats'][] = $child['offer_name'];
                }
            } elseif (strpos($sec_key, 'woocommerce') !== false) {
                $current['woo_servers'][] = $child;
            }
        }
    }

    // Save last product
    if ($current !== null) {
        $products[] = $current;
    }

    return $products;
}

// ── Product upsert ────────────────────────────────────────────────────────────

function erpgulf_upsert_product($record)
{
    $fields = $record['fields'];
    // Clean SKU — strip any quotes that survived parsing
    $sku = erpgulf_clean_cell($fields['name'] ?? '');

    if (!$sku)
        return ['status' => 'skipped', 'reason' => 'No SKU'];

    // ── Find existing product by SKU ──────────────────────────────────────────
    $existing_id = wc_get_product_id_by_sku($sku);
    $is_update = $existing_id > 0;

    if ($is_update) {
        $product = wc_get_product($existing_id);
        if (!$product)
            return ['status' => 'error', 'reason' => "Product ID $existing_id not found"];
    } else {
        $product = new WC_Product_Simple();
    }

    // ── Core post fields ──────────────────────────────────────────────────────
    // Prefer Arabic name, fall back to item_name
    $title = $fields['custom_woo_name__arabic'] ?: ($fields['item_name'] ?? '');
    if ($title)
        $product->set_name($title);

    $short_desc = $fields['custom_woo__short_description'] ?? '';
    if ($short_desc)
        $product->set_short_description($short_desc);

    $description = $fields['custom_woo_description'] ?? '';
    if ($description)
        $product->set_description($description);

    // ── SKU ───────────────────────────────────────────────────────────────────
    $product->set_sku($sku);

    // ── Price ─────────────────────────────────────────────────────────────────
    $price = $fields['standard_rate'] ?? '';
    if ($price !== '' && is_numeric($price)) {
        $product->set_regular_price($price);
        $product->set_price($price);
    }

    // ── Status ────────────────────────────────────────────────────────────────
    $disabled = $fields['disabled'] ?? '0';
    $product->set_status($disabled == '1' ? 'draft' : 'publish');

    // ── Save product to get/confirm post ID ───────────────────────────────────
    $post_id = $product->save();
    if (!$post_id)
        return ['status' => 'error', 'reason' => 'Product save failed'];

    // ── Meta fields ───────────────────────────────────────────────────────────
    $meta_map = [
        'manufacturer_brand' => 'manufacturer_brand',
        'custom_vin_required' => 'mark_spare_part',
        'custom_shipping_class' => '_shipping_class',
        'custom_woo_image_url' => 'custom_woo_image_url',
        'custom_disable_sync' => 'custom_disable_sync',
        'custom_universal' => 'universal_product',
        'custom_verified' => 'custom_verified',
        'brand' => 'manufacturer_brand',  // fallback
        'woocommerce_id' => '_woocommerce_id_erp',  // ERP reference
    ];

    foreach ($meta_map as $csv_field => $meta_key) {
        $val = $fields[$csv_field] ?? '';
        if ($val !== '') {
            update_post_meta($post_id, $meta_key, $val);
        }
    }

    // ACF field reference keys (needed for ACF to recognise the meta)
    update_post_meta($post_id, '_manufacturer_brand', 'field_69ce4ef9cd32d');

    // ── Image ─────────────────────────────────────────────────────────────────
    $image_url = $fields['custom_woo_image_url'] ?? '';
    if ($image_url) {
        // Store as meta — actual attachment handled separately if needed
        update_post_meta($post_id, 'custom_woo_image_url', $image_url);
    }

    // ── Categories ────────────────────────────────────────────────────────────
    $cat_str = $fields['item_group'] ?? ($fields['custom_categories'] ?? '');
    if ($cat_str) {
        $cat_names = array_filter(array_map('trim', explode('|', $cat_str)));
        $cat_ids = [];
        foreach ($cat_names as $cat_name) {
            $term = get_term_by('name', $cat_name, 'product_cat');
            if (!$term) {
                $term = wp_insert_term($cat_name, 'product_cat');
                if (!is_wp_error($term)) {
                    $cat_ids[] = $term['term_id'];
                }
            } else {
                $cat_ids[] = $term->term_id;
            }
        }
        if ($cat_ids) {
            wp_set_post_terms($post_id, $cat_ids, 'product_cat');
        }
    }

    // ── Offer categories ──────────────────────────────────────────────────────
    if (!empty($record['offer_cats'])) {
        $offer_ids = [];
        foreach ($record['offer_cats'] as $offer_name) {
            $term = get_term_by('name', $offer_name, 'offer_category');
            if ($term) {
                $offer_ids[] = $term->term_id;
            }
        }
        if ($offer_ids) {
            wp_set_post_terms($post_id, $offer_ids, 'offer_category');
        }
    }

    // ── Compatibility — always full replace ───────────────────────────────────
    if (!empty($record['compatibility'])) {
        $compat_rows = $record['compatibility'];
        $count = count($compat_rows);

        // Delete all existing ACF repeater rows
        $existing_count = (int) get_post_meta($post_id, 'add_compactable_details', true);
        for ($i = 0; $i < $existing_count; $i++) {
            delete_post_meta($post_id, "add_compactable_details_{$i}_brand");
            delete_post_meta($post_id, "add_compactable_details_{$i}_model");
            delete_post_meta($post_id, "add_compactable_details_{$i}_years");
            delete_post_meta($post_id, "add_compactable_details_{$i}_variant");
            delete_post_meta($post_id, "add_compactable_details_{$i}_engine_size");
            delete_post_meta($post_id, "add_compactable_details_{$i}_bodytype");
        }

        // Write new rows
        foreach ($compat_rows as $i => $row) {
            update_post_meta($post_id, "add_compactable_details_{$i}_brand", $row['brand'] ?? '');
            update_post_meta($post_id, "add_compactable_details_{$i}_model", $row['model'] ?? '');
            update_post_meta($post_id, "add_compactable_details_{$i}_years", $row['years'] ?? '');
            update_post_meta($post_id, "add_compactable_details_{$i}_variant", $row['fuel'] ?? '');
            update_post_meta($post_id, "add_compactable_details_{$i}_engine_size", $row['engine_size'] ?? '');
            update_post_meta($post_id, "add_compactable_details_{$i}_bodytype", $row['bodytype'] ?? '');
        }

        // Update row count + ACF field reference
        update_post_meta($post_id, 'add_compactable_details', $count);
        update_post_meta($post_id, '_add_compactable_details', 'field_68e38a56a4d82');
    }

    return [
        'status' => $is_update ? 'updated' : 'created',
        'post_id' => $post_id,
        'sku' => $sku,
        'title' => $title,
        'compat' => count($record['compatibility']),
    ];
}

// ── AJAX: Upload & parse (returns preview + session key) ─────────────────────
add_action('wp_ajax_erpgulf_import_upload', function () {
    check_ajax_referer('erpgulf_import_nonce', 'nonce');
    if (!current_user_can('manage_woocommerce'))
        wp_send_json_error('Unauthorised');

    if (empty($_FILES['csv_file']))
        wp_send_json_error('No file uploaded.');

    $file = $_FILES['csv_file'];
    if ($file['error'] !== UPLOAD_ERR_OK)
        wp_send_json_error('Upload error: ' . $file['error']);

    // Validate extension
    $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    if ($ext !== 'csv')
        wp_send_json_error('File must be a .csv');

    // Save to uploads
    $upload_dir = wp_upload_dir();
    $key = 'erpgulf_imp_' . bin2hex(random_bytes(8));
    $dest = $upload_dir['basedir'] . '/' . $key . '.csv';

    if (!move_uploaded_file($file['tmp_name'], $dest)) {
        wp_send_json_error('Failed to save uploaded file.');
    }

    // Parse CSV
    $products = erpgulf_parse_csv($dest);

    if (isset($products['error'])) {
        wp_send_json_error($products['error']);
    }

    // Store parsed data as transient
    set_transient($key, $products, HOUR_IN_SECONDS);

    // Build preview summary
    $total = count($products);
    $with_compat = count(array_filter($products, fn($p) => !empty($p['compatibility'])));
    $compat_rows = array_sum(array_map(fn($p) => count($p['compatibility']), $products));

    // Check how many already exist by SKU
    $existing = 0;
    foreach ($products as $p) {
        $sku = $p['fields']['name'] ?? '';
        if ($sku && wc_get_product_id_by_sku($sku))
            $existing++;
    }

    wp_send_json_success([
        'key' => $key,
        'total' => $total,
        'existing' => $existing,
        'new' => $total - $existing,
        'with_compat' => $with_compat,
        'compat_rows' => $compat_rows,
        'preview' => array_slice(array_map(function ($p) {
            return [
                'sku' => $p['fields']['name'] ?? '',
                'title' => $p['fields']['custom_woo_name__arabic'] ?: ($p['fields']['item_name'] ?? ''),
                'compat' => count($p['compatibility']),
                'offer' => count($p['offer_cats']),
            ];
        }, $products), 0, 5),  // first 5 rows preview
    ]);
});

// ── AJAX: Import batch ────────────────────────────────────────────────────────
add_action('wp_ajax_erpgulf_import_batch', function () {
    check_ajax_referer('erpgulf_import_nonce', 'nonce');
    if (!current_user_can('manage_woocommerce'))
        wp_send_json_error('Unauthorised');

    $key = sanitize_key($_POST['key'] ?? '');
    $offset = absint($_POST['offset'] ?? 0);
    $batch = absint($_POST['batch'] ?? 50);

    $products = get_transient($key);
    if (!$products)
        wp_send_json_error('Import session expired. Please re-upload the file.');

    $slice = array_slice($products, $offset, $batch);
    $results = ['created' => 0, 'updated' => 0, 'skipped' => 0, 'errors' => []];

    foreach ($slice as $record) {
        $result = erpgulf_upsert_product($record);
        switch ($result['status']) {
            case 'created':
                $results['created']++;
                break;
            case 'updated':
                $results['updated']++;
                break;
            case 'skipped':
                $results['skipped']++;
                break;
            case 'error':
                $results['errors'][] = ($record['fields']['name'] ?? '?') . ': ' . $result['reason'];
                break;
        }
    }

    $done = ($offset + $batch) >= count($products);

    wp_send_json_success([
        'processed' => count($slice),
        'created' => $results['created'],
        'updated' => $results['updated'],
        'skipped' => $results['skipped'],
        'errors' => $results['errors'],
        'done' => $done,
    ]);
});

// ── Admin page ────────────────────────────────────────────────────────────────
function erpgulf_import_page()
{
    $nonce = wp_create_nonce('erpgulf_import_nonce');
    ?>
    <div id="erpgulf-wrap">

        <header class="eg-header">
            <div class="eg-logo">
                <svg width="32" height="32" viewBox="0 0 32 32" fill="none"><rect width="32" height="32" rx="8" fill="#1e40af"/><path d="M16 8v8m0 0l-4-4m4 4l4-4M8 22h16" stroke="white" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"/></svg>
                <span>ERPGulf</span>
            </div>
            <h1>Product Importer</h1>
            <p class="eg-subtitle">Import ERPNext Data Import CSV → WooCommerce. Matches by SKU — updates if exists, creates if not.</p>
        </header>

        <div class="eg-body">

            <!-- ── Upload panel ── -->
            <section class="eg-card" id="eg-upload-panel">
                <h2><span class="eg-dot"></span> Step 1 — Upload CSV</h2>
                <p class="eg-hint">Upload the CSV exported from the ERPNext Data Import format (same format as ERPGulf Exporter output).</p>

                <div class="eg-upload-zone" id="eg-drop-zone">
                    <svg width="40" height="40" fill="none" viewBox="0 0 24 24"><path d="M12 3v13m0 0l-4-4m4 4l4-4" stroke="#94a3b8" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/><path d="M5 20h14" stroke="#94a3b8" stroke-width="1.5" stroke-linecap="round"/></svg>
                    <p>Drag & drop your CSV here, or <label for="eg-file-input" class="eg-file-label">browse</label></p>
                    <input type="file" id="eg-file-input" accept=".csv" style="display:none;">
                    <p id="eg-file-name" class="eg-file-name"></p>
                </div>

                <div class="eg-actions" style="margin-top:20px;">
                    <button id="eg-upload-btn" class="eg-btn eg-btn-primary" disabled>
                        <svg width="16" height="16" fill="none" viewBox="0 0 24 24"><path d="M21 15v4a2 2 0 01-2 2H5a2 2 0 01-2-2v-4M17 8l-5-5-5 5M12 3v13" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>
                        Upload & Analyse
                    </button>
                </div>
                <div id="eg-upload-status" style="display:none;" class="eg-count-result"></div>
            </section>

            <!-- ── Preview panel ── -->
            <section class="eg-card" id="eg-preview-panel" style="display:none;">
                <h2><span class="eg-dot"></span> Step 2 — Preview</h2>

                <div class="eg-stats" id="eg-stats"></div>

                <table class="eg-preview-table" id="eg-preview-table">
                    <thead>
                        <tr>
                            <th>SKU</th>
                            <th>Product Name</th>
                            <th>Compat Rows</th>
                            <th>Offer Cats</th>
                            <th>Action</th>
                        </tr>
                    </thead>
                    <tbody id="eg-preview-body"></tbody>
                </table>
                <p class="eg-hint" id="eg-preview-note"></p>

                <div class="eg-actions" style="margin-top:20px;">
                    <button id="eg-import-btn" class="eg-btn eg-btn-primary">
                        <svg width="16" height="16" fill="none" viewBox="0 0 24 24"><path d="M5 12h14M12 5l7 7-7 7" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>
                        Start Import
                    </button>
                    <button id="eg-cancel-btn" class="eg-btn eg-btn-secondary">Cancel</button>
                </div>
            </section>

            <!-- ── Progress panel ── -->
            <section class="eg-card" id="eg-progress-panel" style="display:none;">
                <h2><span class="eg-dot eg-dot-active"></span> Step 3 — Importing</h2>

                <div class="eg-progress-meta">
                    <span id="eg-prog-label">Preparing…</span>
                    <span id="eg-prog-count">0 / 0</span>
                </div>
                <div class="eg-progress-track">
                    <div class="eg-progress-bar" id="eg-progress-bar"></div>
                </div>

                <div id="eg-log" class="eg-log"></div>

                <div class="eg-actions" id="eg-stop-row">
                    <button id="eg-stop-btn" class="eg-btn eg-btn-danger">
                        <svg width="16" height="16" fill="none" viewBox="0 0 24 24"><rect x="6" y="6" width="12" height="12" rx="2" stroke="currentColor" stroke-width="2"/></svg>
                        Stop Import
                    </button>
                </div>

                <div id="eg-done-row" style="display:none;">
                    <div class="eg-result-box" id="eg-result-box"></div>
                    <div class="eg-actions" style="margin-top:16px;">
                        <button id="eg-new-import-btn" class="eg-btn eg-btn-secondary">New Import</button>
                    </div>
                </div>
            </section>

        </div>
    </div>

    <script>
    (function($){
        const NONCE  = '<?php echo esc_js($nonce); ?>';
        const AJAX   = '<?php echo esc_js(admin_url('admin-ajax.php')); ?>';
        const BATCH  = 50;

        let importKey   = '';
        let totalItems  = 0;
        let processed   = 0;
        let running     = false;
        let totals      = { created: 0, updated: 0, skipped: 0, errors: [] };

        // ── File selection ────────────────────────────────────────────────────
        let selectedFile = null;

        $('#eg-file-input').on('change', function(){
            selectedFile = this.files[0];
            if(selectedFile){
                $('#eg-file-name').text(selectedFile.name);
                $('#eg-upload-btn').prop('disabled', false);
            }
        });

        // Drag & drop
        const dropZone = document.getElementById('eg-drop-zone');
        dropZone.addEventListener('dragover', e => { e.preventDefault(); dropZone.classList.add('eg-drag-over'); });
        dropZone.addEventListener('dragleave', () => dropZone.classList.remove('eg-drag-over'));
        dropZone.addEventListener('drop', e => {
            e.preventDefault();
            dropZone.classList.remove('eg-drag-over');
            const file = e.dataTransfer.files[0];
            if(file && file.name.endsWith('.csv')){
                selectedFile = file;
                $('#eg-file-name').text(file.name);
                $('#eg-upload-btn').prop('disabled', false);
            }
        });

        // ── Upload & analyse ──────────────────────────────────────────────────
        $('#eg-upload-btn').on('click', function(){
            if(!selectedFile) return;
            const $btn = $(this).prop('disabled', true).text('Uploading…');
            $('#eg-upload-status').hide();

            const fd = new FormData();
            fd.append('action', 'erpgulf_import_upload');
            fd.append('nonce', NONCE);
            fd.append('csv_file', selectedFile);

            $.ajax({ url: AJAX, type: 'POST', data: fd, processData: false, contentType: false })
            .done(function(r){
                if(!r.success){
                    $('#eg-upload-status').html('<span class="eg-error">❌ ' + (r.data||'Error') + '</span>').show();
                    return;
                }
                const d = r.data;
                importKey  = d.key;
                totalItems = d.total;

                // Stats
                $('#eg-stats').html(
                    '<div class="eg-stat"><span>' + d.total + '</span><label>Total Products</label></div>' +
                    '<div class="eg-stat eg-stat-green"><span>' + d.new + '</span><label>New (will create)</label></div>' +
                    '<div class="eg-stat eg-stat-blue"><span>' + d.existing + '</span><label>Existing (will update)</label></div>' +
                    '<div class="eg-stat"><span>' + d.compat_rows + '</span><label>Compatibility Rows</label></div>'
                );

                // Preview table
                const tbody = $('#eg-preview-body').empty();
                d.preview.forEach(function(row){
                    const existing = row.sku ? '?' : '';
                    tbody.append(
                        '<tr>' +
                        '<td><code>' + row.sku + '</code></td>' +
                        '<td>' + row.title + '</td>' +
                        '<td>' + row.compat + '</td>' +
                        '<td>' + row.offer + '</td>' +
                        '<td><span class="eg-badge">' + (row.sku ? 'Check' : 'New') + '</span></td>' +
                        '</tr>'
                    );
                });
                $('#eg-preview-note').text('Showing first ' + Math.min(5, d.total) + ' of ' + d.total + ' products.');

                $('#eg-upload-panel').addClass('eg-dimmed');
                $('#eg-preview-panel').show();
            })
            .fail(function(){ $('#eg-upload-status').html('<span class="eg-error">❌ Upload failed.</span>').show(); })
            .always(function(){ $btn.prop('disabled', false).html('<svg width="16" height="16" fill="none" viewBox="0 0 24 24"><path d="M21 15v4a2 2 0 01-2 2H5a2 2 0 01-2-2v-4M17 8l-5-5-5 5M12 3v13" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg> Upload & Analyse'); });
        });

        // ── Cancel ────────────────────────────────────────────────────────────
        $('#eg-cancel-btn').on('click', function(){
            $('#eg-preview-panel').hide();
            $('#eg-upload-panel').removeClass('eg-dimmed');
        });

        // ── Start import ──────────────────────────────────────────────────────
        $('#eg-import-btn').on('click', function(){
            if(running) return;
            running   = true;
            processed = 0;
            totals    = { created: 0, updated: 0, skipped: 0, errors: [] };

            $('#eg-preview-panel').addClass('eg-dimmed');
            $('#eg-progress-panel').show();
            $('#eg-stop-row').show();
            $('#eg-done-row').hide();
            $('#eg-log').empty();
            setProgress(0, totalItems, 'Starting…');

            log('Starting import of ' + totalItems + ' products…');
            runBatch(0);
        });

        function runBatch(offset){
            if(!running) return;

            $.post(AJAX, { action: 'erpgulf_import_batch', nonce: NONCE, key: importKey, offset: offset, batch: BATCH })
            .done(function(r){
                if(!running) return;
                if(!r.success){ return abort(r.data || 'Batch error.'); }

                processed   += r.data.processed;
                totals.created += r.data.created;
                totals.updated += r.data.updated;
                totals.skipped += r.data.skipped;
                totals.errors   = totals.errors.concat(r.data.errors || []);

                log(
                    'Batch done — ' +
                    '✅ Created: ' + r.data.created + '  ' +
                    '🔄 Updated: ' + r.data.updated + '  ' +
                    '⏭ Skipped: ' + r.data.skipped +
                    (r.data.errors.length ? '  ❌ Errors: ' + r.data.errors.length : '')
                );
                setProgress(processed, totalItems, 'Importing…');

                if(r.data.done){ finish(); }
                else { runBatch(offset + BATCH); }
            })
            .fail(function(){ abort('Server error during batch.'); });
        }

        function finish(){
            running = false;
            setProgress(totalItems, totalItems, 'Import complete ✓');
            $('#eg-stop-row').hide();
            showResult();
        }

        function abort(msg){
            running = false;
            log('❌ ' + msg);
            setProgress(processed, totalItems, 'Stopped');
            $('#eg-stop-row').hide();
            showResult();
        }

        function showResult(){
            const errHtml = totals.errors.length
                ? '<div class="eg-errors"><strong>Errors:</strong><ul>' + totals.errors.map(e => '<li>' + e + '</li>').join('') + '</ul></div>'
                : '';
            $('#eg-result-box').html(
                '<div class="eg-result-stats">' +
                '<div class="eg-stat eg-stat-green"><span>' + totals.created + '</span><label>Created</label></div>' +
                '<div class="eg-stat eg-stat-blue"><span>'  + totals.updated + '</span><label>Updated</label></div>' +
                '<div class="eg-stat"><span>'               + totals.skipped + '</span><label>Skipped</label></div>' +
                '<div class="eg-stat eg-stat-red"><span>'  + totals.errors.length + '</span><label>Errors</label></div>' +
                '</div>' + errHtml
            );
            $('#eg-done-row').show();
        }

        // ── Stop ──────────────────────────────────────────────────────────────
        $('#eg-stop-btn').on('click', function(){
            if(!running) return;
            running = false;
            log('⏹ Stopped by user after ' + processed + ' of ' + totalItems + ' products.');
            setProgress(processed, totalItems, 'Stopped');
            $('#eg-stop-row').hide();
            showResult();
        });

        // ── New import ────────────────────────────────────────────────────────
        $('#eg-new-import-btn').on('click', function(){
            running = false;
            processed = 0;
            importKey = '';
            selectedFile = null;
            $('#eg-file-name').text('');
            $('#eg-upload-btn').prop('disabled', true);
            $('#eg-progress-panel').hide();
            $('#eg-preview-panel').hide();
            $('#eg-upload-panel').removeClass('eg-dimmed');
            $('#eg-log').empty();
        });

        // ── Helpers ───────────────────────────────────────────────────────────
        function setProgress(done, total, label){
            const pct = total > 0 ? Math.min(100, Math.round(done / total * 100)) : 0;
            $('#eg-progress-bar').css('width', pct + '%');
            $('#eg-prog-label').text(label);
            $('#eg-prog-count').text(total > 0 ? done + ' / ' + total : '');
        }

        function log(msg){
            const $log = $('#eg-log');
            $log.append('<div class="eg-log-line">' + msg + '</div>');
            $log.scrollTop($log[0].scrollHeight);
        }

    })(jQuery);
    </script>

    <style>
    #erpgulf-wrap * { box-sizing: border-box; }
    #erpgulf-wrap { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif; max-width: 900px; margin: 20px 20px 40px; color: #1a2332; }

    .eg-header { background: linear-gradient(135deg, #1e40af 0%, #1e3a8a 100%); border-radius: 12px; padding: 28px 32px; color: #fff; margin-bottom: 24px; display: flex; flex-direction: column; gap: 6px; }
    .eg-logo { display: flex; align-items: center; gap: 10px; margin-bottom: 4px; }
    .eg-logo span { font-weight: 700; font-size: 13px; letter-spacing: .08em; text-transform: uppercase; opacity: .85; }
    .eg-header h1 { margin: 0; font-size: 22px; font-weight: 700; color: #fff; }
    .eg-subtitle { margin: 0; opacity: .75; font-size: 13px; }

    .eg-card { background: #fff; border: 1px solid #e2e8f0; border-radius: 10px; padding: 24px 28px; margin-bottom: 20px; box-shadow: 0 1px 3px rgba(0,0,0,.06); }
    .eg-card h2 { margin: 0 0 16px; font-size: 15px; font-weight: 600; display: flex; align-items: center; gap: 8px; }
    .eg-dot { width: 8px; height: 8px; border-radius: 50%; background: #cbd5e1; display: inline-block; flex-shrink: 0; }
    .eg-dot-active { background: #1e40af; box-shadow: 0 0 0 3px rgba(30,64,175,.2); }
    .eg-hint { font-size: 13px; color: #64748b; margin: 0 0 16px; }

    /* Upload zone */
    .eg-upload-zone { border: 2px dashed #e2e8f0; border-radius: 10px; padding: 40px 20px; text-align: center; cursor: pointer; transition: all .2s; background: #f8fafc; }
    .eg-upload-zone:hover, .eg-drag-over { border-color: #1e40af; background: #eff6ff; }
    .eg-upload-zone p { margin: 8px 0 0; color: #64748b; font-size: 14px; }
    .eg-file-label { color: #1e40af; cursor: pointer; text-decoration: underline; }
    .eg-file-name { font-weight: 600; color: #1a2332; margin-top: 10px !important; }

    /* Stats */
    .eg-stats { display: flex; gap: 12px; flex-wrap: wrap; margin-bottom: 20px; }
    .eg-result-stats { display: flex; gap: 12px; flex-wrap: wrap; margin-bottom: 16px; }
    .eg-stat { background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; padding: 14px 20px; text-align: center; min-width: 100px; }
    .eg-stat span { display: block; font-size: 28px; font-weight: 700; color: #1a2332; }
    .eg-stat label { font-size: 12px; color: #64748b; font-weight: 500; }
    .eg-stat-green { border-color: #bbf7d0; background: #f0fdf4; }
    .eg-stat-green span { color: #16a34a; }
    .eg-stat-blue { border-color: #bfdbfe; background: #eff6ff; }
    .eg-stat-blue span { color: #1e40af; }
    .eg-stat-red { border-color: #fecaca; background: #fef2f2; }
    .eg-stat-red span { color: #dc2626; }

    /* Preview table */
    .eg-preview-table { width: 100%; border-collapse: collapse; margin-bottom: 8px; font-size: 13px; }
    .eg-preview-table th { background: #f8fafc; padding: 10px 12px; text-align: left; font-weight: 600; color: #64748b; border-bottom: 2px solid #e2e8f0; }
    .eg-preview-table td { padding: 9px 12px; border-bottom: 1px solid #f1f5f9; color: #334155; }
    .eg-preview-table tr:hover td { background: #f8fafc; }
    .eg-preview-table code { background: #f1f5f9; padding: 2px 6px; border-radius: 4px; font-size: 12px; }
    .eg-badge { background: #e2e8f0; color: #475569; padding: 2px 8px; border-radius: 99px; font-size: 11px; font-weight: 600; }

    /* Progress */
    .eg-progress-meta { display: flex; justify-content: space-between; font-size: 13px; color: #64748b; margin-bottom: 10px; }
    #eg-prog-label { font-weight: 600; color: #1a2332; }
    .eg-progress-track { height: 10px; background: #e2e8f0; border-radius: 99px; overflow: hidden; margin-bottom: 20px; }
    .eg-progress-bar { height: 100%; width: 0%; background: linear-gradient(90deg, #1e40af, #3b82f6); border-radius: 99px; transition: width .4s ease; }

    /* Log */
    .eg-log { background: #0f172a; border-radius: 8px; padding: 14px 16px; max-height: 220px; overflow-y: auto; font-family: "SF Mono", monospace; font-size: 12px; color: #94a3b8; margin-bottom: 20px; }
    .eg-log:empty { display: none; }
    .eg-log-line { padding: 3px 0; border-bottom: 1px solid rgba(255,255,255,.04); }

    /* Result */
    .eg-result-box { background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; padding: 20px; }
    .eg-errors { margin-top: 12px; }
    .eg-errors ul { margin: 6px 0 0; padding-left: 18px; font-size: 12px; color: #dc2626; }

    /* Buttons */
    .eg-actions { display: flex; gap: 12px; flex-wrap: wrap; align-items: center; }
    .eg-btn { display: inline-flex; align-items: center; gap: 7px; padding: 9px 18px; border-radius: 7px; font-size: 14px; font-weight: 600; cursor: pointer; border: none; transition: all .15s; text-decoration: none; }
    .eg-btn:disabled { opacity: .5; cursor: not-allowed; }
    .eg-btn-primary   { background: #1e40af; color: #fff; }
    .eg-btn-primary:hover:not(:disabled)   { background: #1e3a8a; color: #fff; }
    .eg-btn-secondary { background: #f1f5f9; color: #334155; border: 1px solid #e2e8f0; }
    .eg-btn-secondary:hover { background: #e2e8f0; }
    .eg-btn-danger    { background: #dc2626; color: #fff; }
    .eg-btn-danger:hover { background: #b91c1c; color: #fff; }

    .eg-count-result { margin-top: 14px; padding: 10px 14px; background: #eff6ff; border: 1px solid #bfdbfe; border-radius: 6px; font-size: 14px; color: #1e40af; }
    .eg-error { color: #dc2626; }
    .eg-dimmed { opacity: .45; pointer-events: none; user-select: none; }
    </style>
    <?php
}
