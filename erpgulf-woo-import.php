<?php

/**
 * Plugin Name: ERPGulf WooCommerce Product Importer
 * Description: Import ERPNext Data Import CSV into WooCommerce. Matches by SKU.
 * Version:     3.2.0
 * Author:      ERPGulf
 */
if (!defined('ABSPATH'))
    exit;

add_action('admin_menu', function () {
    add_menu_page('ERPGulf Importer', 'ERPGulf Import', 'manage_woocommerce',
        'erpgulf-import', 'erpgulf_import_page', 'dashicons-upload', 57);
});

// ── Cell cleaner ──────────────────────────────────────────────────────────────
function erpgulf_clean_cell($val)
{
    $val = trim((string) ($val ?? ''));
    // Strip Excel =\"...\" formula wrapper (e.g. years stored as =\"2015,2016,2017\")
    if (strlen($val) >= 3 && substr($val, 0, 2) === '="' && $val[strlen($val) - 1] === '"')
        $val = substr($val, 2, -1);
    if (strlen($val) >= 2 && $val[0] === '"' && $val[strlen($val) - 1] === '"')
        $val = substr($val, 1, -1);
    if (strlen($val) >= 2 && $val[0] === "'" && $val[strlen($val) - 1] === "'")
        $val = substr($val, 1, -1);
    return trim($val);
}

// ── String normalizer ─────────────────────────────────────────────────────────
function erpgulf_normalize_for_compare($str)
{
    $str = trim((string) $str);
    if ($str === '')
        return '';
    return trim(preg_replace('/\s+/u', ' ', $str));
}

// ── Warehouse → branch_id map ─────────────────────────────────────────────────
function erpgulf_resolve_branch_id($raw)
{
    $map = [
        'jeddah warehouse - ame' => 'jeddah-branch',
        'jeddah warehouse' => 'jeddah-branch',
        'jeddah-branch' => 'jeddah-branch',
        'qasim warehouse - ame' => 'qassim-branch',
        'qassim warehouse - ame' => 'qassim-branch',
        'qasim warehouse' => 'qassim-branch',
        'qassim warehouse' => 'qassim-branch',
        'qassim-branch' => 'qassim-branch',
        'khobar warehouse - ame' => 'khobar-branch',
        'khobar warehouse' => 'khobar-branch',
        'khobar-branch' => 'khobar-branch',
        'riyadh warehouse - ame' => 'riyadh-branch',
        'riyadh warehouse' => 'riyadh-branch',
        'riyadh-branch' => 'riyadh-branch',
        'dammam warehouse - ame' => 'dammam-branch',
        'dammam warehouse' => 'dammam-branch',
        'dammam-branch' => 'dammam-branch',
    ];
    return $map[strtolower(trim($raw))] ?? null;
}

// ── CSV Parser ────────────────────────────────────────────────────────────────
function erpgulf_parse_csv($filepath)
{
    @ini_set('memory_limit', '512M');
    $diagnostics = [];
    $filesize = filesize($filepath);
    $diagnostics[] = '📄 File size: ' . round($filesize / 1024, 1) . ' KB';
    $raw = file_get_contents($filepath);
    if ($raw === false)
        return ['error' => 'Cannot read file.', 'diagnostics' => $diagnostics];

    if (substr($raw, 0, 3) === "\u{FEFF}") {
        $raw = substr($raw, 3);
        $diagnostics[] = '✅ Encoding: UTF-8 with BOM';
    } elseif (mb_check_encoding($raw, 'UTF-8')) {
        $diagnostics[] = '✅ Encoding: UTF-8';
    } else
        return ['error' => implode("\n", [
            '❌ File encoding error — this file is not saved as UTF-8.',
            '',
            'How to fix in Excel (Windows / Mac):',
            '  1. Open the file in Excel',
            '  2. File → Save As',
            '  3. Format: CSV UTF-8 (Comma delimited) (.csv)',
            '  4. Re-upload',
            '',
            'How to fix in Numbers (Mac):',
            '  1. Open in Numbers',
            '  2. File → Export To → CSV',
            '  3. Re-upload',
        ]), 'diagnostics' => $diagnostics];

    $all_rows = [];
    foreach (explode("\n", $raw) as $line) {
        $all_rows[] = array_map('erpgulf_clean_cell', str_getcsv(rtrim($line, "\r"), ',', '"'));
    }
    $total_rows = count($all_rows);
    $diagnostics[] = "📊 Total CSV rows (including headers): $total_rows";
    if ($total_rows < 3)
        return ['error' => "CSV has only $total_rows rows — need at least 3.", 'diagnostics' => $diagnostics];

    $col0 = trim($all_rows[0][0] ?? '');
    $fieldname_row_idx = ($col0 === 'Item' || $col0 === '') ? 2 : 1;
    $diagnostics[] = '📋 Format detected: ' . ($fieldname_row_idx === 2 ? 'A (ERPGulf Exporter)' : 'B (ERPNext direct export)');

    $fieldname_row = $all_rows[$fieldname_row_idx] ?? [];
    $diagnostics[] = '📋 Columns found: ' . count(array_filter($fieldname_row, fn($v) => trim($v) !== ''));

    $section_order = ['main', 'compatibility', 'offer_cats', 'woo_servers'];
    $section_fieldmaps = ['main' => []];
    $current_section = 'main';
    $seen_name_count = 0;
    foreach ($fieldname_row as $col => $fn) {
        $fn = trim($fn);
        if ($fn === '')
            continue;
        if ($fn === 'name' && $col > 0) {
            $seen_name_count++;
            $current_section = $section_order[min($seen_name_count, count($section_order) - 1)];
            if (!isset($section_fieldmaps[$current_section]))
                $section_fieldmaps[$current_section] = [];
        }
        $section_fieldmaps[$current_section][$col] = $fn;
    }
    $diagnostics[] = '📋 Sections found: ' . implode(', ', array_keys($section_fieldmaps));

    $main_fields = array_values($section_fieldmaps['main']);
    $missing = array_diff(['name', 'item_name'], $main_fields);
    if (!empty($missing))
        return ['error' => 'Missing required columns: ' . implode(', ', $missing), 'diagnostics' => $diagnostics];
    $diagnostics[] = '✅ Required columns present: name, item_name';
    $diagnostics[] = isset($section_fieldmaps['compatibility'])
        ? '✅ Compatibility section: ' . implode(', ', array_values($section_fieldmaps['compatibility']))
        : 'ℹ️ No compatibility section found';

    $skip_values = ['', 'Item', 'ID', 'Yes', 'No', 'NaN', 'Required', 'Data', 'Link', 'Int', 'Float', 'Check', 'Select', 'Text', 'Small Text', 'Long Text', 'Date', 'Datetime', 'Currency', 'Read Only', 'Table', 'name'];
    $data_start = $fieldname_row_idx + 1;
    for ($r = $fieldname_row_idx + 1; $r < min(15, count($all_rows)); $r++) {
        $c0 = trim($all_rows[$r][0] ?? '');
        if ($c0 === '' || in_array($c0, $skip_values, true) || strpos($c0, 'Valid ') === 0)
            $data_start = $r + 1;
        else
            break;
    }
    $diagnostics[] = '📋 Data starts at row: ' . ($data_start + 1) . ' (first SKU: ' . erpgulf_clean_cell($all_rows[$data_start][0] ?? 'N/A') . ')';

    $sku_col = array_search('name', $section_fieldmaps['main']);
    if ($sku_col === false)
        return ['error' => 'Cannot find "name" column.', 'diagnostics' => $diagnostics];

    $products = [];
    $current = null;
    $blank_rows = 0;
    $skipped_rows = 0;
    for ($r = $data_start; $r < count($all_rows); $r++) {
        $row = $all_rows[$r];
        $sku_val = erpgulf_clean_cell($row[$sku_col] ?? '');
        $row_has_any = count(array_filter($row, fn($v) => trim($v) !== '')) > 0;
        if (!$row_has_any) {
            $blank_rows++;
            continue;
        }
        if ($sku_val !== '') {
            if ($current !== null)
                $products[] = $current;
            $current = ['fields' => [], 'compatibility' => [], 'offer_cats' => [], 'woo_servers' => []];
            foreach ($section_fieldmaps['main'] as $col => $fn)
                $current['fields'][$fn] = erpgulf_clean_cell($row[$col] ?? '');
        }
        if ($current === null) {
            $skipped_rows++;
            continue;
        }
        foreach ($section_fieldmaps as $sec_key => $map) {
            if ($sec_key === 'main' || empty($map))
                continue;
            $has_data = false;
            foreach ($map as $col => $fn) {
                if (erpgulf_clean_cell($row[$col] ?? '') !== '') {
                    $has_data = true;
                    break;
                }
            }
            if (!$has_data)
                continue;
            $child = [];
            foreach ($map as $col => $fn)
                $child[$fn] = erpgulf_clean_cell($row[$col] ?? '');
            if ($sec_key === 'compatibility')
                $current['compatibility'][] = $child;
            elseif ($sec_key === 'offer_cats') {
                if (!empty($child['offer_name']))
                    $current['offer_cats'][] = $child['offer_name'];
            } elseif ($sec_key === 'woo_servers')
                $current['woo_servers'][] = $child;
        }
    }
    if ($current !== null)
        $products[] = $current;
    $diagnostics[] = '✅ Products parsed: ' . count($products);
    $diagnostics[] = "📋 Blank rows skipped: $blank_rows";
    if ($skipped_rows)
        $diagnostics[] = "⚠️ Orphan rows skipped: $skipped_rows";
    if (empty($products))
        return ['error' => 'No products found after row ' . ($data_start + 1), 'diagnostics' => $diagnostics];
    return ['products' => $products, 'diagnostics' => $diagnostics, 'filesize' => $filesize];
}

// ── Compare ───────────────────────────────────────────────────────────────────
function erpgulf_compare_product($record)
{
    $fields = $record['fields'];
    $sku = erpgulf_clean_cell($fields['name'] ?? '');
    if (!$sku)
        return null;
    $existing_id = wc_get_product_id_by_sku($sku);
    if (!$existing_id)
        return null;
    $product = wc_get_product($existing_id);
    if (!$product)
        return null;
    $changes = [];

    $new_title = erpgulf_normalize_for_compare($fields['custom_woo_name__arabic'] ?: ($fields['item_name'] ?? ''));
    $old_title = erpgulf_normalize_for_compare($product->get_name());
    $new_ar = (bool) preg_match('/[\x{0600}-\x{06FF}]/u', $new_title);
    $old_ar = (bool) preg_match('/[\x{0600}-\x{06FF}]/u', $old_title);
    if ($new_ar === $old_ar && $new_title && $old_title !== $new_title)
        $changes[] = ['field' => 'Title', 'old' => mb_substr($old_title, 0, 60), 'new' => mb_substr($new_title, 0, 60)];

    $new_price = $fields['standard_rate'] ?? '';
    if ($new_price !== '' && is_numeric($new_price) && (float) $product->get_regular_price() !== (float) $new_price)
        $changes[] = ['field' => 'Price', 'old' => $product->get_regular_price(), 'new' => $new_price];

    $new_status = (($fields['disabled'] ?? '0') == '1') ? 'draft' : 'publish';
    if ($product->get_status() !== $new_status)
        $changes[] = ['field' => 'Status', 'old' => $product->get_status(), 'new' => $new_status];

    $new_brand = erpgulf_normalize_for_compare($fields['manufacturer_brand'] ?? ($fields['brand'] ?? ''));
    $old_brand = erpgulf_normalize_for_compare(get_post_meta($existing_id, 'manufacturer_brand', true));
    if ($new_brand && $old_brand !== $new_brand)
        $changes[] = ['field' => 'Brand', 'old' => $old_brand, 'new' => $new_brand];

    $new_compat = count($record['compatibility']);
    $old_compat = (int) get_post_meta($existing_id, 'add_compactable_details', true);
    if ($new_compat > 0 && $old_compat !== $new_compat)
        $changes[] = ['field' => 'Compatibility rows', 'old' => $old_compat, 'new' => $new_compat];

    if ($new_compat > 0 && $new_compat === $old_compat) {
        $changed = false;
        foreach ($record['compatibility'] as $i => $row) {
            $ny = erpgulf_normalize_for_compare($row['years'] ?? '');
            $oy = erpgulf_normalize_for_compare(get_post_meta($existing_id, "add_compactable_details_{$i}_years", true));
            if ($ny !== $oy) {
                $changed = true;
                break;
            }
            $nb = erpgulf_normalize_for_compare($row['brand'] ?? '');
            $ob = erpgulf_normalize_for_compare(get_post_meta($existing_id, "add_compactable_details_{$i}_brand", true));
            $nbar = (bool) preg_match('/[\x{0600}-\x{06FF}]/u', $nb);
            $obar = (bool) preg_match('/[\x{0600}-\x{06FF}]/u', $ob);
            if ($nbar === $obar && $nb !== $ob) {
                $changed = true;
                break;
            }
        }
        if ($changed)
            $changes[] = ['field' => 'Compatibility content', 'old' => "$old_compat rows (different data)", 'new' => "$new_compat rows (updated)"];
    }

    $new_cat_raw = ($fields['custom_categories'] ?? '') ?: ($fields['item_group'] ?? '');
    $new_cat = erpgulf_normalize_for_compare($new_cat_raw);
    if ($new_cat) {
        $old_cat = erpgulf_normalize_for_compare(implode(' | ', wp_get_post_terms($existing_id, 'product_cat', ['fields' => 'names']) ?: []));
        if ($old_cat !== $new_cat)
            $changes[] = ['field' => 'Categories', 'old' => mb_substr($old_cat, 0, 60), 'new' => mb_substr($new_cat, 0, 60)];
    }
    return ['sku' => $sku, 'changes' => $changes, 'total' => count($changes)];
}

// ── Product upsert ────────────────────────────────────────────────────────────
function erpgulf_upsert_product($record, $update_all = false)
{
    $fields = $record['fields'];
    $sku = erpgulf_clean_cell($fields['name'] ?? '');
    if (!$sku)
        return ['status' => 'skipped', 'reason' => 'No SKU'];
    $existing_id = wc_get_product_id_by_sku($sku);
    $is_update = $existing_id > 0;
    $product = $is_update ? wc_get_product($existing_id) : new WC_Product_Simple();
    if (!$product)
        return ['status' => 'error', 'reason' => "Product $existing_id not found"];

    if ($is_update && !$update_all) {
        $compare = erpgulf_compare_product($record);
        if ($compare !== null && $compare['total'] === 0)
            return ['status' => 'skipped', 'reason' => 'No changes detected'];
    }

    $title = erpgulf_normalize_for_compare($fields['custom_woo_name__arabic'] ?: ($fields['item_name'] ?? ''));
    if ($title)
        $product->set_name($title);
    $sd = $fields['custom_woo__short_description'] ?? '';
    if ($sd)
        $product->set_short_description($sd);
    $desc = $fields['custom_woo_description'] ?? '';
    if ($desc)
        $product->set_description($desc);
    $product->set_sku($sku);
    $price = $fields['standard_rate'] ?? '';
    if ($price !== '' && is_numeric($price)) {
        $product->set_regular_price($price);
        $product->set_price($price);
    }
    $product->set_status(($fields['disabled'] ?? '0') == '1' ? 'draft' : 'publish');
    $post_id = $product->save();
    if (!$post_id)
        return ['status' => 'error', 'reason' => 'Product save failed'];

    $meta_map = ['manufacturer_brand' => 'manufacturer_brand', 'brand' => 'manufacturer_brand', 'custom_vin_required' => 'mark_spare_part', 'custom_shipping_class' => '_shipping_class', 'custom_woo_image_url' => 'custom_woo_image_url', 'custom_disable_sync' => 'custom_disable_sync', 'custom_universal' => 'universal_product', 'custom_verified' => 'custom_verified', 'woocommerce_id' => '_woocommerce_id_erp'];
    foreach ($meta_map as $cf => $mk) {
        $val = $fields[$cf] ?? '';
        if ($val !== '')
            update_post_meta($post_id, $mk, $val);
    }
    update_post_meta($post_id, '_manufacturer_brand', 'field_69ce4ef9cd32d');

    // Categories — prefer custom_categories over item_group
    $custom_cats = $fields['custom_categories'] ?? '';
    $item_group = $fields['item_group'] ?? '';
    if ($custom_cats !== '') {
        $cat_str = $custom_cats;
        $cat_sep = '>';
    } elseif ($item_group !== '') {
        $cat_str = $item_group;
        $cat_sep = '|';
    } else {
        $cat_str = '';
        $cat_sep = '|';
    }
    if ($cat_str) {
        $cat_ids = [];
        $parent_id = 0;
        foreach (array_filter(array_map('trim', explode($cat_sep, $cat_str))) as $cn) {
            if ($cat_sep === '>') {
                $terms = get_terms(['taxonomy' => 'product_cat', 'name' => $cn, 'hide_empty' => false, 'parent' => $parent_id]);
                $term = (!empty($terms) && !is_wp_error($terms)) ? $terms[0] : null;
                if (!$term)
                    $term = get_term_by('name', $cn, 'product_cat');
            } else {
                $term = get_term_by('name', $cn, 'product_cat');
            }
            if (!$term) {
                $args = ($cat_sep === '>' && $parent_id) ? ['parent' => $parent_id] : [];
                $ins = wp_insert_term($cn, 'product_cat', $args);
                if (!is_wp_error($ins)) {
                    $cat_ids[] = $ins['term_id'];
                    $parent_id = $ins['term_id'];
                }
            } else {
                if ($cat_sep === '>' && $parent_id && (int) $term->parent !== $parent_id)
                    wp_update_term($term->term_id, 'product_cat', ['parent' => $parent_id]);
                $cat_ids[] = $term->term_id;
                $parent_id = $term->term_id;
            }
        }
        if ($cat_ids)
            wp_set_post_terms($post_id, $cat_ids, 'product_cat');
    }

    if (!empty($record['offer_cats'])) {
        $oids = [];
        foreach ($record['offer_cats'] as $on) {
            $term = get_term_by('name', $on, 'offer_category');
            if ($term)
                $oids[] = $term->term_id;
        }
        if ($oids)
            wp_set_post_terms($post_id, $oids, 'offer_category');
    }

    if (!empty($record['compatibility'])) {
        $ec = (int) get_post_meta($post_id, 'add_compactable_details', true);
        for ($i = 0; $i < $ec; $i++) {
            delete_post_meta($post_id, "add_compactable_details_{$i}_brand");
            delete_post_meta($post_id, "add_compactable_details_{$i}_model");
            delete_post_meta($post_id, "add_compactable_details_{$i}_years");
            delete_post_meta($post_id, "add_compactable_details_{$i}_variant");
            delete_post_meta($post_id, "add_compactable_details_{$i}_engine_size");
            delete_post_meta($post_id, "add_compactable_details_{$i}_bodytype");
        }
        foreach ($record['compatibility'] as $i => $row) {
            $brand = trim($row['brand'] ?? '');
            $model = trim($row['model'] ?? '');
            // Auto-fix: strip brand prefix from model if present
            // e.g. brand="بنتلي" model="بنتلي فلاينج سبير" → model="فلاينج سبير"
            if ($brand !== '' && $model !== '' && strpos($model, $brand . ' ') === 0)
                $model = trim(substr($model, strlen($brand) + 1));
            update_post_meta($post_id, "add_compactable_details_{$i}_brand", $brand);
            update_post_meta($post_id, "add_compactable_details_{$i}_model", $model);
            update_post_meta($post_id, "add_compactable_details_{$i}_years", $row['years'] ?? '');
            update_post_meta($post_id, "add_compactable_details_{$i}_variant", $row['fuel'] ?? '');
            update_post_meta($post_id, "add_compactable_details_{$i}_engine_size", $row['engine_size'] ?? '');
            update_post_meta($post_id, "add_compactable_details_{$i}_bodytype", $row['bodytype'] ?? '');
        }
        update_post_meta($post_id, 'add_compactable_details', count($record['compatibility']));
        update_post_meta($post_id, '_add_compactable_details', 'field_68e38a56a4d82');
    }
    return ['status' => $is_update ? 'updated' : 'created', 'post_id' => $post_id, 'sku' => $sku, 'title' => $title, 'compat' => count($record['compatibility'])];
}

// ── AJAX: Compare ─────────────────────────────────────────────────────────────
add_action('wp_ajax_erpgulf_import_compare', function () {
    check_ajax_referer('erpgulf_import_nonce', 'nonce');
    if (!current_user_can('manage_woocommerce'))
        wp_send_json_error('Unauthorised');
    $key = sanitize_key($_POST['key'] ?? '');
    $offset = absint($_POST['offset'] ?? 0);
    $products = get_transient($key);
    if (!$products)
        wp_send_json_error('Session expired.');
    $slice = array_slice($products, $offset, 20);
    $results = [];
    foreach ($slice as $record) {
        $sku = erpgulf_clean_cell($record['fields']['name'] ?? '');
        if (!$sku)
            continue;
        if (!wc_get_product_id_by_sku($sku))
            $results[] = ['sku' => $sku, 'status' => 'new', 'changes' => [], 'total' => 0];
        else {
            $c = erpgulf_compare_product($record);
            if ($c) {
                $c['status'] = $c['total'] > 0 ? 'changed' : 'same';
                $results[] = $c;
            }
        }
    }
    wp_send_json_success(['results' => $results, 'done' => ($offset + 20) >= count($products), 'total' => count($products), 'processed' => $offset + count($slice)]);
});

// ── AJAX: Upload ──────────────────────────────────────────────────────────────
add_action('wp_ajax_erpgulf_import_upload', function () {
    check_ajax_referer('erpgulf_import_nonce', 'nonce');
    if (!current_user_can('manage_woocommerce'))
        wp_send_json_error('Unauthorised');
    if (empty($_FILES['csv_file']))
        wp_send_json_error('No file uploaded.');
    $file = $_FILES['csv_file'];
    if ($file['error'] !== UPLOAD_ERR_OK)
        wp_send_json_error('Upload error: ' . $file['error']);
    if (strtolower(pathinfo($file['name'], PATHINFO_EXTENSION)) !== 'csv')
        wp_send_json_error('File must be a .csv');
    @ini_set('memory_limit', '512M');
    $upload_dir = wp_upload_dir();
    $key = 'erpgulf_imp_' . bin2hex(random_bytes(8));
    $dest = $upload_dir['basedir'] . '/' . $key . '.csv';
    if (!move_uploaded_file($file['tmp_name'], $dest))
        wp_send_json_error('Failed to save file.');
    $result = erpgulf_parse_csv($dest);
    if (isset($result['error']))
        wp_send_json_error($result['error'] . (!empty($result['diagnostics']) ? "\n\nDiagnostics:\n" . implode("\n", $result['diagnostics']) : ''));
    $products = $result['products'];
    $diagnostics = $result['diagnostics'] ?? [];
    $filesize = $result['filesize'] ?? filesize($dest);
    set_transient($key, $products, HOUR_IN_SECONDS);
    $total = count($products);
    $compat_rows = array_sum(array_map(fn($p) => count($p['compatibility']), $products));
    $existing = 0;
    foreach ($products as $p) {
        $sku = $p['fields']['name'] ?? '';
        if ($sku && wc_get_product_id_by_sku($sku))
            $existing++;
    }
    wp_send_json_success(['key' => $key, 'total' => $total, 'existing' => $existing, 'new' => $total - $existing, 'compat_rows' => $compat_rows, 'file_size' => round($filesize / 1024, 1) . ' KB', 'diagnostics' => $diagnostics, 'preview' => array_slice(array_map(fn($p) => ['sku' => $p['fields']['name'] ?? '', 'title' => $p['fields']['custom_woo_name__arabic'] ?: ($p['fields']['item_name'] ?? ''), 'compat' => count($p['compatibility']), 'offer' => count($p['offer_cats'])], $products), 0, 5)]);
});

// ── AJAX: Batch ───────────────────────────────────────────────────────────────
add_action('wp_ajax_erpgulf_import_batch', function () {
    check_ajax_referer('erpgulf_import_nonce', 'nonce');
    if (!current_user_can('manage_woocommerce'))
        wp_send_json_error('Unauthorised');
    $key = sanitize_key($_POST['key'] ?? '');
    $offset = absint($_POST['offset'] ?? 0);
    $batch = absint($_POST['batch'] ?? 50);
    $products = get_transient($key);
    if (!$products)
        wp_send_json_error('Session expired. Please re-upload.');
    $slice = array_slice($products, $offset, $batch);
    $update_all = !empty($_POST['update_all']) && $_POST['update_all'] == '1';
    $results = ['created' => 0, 'updated' => 0, 'skipped' => 0, 'errors' => []];
    $log_rows = [];
    foreach ($slice as $record) {
        $sku = erpgulf_clean_cell($record['fields']['name'] ?? '');
        $title = $record['fields']['custom_woo_name__arabic'] ?: ($record['fields']['item_name'] ?? '');
        $result = erpgulf_upsert_product($record, $update_all);
        $changes_detail = '';
        if (in_array($result['status'], ['updated', 'skipped'])) {
            $compare = erpgulf_compare_product($record);
            if ($compare && !empty($compare['changes'])) {
                $parts = [];
                foreach ($compare['changes'] as $ch)
                    $parts[] = $ch['field'] . ': [' . $ch['old'] . '] → [' . $ch['new'] . ']';
                $changes_detail = implode(' | ', $parts);
            }
        }
        $log_rows[] = [$sku, $title, $result['status'], $result['reason'] ?? '', $changes_detail];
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
                $results['errors'][] = $sku . ': ' . $result['reason'];
                break;
        }
    }
    $log_key = 'log_' . $key;
    $log_file = wp_upload_dir()['basedir'] . '/' . $log_key . '.csv';
    $is_new = !file_exists($log_file);
    $fh = fopen($log_file, 'a');
    if ($is_new) {
        fwrite($fh, "\u{FEFF}");
        fputcsv($fh, ['SKU', 'Product Name', 'Status', 'Reason', 'Changes']);
    }
    foreach ($log_rows as $row)
        fputcsv($fh, $row);
    fclose($fh);
    $done = ($offset + $batch) >= count($products);
    wp_send_json_success(['processed' => count($slice), 'created' => $results['created'], 'updated' => $results['updated'], 'skipped' => $results['skipped'], 'errors' => $results['errors'], 'done' => $done, 'log_url' => $done ? (wp_upload_dir()['baseurl'] . '/' . $log_key . '.csv') : '']);
});

// ── AJAX: Stock import ────────────────────────────────────────────────────────
add_action('wp_ajax_erpgulf_import_stock', function () {
    check_ajax_referer('erpgulf_import_nonce', 'nonce');
    if (!current_user_can('manage_woocommerce'))
        wp_send_json_error('Unauthorised');
    // Receive rows as a JSON string in a single POST field (bypasses max_input_vars)
    $rows_json = $_POST['rows_json'] ?? '';
    if ($rows_json) {
        $rows_raw = json_decode(stripslashes($rows_json), true);
    } else {
        $rows_raw = $_POST['rows'] ?? [];
    }
    if (empty($rows_raw) || !is_array($rows_raw))
        wp_send_json_error('No rows received.');
    $valid_ids = ['jeddah-branch', 'qassim-branch', 'khobar-branch', 'riyadh-branch', 'dammam-branch'];
    $updated = 0;
    $skipped = 0;
    $errors = [];
    $row_results = [];
    $by_sku = [];
    foreach ($rows_raw as $row) {
        $sku = sanitize_text_field(trim($row[0] ?? ''));
        $branch_raw = sanitize_text_field(trim($row[1] ?? ''));
        $qty = intval($row[2] ?? 0);
        if (!$sku || !$branch_raw) {
            $skipped++;
            $row_results[] = [$sku, $branch_raw, $qty, 'skipped', 'Missing SKU or branch'];
            continue;
        }
        $branch_id = erpgulf_resolve_branch_id($branch_raw);
        if (!$branch_id) {
            $errors[] = "$sku: unknown warehouse '$branch_raw'";
            $row_results[] = [$sku, $branch_raw, $qty, 'error', "Unknown warehouse '$branch_raw'. Valid: " . implode(', ', $valid_ids)];
            continue;
        }
        $by_sku[$sku][] = ['branch' => $branch_id, 'qty' => $qty, 'raw' => $branch_raw];
    }
    foreach ($by_sku as $sku => $branches) {
        $deduped = [];
        foreach ($branches as $b) {
            if (isset($deduped[$b['branch']]))
                $deduped[$b['branch']]['qty'] += $b['qty'];
            else
                $deduped[$b['branch']] = $b;
        }
        $branches = array_values($deduped);
        $post_id = wc_get_product_id_by_sku($sku);
        if (!$post_id) {
            $errors[] = "$sku: product not found";
            foreach ($branches as $b)
                $row_results[] = [$sku, $b['branch'], $b['qty'], 'error', 'SKU not found in WooCommerce'];
            continue;
        }
        $old_count = (int) get_post_meta($post_id, 'branch_stock', true);
        for ($i = 0; $i < $old_count; $i++) {
            delete_post_meta($post_id, "branch_stock_{$i}_branch");
            delete_post_meta($post_id, "branch_stock_{$i}_stock_qty");
        }
        $total_qty = 0;
        foreach ($branches as $i => $b) {
            update_post_meta($post_id, "branch_stock_{$i}_branch", $b['branch']);
            update_post_meta($post_id, "branch_stock_{$i}_stock_qty", $b['qty']);
            $total_qty += $b['qty'];
            $row_results[] = [$sku, $b['branch'], $b['qty'], 'updated', 'mapped from: ' . $b['raw']];
        }
        update_post_meta($post_id, 'branch_stock', count($branches));
        $product = wc_get_product($post_id);
        if ($product) {
            $product->set_manage_stock(true);
            $product->set_stock_quantity($total_qty);
            $product->set_stock_status($total_qty > 0 ? 'instock' : 'outofstock');
            $product->save();
        }
        $updated++;
    }
    wp_send_json_success(['updated' => $updated, 'skipped' => $skipped, 'errors' => $errors, 'rows' => $row_results]);
});

// ── AJAX: Price import ────────────────────────────────────────────────────────
add_action('wp_ajax_erpgulf_import_price', function () {
    check_ajax_referer('erpgulf_import_nonce', 'nonce');
    if (!current_user_can('manage_woocommerce'))
        wp_send_json_error('Unauthorised');
    $rows_raw = $_POST['rows'] ?? [];
    if (empty($rows_raw) || !is_array($rows_raw))
        wp_send_json_error('No rows received.');
    $updated = 0;
    $skipped = 0;
    $errors = [];
    $row_results = [];
    foreach ($rows_raw as $row) {
        $sku = sanitize_text_field(trim($row[0] ?? ''));
        $reg = trim($row[1] ?? '');
        $sale = trim($row[2] ?? '');
        if (!$sku) {
            $skipped++;
            $row_results[] = [$sku, $reg, $sale, 'skipped', 'Empty SKU'];
            continue;
        }
        if ($reg !== '' && !is_numeric($reg)) {
            $errors[] = "$sku: invalid price '$reg'";
            $row_results[] = [$sku, $reg, $sale, 'error', "Invalid price: $reg"];
            continue;
        }
        $post_id = wc_get_product_id_by_sku($sku);
        if (!$post_id) {
            $errors[] = "$sku: not found";
            $row_results[] = [$sku, $reg, $sale, 'error', 'SKU not found'];
            continue;
        }
        $product = wc_get_product($post_id);
        if (!$product) {
            $errors[] = "$sku: cannot load";
            $row_results[] = [$sku, $reg, $sale, 'error', 'Cannot load product'];
            continue;
        }
        if ($reg !== '') {
            $product->set_regular_price($reg);
            $product->set_price($reg);
        }
        if ($sale !== '' && is_numeric($sale)) {
            $product->set_sale_price($sale);
            $product->set_price($sale);
        } else
            $product->set_sale_price('');
        $product->save();
        $updated++;
        $row_results[] = [$sku, $reg, $sale, 'updated', ''];
    }
    wp_send_json_success(['updated' => $updated, 'skipped' => $skipped, 'errors' => $errors, 'rows' => $row_results]);
});

// ── AJAX: Clean compatibility data ────────────────────────────────────────────
add_action('wp_ajax_erpgulf_clean_compat', function () {
    check_ajax_referer('erpgulf_import_nonce', 'nonce');
    if (!current_user_can('manage_woocommerce'))
        wp_send_json_error('Unauthorised');

    $offset = absint($_POST['offset'] ?? 0);
    $per_batch = 50;
    global $wpdb;

    // ── Step 1: Fix wp_postmeta (add_compactable_details) ────────────────────
    $total = (int) $wpdb->get_var(
        "SELECT COUNT(DISTINCT post_id) FROM {$wpdb->postmeta}
         WHERE meta_key = 'add_compactable_details' AND meta_value > 0"
    );
    $post_ids = $wpdb->get_col($wpdb->prepare(
        "SELECT DISTINCT post_id FROM {$wpdb->postmeta}
         WHERE meta_key = 'add_compactable_details' AND meta_value > 0
         ORDER BY post_id LIMIT %d OFFSET %d",
        $per_batch, $offset
    ));

    $fixed = 0;
    $scanned = 0;
    $log = [];

    foreach ($post_ids as $post_id) {
        $count = (int) get_post_meta($post_id, 'add_compactable_details', true);
        $product = wc_get_product($post_id);
        $sku = $product ? $product->get_sku() : 'post:' . $post_id;
        $scanned++;
        for ($i = 0; $i < $count; $i++) {
            $brand = trim(get_post_meta($post_id, "add_compactable_details_{$i}_brand", true));
            $model = trim(get_post_meta($post_id, "add_compactable_details_{$i}_model", true));
            if ($brand !== '' && $model !== '' && strpos($model, $brand . ' ') === 0) {
                $clean = trim(substr($model, strlen($brand) + 1));
                update_post_meta($post_id, "add_compactable_details_{$i}_model", $clean);
                $log[] = "[postmeta] $sku — row $i: '$model' → '$clean'";
                $fixed++;
            }
        }
    }

    $done = ($offset + $per_batch) >= $total;

    // ── Step 2 (final batch only): Fix wp_adv_product_fitments table ─────────
    $fitments_fixed = 0;
    if ($done) {
        $table = $wpdb->prefix . 'adv_product_fitments';
        if ($wpdb->get_var("SHOW TABLES LIKE '$table'") === $table) {
            $fitments_fixed = (int) $wpdb->query(
                "UPDATE $table
                 SET adv_model = TRIM(SUBSTRING(adv_model, LENGTH(adv_brand) + 2))
                 WHERE adv_model LIKE CONCAT(adv_brand, ' %')"
            );
            if ($fitments_fixed > 0) {
                $log[] = "[fitments] Fixed $fitments_fixed row(s) in wp_adv_product_fitments";
            } else {
                $log[] = '[fitments] wp_adv_product_fitments already clean — no fixes needed';
            }
        }

        // ── Step 3: Clear all caches ─────────────────────────────────────────
        wp_cache_flush();
        // Clear WC transients
        $wpdb->query(
            "DELETE FROM {$wpdb->options}
             WHERE option_name LIKE '_transient_wc_%'
             OR option_name LIKE '_transient_timeout_wc_%'"
        );
        $log[] = '[cache] WooCommerce transients and object cache cleared';
    }

    wp_send_json_success([
        'scanned' => $scanned,
        'fixed' => $fixed,
        'fitments_fixed' => $fitments_fixed,
        'total' => $total,
        'done' => $done,
        'log' => $log,
    ]);
});

// ── AJAX: Customer import ─────────────────────────────────────────────────────
add_action('wp_ajax_erpgulf_import_customers', function () {
    check_ajax_referer('erpgulf_import_nonce', 'nonce');
    if (!current_user_can('manage_woocommerce'))
        wp_send_json_error('Unauthorised');

    $rows_json = $_POST['rows_json'] ?? '';
    if ($rows_json) {
        $rows_raw = json_decode(stripslashes($rows_json), true);
    } else {
        $rows_raw = $_POST['rows'] ?? [];
    }
    if (empty($rows_raw) || !is_array($rows_raw))
        wp_send_json_error('No rows received.');

    $col = [
        'user_login' => 2,
        'user_pass' => 3,
        'user_nicename' => 4,
        'user_email' => 5,
        'user_registered' => 7,
        'display_name' => 8,
        'first_name' => 9,
        'last_name' => 10,
        'roles' => 12,
        'billing_first_name' => 28,
        'billing_last_name' => 29,
        'billing_company' => 30,
        'billing_email' => 31,
        'billing_phone' => 32,
        'billing_address_1' => 33,
        'billing_address_2' => 34,
        'billing_postcode' => 35,
        'billing_city' => 36,
        'billing_state' => 37,
        'billing_country' => 38,
        'shipping_first_name' => 39,
        'shipping_last_name' => 40,
        'shipping_company' => 41,
        'shipping_phone' => 42,
        'shipping_address_1' => 43,
        'shipping_address_2' => 44,
        'shipping_postcode' => 45,
        'shipping_city' => 46,
        'shipping_state' => 47,
        'shipping_country' => 48,
    ];

    $allowed_roles = ['customer', 'salesman', 'subscriber'];
    global $wpdb;
    $created = 0;
    $skipped = 0;
    $duplicate = 0;
    $errors = [];
    $row_results = [];

    foreach ($rows_raw as $row) {
        $email = sanitize_email(trim($row[$col['user_email']] ?? ''));
        $login = sanitize_user(trim($row[$col['user_login']] ?? ''));
        $pass = trim($row[$col['user_pass']] ?? '');

        if (!$email || !is_email($email)) {
            $skipped++;
            $row_results[] = [$email, 'skipped', 'Invalid email'];
            continue;
        }

        $role = trim(explode(',', trim($row[$col['roles']] ?? 'customer'))[0]);
        if (!in_array($role, $allowed_roles)) {
            $skipped++;
            $row_results[] = [$email, 'skipped', "Role '$role' not allowed"];
            continue;
        }

        if (email_exists($email)) {
            $duplicate++;
            $row_results[] = [$email, 'duplicate', 'Already exists'];
            continue;
        }

        if (username_exists($login))
            $login = $login . '_' . substr(md5($email), 0, 6);
        if (!$login)
            $login = sanitize_user(strstr($email, '@', true)) ?: 'user_' . time();

        $display_name = sanitize_text_field(trim($row[$col['display_name']] ?? '')) ?: $login;
        $nicename = sanitize_title(trim($row[$col['user_nicename']] ?? '') ?: $login);
        $registered = sanitize_text_field(trim($row[$col['user_registered']] ?? current_time('mysql')));

        $inserted = $wpdb->insert($wpdb->users, [
            'user_login' => $login,
            'user_pass' => $pass,
            'user_nicename' => $nicename,
            'user_email' => $email,
            'user_registered' => $registered,
            'display_name' => $display_name,
            'user_status' => 0,
        ], ['%s', '%s', '%s', '%s', '%s', '%s', '%d']);

        if (!$inserted) {
            $errors[] = "$email: DB insert failed";
            $row_results[] = [$email, 'error', 'DB insert failed'];
            continue;
        }

        $user_id = $wpdb->insert_id;
        (new WP_User($user_id))->set_role($role);

        $meta = [
            'first_name' => sanitize_text_field($row[$col['first_name']] ?? ''),
            'last_name' => sanitize_text_field($row[$col['last_name']] ?? ''),
            'billing_first_name' => sanitize_text_field($row[$col['billing_first_name']] ?? ''),
            'billing_last_name' => sanitize_text_field($row[$col['billing_last_name']] ?? ''),
            'billing_company' => sanitize_text_field($row[$col['billing_company']] ?? ''),
            'billing_email' => sanitize_email($row[$col['billing_email']] ?? '') ?: $email,
            'billing_phone' => sanitize_text_field($row[$col['billing_phone']] ?? ''),
            'billing_address_1' => sanitize_text_field($row[$col['billing_address_1']] ?? ''),
            'billing_address_2' => sanitize_text_field($row[$col['billing_address_2']] ?? ''),
            'billing_postcode' => sanitize_text_field($row[$col['billing_postcode']] ?? ''),
            'billing_city' => sanitize_text_field($row[$col['billing_city']] ?? ''),
            'billing_state' => sanitize_text_field($row[$col['billing_state']] ?? ''),
            'billing_country' => sanitize_text_field($row[$col['billing_country']] ?? ''),
            'shipping_first_name' => sanitize_text_field($row[$col['shipping_first_name']] ?? ''),
            'shipping_last_name' => sanitize_text_field($row[$col['shipping_last_name']] ?? ''),
            'shipping_company' => sanitize_text_field($row[$col['shipping_company']] ?? ''),
            'shipping_phone' => sanitize_text_field($row[$col['shipping_phone']] ?? ''),
            'shipping_address_1' => sanitize_text_field($row[$col['shipping_address_1']] ?? ''),
            'shipping_address_2' => sanitize_text_field($row[$col['shipping_address_2']] ?? ''),
            'shipping_postcode' => sanitize_text_field($row[$col['shipping_postcode']] ?? ''),
            'shipping_city' => sanitize_text_field($row[$col['shipping_city']] ?? ''),
            'shipping_state' => sanitize_text_field($row[$col['shipping_state']] ?? ''),
            'shipping_country' => sanitize_text_field($row[$col['shipping_country']] ?? ''),
        ];
        foreach ($meta as $key => $val) {
            if ($val !== '')
                update_user_meta($user_id, $key, $val);
        }

        $created++;
        $row_results[] = [$email, 'created', $role];
    }

    wp_send_json_success(['created' => $created, 'skipped' => $skipped, 'duplicate' => $duplicate, 'errors' => $errors, 'rows' => $row_results]);
});

// ── Admin page ────────────────────────────────────────────────────────────────
function erpgulf_import_page()
{
    $nonce = wp_create_nonce('erpgulf_import_nonce');
    $branches = ['jeddah-branch' => 'Jeddah Warehouse - AME', 'qassim-branch' => 'Qasim warehouse - AME', 'khobar-branch' => 'Khobar Warehouse - AME', 'riyadh-branch' => 'Riyadh Warehouse - AME', 'dammam-branch' => 'Dammam Warehouse - AME'];
    ?>
    <div id="erpgulf-wrap">
        <header class="eg-header">
            <div class="eg-logo">
                <svg width="32" height="32" viewBox="0 0 32 32" fill="none"><rect width="32" height="32" rx="8" fill="#1e40af"/><path d="M16 8v8m0 0l-4-4m4 4l4-4M8 22h16" stroke="white" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"/></svg>
                <span>ERPGulf</span>
            </div>
            <h1>Product Importer</h1>
            <p class="eg-subtitle">Import ERPNext Data Import CSV → WooCommerce. File must be UTF-8 encoded.</p>
        </header>

        <div class="eg-tabs">
            <button class="eg-tab eg-tab-active" data-tab="products">📦 Products</button>
            <button class="eg-tab" data-tab="stock">🏭 Branch Stock</button>
            <button class="eg-tab" data-tab="price">💰 Prices</button>
            <button class="eg-tab" data-tab="clean">🧹 Clean Data</button>
            <button class="eg-tab" data-tab="customers">👥 Customers</button>
        </div>

        <!-- ── Products tab ── -->
        <div id="eg-tab-products" class="eg-tab-content"><div class="eg-body">
            <section class="eg-card" id="eg-upload-panel">
                <h2><span class="eg-dot"></span> Step 1 — Upload CSV</h2>
                <p class="eg-hint">File must be <strong>UTF-8 encoded</strong>. In Excel: File → Save As → CSV UTF-8. In Numbers: File → Export To → CSV.</p>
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
            <section class="eg-card" id="eg-preview-panel" style="display:none;">
                <h2><span class="eg-dot"></span> Step 2 — Preview</h2>
                <div class="eg-stats" id="eg-stats"></div>
                <div id="eg-diag-box" style="display:none;"></div>
                <table class="eg-preview-table"><thead><tr><th>SKU</th><th>Product Name</th><th>Compat Rows</th><th>Offer Cats</th><th>Status</th></tr></thead><tbody id="eg-preview-body"></tbody></table>
                <p class="eg-hint" id="eg-preview-note"></p>
                <div class="eg-actions" style="margin-top:20px;">
                    <button id="eg-compare-btn" class="eg-btn eg-btn-secondary"><svg width="16" height="16" fill="none" viewBox="0 0 24 24"><path d="M9 3H5a2 2 0 00-2 2v4m6-6h10a2 2 0 012 2v4M9 3v18m0 0h10a2 2 0 002-2v-4M9 21H5a2 2 0 01-2-2v-4m0 0h18" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg> Compare Changes</button>
                    <button id="eg-import-btn" class="eg-btn eg-btn-primary" style="display:none;"><svg width="16" height="16" fill="none" viewBox="0 0 24 24"><path d="M5 12h14M12 5l7 7-7 7" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg> Start Import</button>
                    <button id="eg-cancel-btn" class="eg-btn eg-btn-secondary">Cancel</button>
                </div>
            </section>
            <section class="eg-card" id="eg-compare-panel" style="display:none;">
                <h2><span class="eg-dot"></span> Field Changes</h2>
                <p class="eg-hint">Products marked <span class="eg-badge eg-badge-gray">No Changes</span> will be skipped automatically.</p>
                <div class="eg-progress-meta"><span id="eg-cmp-label">Comparing…</span><span id="eg-cmp-count"></span></div>
                <div class="eg-progress-track"><div class="eg-progress-bar eg-bar-orange" id="eg-cmp-bar"></div></div>
                <div id="eg-compare-summary" style="display:none;margin-bottom:20px;"></div>
                <div style="overflow-x:auto;"><table class="eg-preview-table"><thead><tr><th>SKU</th><th>Field</th><th>Current Value</th><th>New Value</th></tr></thead><tbody id="eg-compare-body"></tbody></table></div>
                <div class="eg-actions" style="margin-top:20px;">
                    <button id="eg-import-from-compare-btn" class="eg-btn eg-btn-primary" style="display:none;"><svg width="16" height="16" fill="none" viewBox="0 0 24 24"><path d="M5 12h14M12 5l7 7-7 7" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg> Start Import</button>
                    <label id="eg-update-all-wrap" class="eg-toggle-wrap" style="display:none;"><input type="checkbox" id="eg-update-all"><span class="eg-toggle-slider"></span><span class="eg-toggle-label">Update All <small>(ignore No Changes)</small></span></label>
                    <button id="eg-back-btn" class="eg-btn eg-btn-secondary">← Back</button>
                </div>
            </section>
            <section class="eg-card" id="eg-progress-panel" style="display:none;">
                <h2><span class="eg-dot eg-dot-active"></span> Step 3 — Importing</h2>
                <div class="eg-progress-meta"><span id="eg-prog-label">Preparing…</span><span id="eg-prog-count">0 / 0</span></div>
                <div class="eg-progress-track"><div class="eg-progress-bar" id="eg-progress-bar"></div></div>
                <div id="eg-log" class="eg-log"></div>
                <div class="eg-actions" id="eg-stop-row"><button id="eg-stop-btn" class="eg-btn eg-btn-danger"><svg width="16" height="16" fill="none" viewBox="0 0 24 24"><rect x="6" y="6" width="12" height="12" rx="2" stroke="currentColor" stroke-width="2"/></svg> Stop Import</button></div>
                <div id="eg-done-row" style="display:none;">
                    <div class="eg-result-box" id="eg-result-box"></div>
                    <div class="eg-actions" style="margin-top:16px;"><button id="eg-new-import-btn" class="eg-btn eg-btn-secondary">New Import</button></div>
                </div>
            </section>
        </div></div><!-- #eg-tab-products -->

        <!-- ── Branch Stock tab ── -->
        <div id="eg-tab-stock" class="eg-tab-content" style="display:none;"><div class="eg-body">
            <section class="eg-card">
                <h2><span class="eg-dot"></span> Import Branch Stock</h2>
                <p class="eg-hint">CSV format: <code>Item Code, Warehouse, Actual Qty</code> — exported directly from ERPNext. First row is header (skipped).</p>
                <div class="eg-example-box">
                    <strong>Warehouse name mapping (auto-converted):</strong><br>
                    <?php foreach ($branches as $id => $name): ?><code><?php echo esc_html($name); ?></code> → <code><?php echo esc_html($id); ?></code><br><?php endforeach; ?>
                    <br><strong>Example CSV:</strong><br>
                    <code>Item Code,Warehouse,Actual Qty</code><br>
                    <code>J I F001 000050,Jeddah Warehouse - AME,5</code><br>
                    <code>J I F001 000050,Khobar Warehouse - AME,3</code>
                </div>
                <div class="eg-upload-zone" id="eg-stock-drop-zone">
                    <svg width="40" height="40" fill="none" viewBox="0 0 24 24"><path d="M12 3v13m0 0l-4-4m4 4l4-4" stroke="#94a3b8" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/><path d="M5 20h14" stroke="#94a3b8" stroke-width="1.5" stroke-linecap="round"/></svg>
                    <p>Drag & drop Stock CSV here, or <label for="eg-stock-file-input" class="eg-file-label">browse</label></p>
                    <input type="file" id="eg-stock-file-input" accept=".csv" style="display:none;">
                    <p id="eg-stock-file-name" class="eg-file-name"></p>
                </div>
                <div class="eg-actions" style="margin-top:20px;"><button id="eg-stock-import-btn" class="eg-btn eg-btn-primary" disabled><svg width="16" height="16" fill="none" viewBox="0 0 24 24"><path d="M5 12h14M12 5l7 7-7 7" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg> Import Stock</button></div>
                <div id="eg-stock-status" style="display:none;" class="eg-count-result"></div>
                <div class="eg-progress-meta" id="eg-stock-progress-meta" style="display:none;margin-top:16px;"><span id="eg-stock-prog-label" style="font-weight:600;color:#1a2332;">Importing…</span><span id="eg-stock-prog-count"></span></div>
                <div class="eg-progress-track" id="eg-stock-progress-track" style="display:none;"><div class="eg-progress-bar" id="eg-stock-progress-bar"></div></div>
                <div id="eg-stock-log" class="eg-log" style="display:none;"></div>
                <div id="eg-stock-result" style="display:none;" class="eg-result-box"></div>
            </section>
        </div></div><!-- #eg-tab-stock -->

        <!-- ── Price tab ── -->
        <div id="eg-tab-price" class="eg-tab-content" style="display:none;"><div class="eg-body">
            <section class="eg-card">
                <h2><span class="eg-dot"></span> Import Prices</h2>
                <p class="eg-hint">CSV format: <code>SKU, regular_price, sale_price</code> — one row per product. Leave sale_price blank to clear it. First row is header (skipped).</p>
                <div class="eg-example-box">
                    <strong>Example:</strong><br>
                    <code>SKU,regular_price,sale_price</code><br>
                    <code>A I P002 000292,99.00,79.00</code><br>
                    <code>K I Fahmaat 000001,149.00,</code>
                </div>
                <div class="eg-upload-zone" id="eg-price-drop-zone">
                    <svg width="40" height="40" fill="none" viewBox="0 0 24 24"><path d="M12 3v13m0 0l-4-4m4 4l4-4" stroke="#94a3b8" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/><path d="M5 20h14" stroke="#94a3b8" stroke-width="1.5" stroke-linecap="round"/></svg>
                    <p>Drag & drop Price CSV here, or <label for="eg-price-file-input" class="eg-file-label">browse</label></p>
                    <input type="file" id="eg-price-file-input" accept=".csv" style="display:none;">
                    <p id="eg-price-file-name" class="eg-file-name"></p>
                </div>
                <div class="eg-actions" style="margin-top:20px;"><button id="eg-price-import-btn" class="eg-btn eg-btn-primary" disabled><svg width="16" height="16" fill="none" viewBox="0 0 24 24"><path d="M5 12h14M12 5l7 7-7 7" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg> Import Prices</button></div>
                <div id="eg-price-status" style="display:none;" class="eg-count-result"></div>
                <div class="eg-progress-meta" id="eg-price-progress-meta" style="display:none;margin-top:16px;"><span id="eg-price-prog-label" style="font-weight:600;color:#1a2332;">Importing…</span><span id="eg-price-prog-count"></span></div>
                <div class="eg-progress-track" id="eg-price-progress-track" style="display:none;"><div class="eg-progress-bar" id="eg-price-progress-bar"></div></div>
                <div id="eg-price-log" class="eg-log" style="display:none;"></div>
                <div id="eg-price-result" style="display:none;" class="eg-result-box"></div>
            </section>
        </div></div><!-- #eg-tab-price -->

        <!-- ── Clean Data tab ── -->
        <div id="eg-tab-clean" class="eg-tab-content" style="display:none;"><div class="eg-body">
            <section class="eg-card">
                <h2><span class="eg-dot"></span> 🧹 Clean Compatibility Data</h2>
                <p class="eg-hint">Fixes brand-prefixed model names across all WooCommerce products and the vehicle fitments table, then clears all caches.</p>
                <div class="eg-example-box">
                    <strong>What this does:</strong><br>
                    1. Scans all <code>add_compactable_details</code> postmeta — strips brand prefix from model<br>
                    &nbsp;&nbsp;&nbsp;e.g. <code>بنتلي فلاينج سبير</code> → <code>فلاينج سبير</code><br>
                    2. Fixes <code>wp_adv_product_fitments</code> table (used by the model dropdown filter)<br>
                    3. Clears WooCommerce transients and object cache<br><br>
                    ✅ Safe to run multiple times — only fixes what needs fixing.
                </div>
                <div class="eg-actions" style="margin-top:20px;">
                    <button id="eg-clean-start-btn" class="eg-btn eg-btn-primary">
                        <svg width="16" height="16" fill="none" viewBox="0 0 24 24"><path d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>
                        Start Scan & Fix
                    </button>
                </div>
                <div class="eg-progress-meta" id="eg-clean-progress-meta" style="display:none;margin-top:20px;">
                    <span id="eg-clean-prog-label" style="font-weight:600;color:#1a2332;">Scanning…</span>
                    <span id="eg-clean-prog-count"></span>
                </div>
                <div class="eg-progress-track" id="eg-clean-progress-track" style="display:none;"><div class="eg-progress-bar" id="eg-clean-progress-bar"></div></div>
                <div id="eg-clean-log" class="eg-log" style="display:none;margin-top:12px;"></div>
                <div id="eg-clean-result" style="display:none;" class="eg-result-box"></div>
            </section>
        </div></div><!-- #eg-tab-clean -->

    <!-- ── Customers tab ── -->
        <div id="eg-tab-customers" class="eg-tab-content" style="display:none;"><div class="eg-body">
            <section class="eg-card">
                <h2><span class="eg-dot"></span> Import Customers</h2>
                <p class="eg-hint">Upload a WooCommerce user export CSV. Existing customers (matched by email) are skipped. Passwords are preserved as-is.</p>
                <div class="eg-example-box">
                    <strong>Supported roles imported:</strong> <code>customer</code>, <code>salesman</code> only — admins and shop managers are skipped for safety.<br><br>
                    <strong>Required columns (WooCommerce user export format):</strong><br>
                    <code>user_login, user_pass, user_email, display_name, first_name, last_name, roles</code><br>
                    <code>billing_first_name, billing_last_name, billing_phone, billing_address_1, billing_city, billing_country</code>
                </div>
                
                <div class="eg-upload-zone" id="eg-cust-drop-zone">
                    <svg width="40" height="40" fill="none" viewBox="0 0 24 24"><path d="M12 3v13m0 0l-4-4m4 4l4-4" stroke="#94a3b8" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/><path d="M5 20h14" stroke="#94a3b8" stroke-width="1.5" stroke-linecap="round"/></svg>
                    <p>Drag & drop Customer CSV here, or <label for="eg-cust-file-input" class="eg-file-label">browse</label></p>
                    <input type="file" id="eg-cust-file-input" accept=".csv" style="display:none;">
                    <p id="eg-cust-file-name" class="eg-file-name"></p>
                </div>
                <div class="eg-actions" style="margin-top:20px;">
                    <button id="eg-cust-import-btn" class="eg-btn eg-btn-primary" disabled>
                        <svg width="16" height="16" fill="none" viewBox="0 0 24 24"><path d="M5 12h14M12 5l7 7-7 7" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>
                        Start Import
                    </button>
                    <button id="eg-cust-resume-btn" class="eg-btn eg-btn-success" style="display:none;">
                            <svg width="16" height="16" fill="none" viewBox="0 0 24 24"><path d="M5 3l14 9-14 9V3z" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>
                        Resume from row <span id="eg-cust-resume-row">0</span>
                    </button>
                </div>
                <p id="eg-cust-resume-hint" style="display:none;font-size:12px;color:#f59e0b;margin-top:8px;">
                    ⚡ Previous import stopped at row <strong id="eg-cust-resume-row2">0</strong> / 25466. Upload the same file and click Resume to continue.
                </p>
                <div class="eg-progress-meta" id="eg-cust-progress-meta" style="display:none;margin-top:16px;">
                    <span id="eg-cust-prog-label" style="font-weight:600;color:#1a2332;">Importing…</span>
                    <span id="eg-cust-prog-count"></span>
                </div>
                <div class="eg-progress-track" id="eg-cust-progress-track" style="display:none;"><div class="eg-progress-bar" id="eg-cust-progress-bar"></div></div>
                <div id="eg-cust-log" class="eg-log" style="display:none;"></div>
                <div id="eg-cust-result" style="display:none;" class="eg-result-box"></div>
            </section>
        </div></div><!-- #eg-tab-customers -->

    </div><!-- #erpgulf-wrap -->

    <script>
    (function($){
        const NONCE='<?php echo esc_js($nonce); ?>';
        const AJAX='<?php echo esc_js(admin_url('admin-ajax.php')); ?>';
        const BATCH=50, BATCH_SIMPLE=200;
        let importKey='',totalItems=0,processed=0,running=false;
        let totals={created:0,updated:0,skipped:0,errors:[]};
        let selectedFile=null;

        // ── Tab switching ─────────────────────────────────────────────────────
        $('.eg-tab').on('click',function(){
            $('.eg-tab').removeClass('eg-tab-active');$(this).addClass('eg-tab-active');
            $('.eg-tab-content').hide();$('#eg-tab-'+$(this).data('tab')).show();
        });

        // ── Products ──────────────────────────────────────────────────────────
        $('#eg-file-input').on('change',function(){selectedFile=this.files[0];if(selectedFile){$('#eg-file-name').text(selectedFile.name);$('#eg-upload-btn').prop('disabled',false);}});
        const dz=document.getElementById('eg-drop-zone');
        dz.addEventListener('dragover',e=>{e.preventDefault();dz.classList.add('eg-drag-over');});
        dz.addEventListener('dragleave',()=>dz.classList.remove('eg-drag-over'));
        dz.addEventListener('drop',e=>{e.preventDefault();dz.classList.remove('eg-drag-over');const f=e.dataTransfer.files[0];if(f&&f.name.endsWith('.csv')){selectedFile=f;$('#eg-file-name').text(f.name);$('#eg-upload-btn').prop('disabled',false);}});

        $('#eg-upload-btn').on('click',function(){
            if(!selectedFile)return;
            const $btn=$(this).prop('disabled',true).text('Uploading…');$('#eg-upload-status').hide();
            const fd=new FormData();fd.append('action','erpgulf_import_upload');fd.append('nonce',NONCE);fd.append('csv_file',selectedFile);
            $.ajax({url:AJAX,type:'POST',data:fd,processData:false,contentType:false})
            .done(function(r){if(!r.success){$('#eg-upload-status').html('<span class="eg-error" style="white-space:pre-wrap">❌ '+(r.data||'Error')+'</span>').show();return;}showPreview(r.data);})
            .fail(function(xhr){$('#eg-upload-status').html('<span class="eg-error">❌ Upload failed ('+xhr.status+')</span>').show();})
            .always(function(){$btn.prop('disabled',false).html('<svg width="16" height="16" fill="none" viewBox="0 0 24 24"><path d="M21 15v4a2 2 0 01-2 2H5a2 2 0 01-2-2v-4M17 8l-5-5-5 5M12 3v13" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg> Upload & Analyse');});
        });

        function showPreview(d){
            importKey=d.key;totalItems=d.total;
            $('#eg-stats').html('<div class="eg-stat"><span>'+d.total+'</span><label>Total Products</label></div><div class="eg-stat eg-stat-green"><span>'+d.new+'</span><label>New (create)</label></div><div class="eg-stat eg-stat-blue"><span>'+d.existing+'</span><label>Existing (update)</label></div><div class="eg-stat"><span>'+d.compat_rows+'</span><label>Compat Rows</label></div><div class="eg-stat"><span>'+d.file_size+'</span><label>File Size</label></div>');
            if(d.diagnostics&&d.diagnostics.length){let h='<div class="eg-diag"><strong>📋 File Analysis:</strong><ul>';d.diagnostics.forEach(l=>{h+='<li>'+l+'</li>';});h+='</ul></div>';$('#eg-diag-box').html(h).show();}
            const tbody=$('#eg-preview-body').empty();
            d.preview.forEach(row=>{const badge=d.existing>0?'<span class="eg-badge eg-badge-blue">Update</span>':'<span class="eg-badge eg-badge-green">New</span>';tbody.append('<tr><td><code>'+row.sku+'</code></td><td>'+row.title+'</td><td>'+row.compat+'</td><td>'+row.offer+'</td><td>'+badge+'</td></tr>');});
            $('#eg-preview-note').text('Showing first '+Math.min(5,d.total)+' of '+d.total+' products.');
            $('#eg-upload-panel').addClass('eg-dimmed');$('#eg-preview-panel').show();
        }

        $('#eg-cancel-btn').on('click',function(){$('#eg-preview-panel').hide();$('#eg-upload-panel').removeClass('eg-dimmed');});

        let cmpStats={new:0,changed:0,same:0};
        $('#eg-compare-btn').on('click',function(){
            cmpStats={new:0,changed:0,same:0};$('#eg-compare-body').empty();$('#eg-compare-summary').hide();$('#eg-import-from-compare-btn').hide();$('#eg-update-all-wrap').hide();
            $('#eg-cmp-bar').css('width','0%');$('#eg-cmp-label').text('Comparing…');$('#eg-cmp-count').text('');
            $('#eg-preview-panel').addClass('eg-dimmed');$('#eg-compare-panel').show();
            $('html,body').animate({scrollTop:$('#eg-compare-panel').offset().top-20});runCompare(0);
        });

        function runCompare(offset){
            $.post(AJAX,{action:'erpgulf_import_compare',nonce:NONCE,key:importKey,offset:offset})
            .done(function(r){
                if(!r.success){$('#eg-cmp-label').text('❌ '+(r.data||'Compare failed'));return;}
                const d=r.data,tbody=$('#eg-compare-body');
                d.results.forEach(row=>{
                    if(row.status==='new'){cmpStats.new++;tbody.append('<tr><td><code>'+row.sku+'</code></td><td colspan="3"><span class="eg-badge eg-badge-green">New — all fields will be created</span></td></tr>');}
                    else if(row.status==='same'){cmpStats.same++;tbody.append('<tr style="opacity:.5"><td><code>'+row.sku+'</code></td><td colspan="3"><span class="eg-badge eg-badge-gray">No Changes — will be skipped</span></td></tr>');}
                    else{cmpStats.changed++;row.changes.forEach((ch,i)=>{const sc=i===0?'<td rowspan="'+row.changes.length+'"><code>'+row.sku+'</code></td>':'';tbody.append('<tr>'+sc+'<td><strong>'+ch.field+'</strong></td><td class="eg-old-val">'+ch.old+'</td><td class="eg-new-val">'+ch.new+'</td></tr>');});}
                });
                const pct=Math.round(d.processed/d.total*100);$('#eg-cmp-bar').css('width',pct+'%');$('#eg-cmp-count').text(d.processed+' / '+d.total);
                if(d.done){
                    $('#eg-cmp-label').text('Compare complete ✓');$('#eg-cmp-count').text(d.total+' / '+d.total);
                    $('#eg-compare-summary').html('<div style="display:flex;gap:12px;flex-wrap:wrap"><div class="eg-stat eg-stat-green"><span>'+cmpStats.new+'</span><label>New</label></div><div class="eg-stat eg-stat-blue"><span>'+cmpStats.changed+'</span><label>Will Change</label></div><div class="eg-stat"><span style="color:#64748b">'+cmpStats.same+'</span><label>No Changes (skip)</label></div></div>').show();
                    $('#eg-import-from-compare-btn').show();$('#eg-update-all-wrap').show();$('#eg-import-btn').show();
                }else runCompare(offset+20);
            })
            .fail(function(){$('#eg-cmp-label').text('❌ Server error during compare.');});
        }

        $('#eg-back-btn').on('click',function(){$('#eg-compare-panel').hide();$('#eg-preview-panel').removeClass('eg-dimmed');});
        $('#eg-import-from-compare-btn').on('click',function(){$('#eg-import-btn').trigger('click');});

        $('#eg-import-btn').on('click',function(){
            if(running)return;
            running=true;processed=0;totals={created:0,updated:0,skipped:0,errors:[]};
            $('#eg-preview-panel').addClass('eg-dimmed');$('#eg-progress-panel').show();$('#eg-stop-row').show();$('#eg-done-row').hide();$('#eg-log').empty();
            setProgress(0,totalItems,'Starting…');log('Starting import of '+totalItems+' products…');runBatch(0);
        });

        function runBatch(offset){
            if(!running)return;
            const updateAll=$('#eg-update-all').is(':checked')?1:0;
            $.post(AJAX,{action:'erpgulf_import_batch',nonce:NONCE,key:importKey,offset:offset,batch:BATCH,update_all:updateAll})
            .done(function(r){
                if(!running)return;if(!r.success)return abort(r.data||'Batch error.');
                processed+=r.data.processed;totals.created+=r.data.created;totals.updated+=r.data.updated;totals.skipped+=r.data.skipped;totals.errors=totals.errors.concat(r.data.errors||[]);
                log('Batch — ✅ Created: '+r.data.created+'  🔄 Updated: '+r.data.updated+'  ⏭ Skipped: '+r.data.skipped+(r.data.errors.length?'  ❌ '+r.data.errors.length+' errors':''));
                setProgress(processed,totalItems,'Importing…');
                if(r.data.done)finish(r.data.log_url||'');else runBatch(offset+BATCH);
            })
            .fail(function(){abort('Server error.');});
        }

        function finish(logUrl){running=false;setProgress(totalItems,totalItems,'Import complete ✓');$('#eg-stop-row').hide();showResult(logUrl);}
        function abort(msg){running=false;log('❌ '+msg);setProgress(processed,totalItems,'Stopped');$('#eg-stop-row').hide();showResult('');}

        function showResult(logUrl){
            const errHtml=totals.errors.length?'<div class="eg-errors"><strong>Errors:</strong><ul>'+totals.errors.map(e=>'<li>'+e+'</li>').join('')+'</ul></div>':'';
            const logBtn=logUrl?'<div style="margin-top:16px"><a href="'+logUrl+'" target="_blank" class="eg-btn eg-btn-success"><svg width="16" height="16" fill="none" viewBox="0 0 24 24"><path d="M12 3v13m0 0l-4-4m4 4l4-4" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/><path d="M5 20h14" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg> Download Import Log (CSV)</a></div>':'';
            $('#eg-result-box').html('<div class="eg-result-stats"><div class="eg-stat eg-stat-green"><span>'+totals.created+'</span><label>Created</label></div><div class="eg-stat eg-stat-blue"><span>'+totals.updated+'</span><label>Updated</label></div><div class="eg-stat"><span>'+totals.skipped+'</span><label>Skipped</label></div><div class="eg-stat eg-stat-red"><span>'+totals.errors.length+'</span><label>Errors</label></div></div>'+errHtml+logBtn);
            $('#eg-done-row').show();
        }

        $('#eg-stop-btn').on('click',function(){if(!running)return;running=false;log('⏹ Stopped after '+processed+'/'+totalItems);setProgress(processed,totalItems,'Stopped');$('#eg-stop-row').hide();showResult('');});
        $('#eg-new-import-btn').on('click',function(){running=false;processed=0;importKey='';selectedFile=null;$('#eg-file-name').text('');$('#eg-upload-btn').prop('disabled',true);$('#eg-progress-panel,#eg-preview-panel').hide();$('#eg-upload-panel').removeClass('eg-dimmed');$('#eg-log').empty();});

        function setProgress(done,total,label){const pct=total>0?Math.min(100,Math.round(done/total*100)):0;$('#eg-progress-bar').css('width',pct+'%');$('#eg-prog-label').text(label);$('#eg-prog-count').text(total>0?done+' / '+total:'');}
        function log(msg){const $l=$('#eg-log');$l.append('<div class="eg-log-line">'+msg+'</div>');$l.scrollTop($l[0].scrollHeight);}

        // ── Generic CSV importer ──────────────────────────────────────────────
        function buildCsvBlob(header,rows){
            let csv='\uFEFF';
            csv+=header.map(h=>'"'+h+'"').join(',')+'\n';
            rows.forEach(r=>{csv+=r.map(v=>'"'+(String(v||'')).replace(/"/g,'""')+'"').join(',')+'\n';});
            return new Blob([csv],{type:'text/csv;charset=utf-8;'});
        }

        function setupSimpleImporter(opts){
            let file=null,allLogRows=[];
            $('#'+opts.fileInput).on('change',function(){file=this.files[0];if(file){$('#'+opts.fileName).text(file.name);$('#'+opts.importBtn).prop('disabled',false);}});
            const dz=document.getElementById(opts.dropZone);
            dz.addEventListener('dragover',e=>{e.preventDefault();dz.classList.add('eg-drag-over');});
            dz.addEventListener('dragleave',()=>dz.classList.remove('eg-drag-over'));
            dz.addEventListener('drop',e=>{e.preventDefault();dz.classList.remove('eg-drag-over');const f=e.dataTransfer.files[0];if(f&&f.name.endsWith('.csv')){file=f;$('#'+opts.fileName).text(f.name);$('#'+opts.importBtn).prop('disabled',false);}});
            $('#'+opts.importBtn).on('click',function(){
                if(!file)return;
                const $btn=$(this).prop('disabled',true).text('Reading…');
                $('#'+opts.statusEl).hide();$('#'+opts.logEl).empty().hide();$('#'+opts.resultEl).hide();allLogRows=[];
                const reader=new FileReader();
                reader.onload=function(e){
                    const text=e.target.result;
                    const lines=text.split(/\r?\n/).filter(l=>l.trim());
                    const rows=lines.slice(1).map(l=>{
                        const r=[];let cur='',inQ=false;
                        for(let i=0;i<l.length;i++){if(l[i]==='"'){inQ=!inQ;}else if(l[i]===','&&!inQ){r.push(cur.trim());cur='';}else{cur+=l[i];}}
                        r.push(cur.trim());return r;
                    }).filter(r=>r.length>=opts.minCols&&r[0]);
                    if(!rows.length){$('#'+opts.statusEl).html('<span class="eg-error">❌ No valid data rows found.</span>').show();$btn.prop('disabled',false).text(opts.btnLabel);return;}
                    $('#'+opts.progressMeta).show();$('#'+opts.progressTrack).show();$('#'+opts.logEl).show();$btn.text('Importing…');
                    let offset=0,updated=0,skipped=0,allErrors=[];
                    function runBatch(){
                        const slice=rows.slice(offset,offset+BATCH_SIMPLE);
                        if(!slice.length){finish();return;}
                        $.post(AJAX,{action:opts.action,nonce:NONCE,rows:slice})
                        .done(function(r){
                            if(!r.success){$('#'+opts.logEl).append('<div class="eg-log-line">❌ '+(r.data||'Server error')+'</div>');finish();return;}
                            const d=r.data;
                            updated+=d.updated;skipped+=d.skipped;allErrors=allErrors.concat(d.errors||[]);
                            if(d.rows&&d.rows.length) d.rows.forEach(row=>allLogRows.push(row));
                            offset+=BATCH_SIMPLE;
                            const pct=Math.min(100,Math.round(offset/rows.length*100));
                            $('#'+opts.progressBar).css('width',pct+'%');$('#'+opts.progLabel).text('Importing…');$('#'+opts.progCount).text(Math.min(offset,rows.length)+' / '+rows.length);
                            $('#'+opts.logEl).append('<div class="eg-log-line">✅ Updated: '+d.updated+'  ⏭ Skipped: '+d.skipped+(d.errors.length?'  ❌ Errors: '+d.errors.length:'')+'</div>');
                            $('#'+opts.logEl).scrollTop($('#'+opts.logEl)[0].scrollHeight);
                            runBatch();
                        })
                        .fail(function(){$('#'+opts.logEl).append('<div class="eg-log-line">❌ Server error</div>');finish();});
                    }
                    function finish(){
                        $('#'+opts.progressBar).css('width','100%');$('#'+opts.progLabel).text('Done ✓');
                        const blob=buildCsvBlob(opts.logHeader,allLogRows);
                        const url=URL.createObjectURL(blob);
                        const ts=new Date().toISOString().slice(0,16).replace('T','_').replace(/:/g,'-');
                        const errHtml=allErrors.length?'<div class="eg-errors"><strong>Errors:</strong><ul>'+allErrors.map(e=>'<li>'+e+'</li>').join('')+'</ul></div>':'';
                        const logBtn='<div style="margin-top:16px"><a href="'+url+'" download="'+opts.logFilename+'-'+ts+'.csv" class="eg-btn eg-btn-success"><svg width="16" height="16" fill="none" viewBox="0 0 24 24"><path d="M12 3v13m0 0l-4-4m4 4l4-4" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/><path d="M5 20h14" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg> Download Log (CSV)</a></div>';
                        $('#'+opts.resultEl).html('<div class="eg-result-stats" style="display:flex;gap:12px;flex-wrap:wrap;margin-bottom:12px"><div class="eg-stat eg-stat-blue"><span>'+updated+'</span><label>Updated</label></div><div class="eg-stat"><span>'+skipped+'</span><label>Skipped</label></div><div class="eg-stat eg-stat-red"><span>'+allErrors.length+'</span><label>Errors</label></div></div>'+errHtml+logBtn).show();
                        $btn.prop('disabled',false).text(opts.btnLabel);
                    }
                    runBatch();
                };
                reader.readAsText(file,'UTF-8');$btn.prop('disabled',true).text('Importing…');
            });
        }

        setupSimpleImporter({fileInput:'eg-stock-file-input',dropZone:'eg-stock-drop-zone',fileName:'eg-stock-file-name',importBtn:'eg-stock-import-btn',statusEl:'eg-stock-status',progressMeta:'eg-stock-progress-meta',progressTrack:'eg-stock-progress-track',progressBar:'eg-stock-progress-bar',progLabel:'eg-stock-prog-label',progCount:'eg-stock-prog-count',logEl:'eg-stock-log',resultEl:'eg-stock-result',action:'erpgulf_import_stock',minCols:3,btnLabel:'Import Stock',logHeader:['SKU','Branch (WooCommerce ID)','Qty','Status','Note'],logFilename:'stock-import-log'});
        setupSimpleImporter({fileInput:'eg-price-file-input',dropZone:'eg-price-drop-zone',fileName:'eg-price-file-name',importBtn:'eg-price-import-btn',statusEl:'eg-price-status',progressMeta:'eg-price-progress-meta',progressTrack:'eg-price-progress-track',progressBar:'eg-price-progress-bar',progLabel:'eg-price-prog-label',progCount:'eg-price-prog-count',logEl:'eg-price-log',resultEl:'eg-price-result',action:'erpgulf_import_price',minCols:2,btnLabel:'Import Prices',logHeader:['SKU','Regular Price','Sale Price','Status','Reason'],logFilename:'price-import-log'});

        // ── Clean Data tab ────────────────────────────────────────────────────
        let cleanRunning=false;
        $('#eg-clean-start-btn').on('click',function(){
            if(cleanRunning)return;
            cleanRunning=true;
            const $btn=$(this).prop('disabled',true).text('Running…');
            $('#eg-clean-progress-meta,#eg-clean-progress-track,#eg-clean-log').show();
            $('#eg-clean-result').hide();
            $('#eg-clean-log').empty();
            $('#eg-clean-progress-bar').css('width','0%');
            $('#eg-clean-prog-label').text('Scanning…');
            let totalScanned=0,totalFixed=0,totalFitments=0,grandTotal=0;

            function runCleanBatch(offset){
                $.post(AJAX,{action:'erpgulf_clean_compat',nonce:NONCE,offset:offset})
                .done(function(r){
                    if(!r.success){$('#eg-clean-log').append('<div class="eg-log-line">❌ '+(r.data||'Error')+'</div>');finish();return;}
                    const d=r.data;
                    grandTotal=d.total;
                    totalScanned+=d.scanned;
                    totalFixed+=d.fixed;
                    totalFitments+=d.fitments_fixed||0;
                    if(d.log&&d.log.length){
                        d.log.forEach(line=>{
                            const color=line.startsWith('[cache]')?'#94a3b8':line.startsWith('[fitments]')?'#60a5fa':'#fbbf24';
                            $('#eg-clean-log').append('<div class="eg-log-line" style="color:'+color+';">'+line+'</div>');
                        });
                        $('#eg-clean-log').scrollTop($('#eg-clean-log')[0].scrollHeight);
                    }
                    const pct=grandTotal>0?Math.min(100,Math.round(totalScanned/grandTotal*100)):100;
                    $('#eg-clean-progress-bar').css('width',pct+'%');
                    $('#eg-clean-prog-count').text(totalScanned+' / '+grandTotal+' products');
                    if(d.done)finish();
                    else runCleanBatch(offset+50);
                })
                .fail(function(){$('#eg-clean-log').append('<div class="eg-log-line">❌ Server error</div>');finish();});
            }

            function finish(){
                cleanRunning=false;
                $('#eg-clean-progress-bar').css('width','100%');
                $('#eg-clean-prog-label').text('Done ✓');
                let msg='<div style="display:flex;gap:12px;flex-wrap:wrap;margin-bottom:12px">';
                msg+='<div class="eg-stat eg-stat-'+(totalFixed>0?'blue':'')+'"><span>'+totalFixed+'</span><label>Postmeta Fixed</label></div>';
                msg+='<div class="eg-stat eg-stat-'+(totalFitments>0?'blue':'')+'"><span>'+totalFitments+'</span><label>Fitments Fixed</label></div>';
                msg+='<div class="eg-stat"><span>'+totalScanned+'</span><label>Products Scanned</label></div>';
                msg+='</div>';
                msg+='<p style="color:#16a34a;font-weight:600;margin:0;">✅ Done — cache cleared. Refresh the shop to verify the model dropdown.</p>';
                $('#eg-clean-result').html('<div style="padding:16px;">'+msg+'</div>').show();
                $btn.prop('disabled',false).html('<svg width="16" height="16" fill="none" viewBox="0 0 24 24"><path d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg> Start Scan & Fix');
            }

            runCleanBatch(0);
        });

    // ── Customers tab ─────────────────────────────────────────────────────
        (function(){
            let custFile=null, allCustLogRows=[];
            const BATCH_CUST=20;

            $('#eg-cust-file-input').on('change',function(){
                custFile=this.files[0];
                if(custFile){
                    $('#eg-cust-file-name').text(custFile.name);
                    $('#eg-cust-import-btn').prop('disabled',false);
                    // Clear ALL resume keys when new file selected
                    Object.keys(localStorage).filter(k=>k.startsWith('eg_cust_offset_')).forEach(k=>localStorage.removeItem(k));
                    $('#eg-cust-resume-btn').hide();
                    $('#eg-cust-resume-hint').hide();
                }
            });
            const custDz=document.getElementById('eg-cust-drop-zone');
            custDz.addEventListener('dragover',e=>{e.preventDefault();custDz.classList.add('eg-drag-over');});
            custDz.addEventListener('dragleave',()=>custDz.classList.remove('eg-drag-over'));
            custDz.addEventListener('drop',e=>{
                e.preventDefault();custDz.classList.remove('eg-drag-over');
                const f=e.dataTransfer.files[0];
                if(f&&f.name.endsWith('.csv')){custFile=f;$('#eg-cust-file-name').text(f.name);$('#eg-cust-import-btn').prop('disabled',false);}
            });

            // Check for saved resume point on page load
            function checkResume(){
                const keys=Object.keys(localStorage).filter(k=>k.startsWith('eg_cust_offset_'));
                // Clean up stale keys with offset=0 (failed before even starting)
                keys.forEach(k=>{
                    if(parseInt(localStorage.getItem(k)||'0')===0) localStorage.removeItem(k);
                });
                const validKeys=keys.filter(k=>localStorage.getItem(k)&&parseInt(localStorage.getItem(k))>0);
                if(validKeys.length>0){
                    const savedOffset=parseInt(localStorage.getItem(validKeys[0])||'0');
                    $('#eg-cust-resume-row').text(savedOffset);
                    $('#eg-cust-resume-row2').text(savedOffset);
                    $('#eg-cust-resume-btn').show().prop('disabled',false);
                    $('#eg-cust-resume-hint').show();
                }
            }
            checkResume();

            $('#eg-cust-resume-btn').on('click',function(){
                if(!custFile){
                    alert('Please upload the same CSV file first, then click Resume.');
                    return;
                }
                $('#eg-cust-import-btn').trigger('click');
            });

            $('#eg-cust-import-btn').on('click',function(){
                if(!custFile)return;
                const $btn=$(this).prop('disabled',true).text('Reading…');
                $('#eg-cust-log').empty().hide();$('#eg-cust-result').hide();allCustLogRows=[];

                const reader=new FileReader();
                reader.onload=function(e){
                    const text=e.target.result;
                    const lines=text.split(/\r?\n/).filter(l=>l.trim());
                    function parseCSVLine(line){
                        const r=[];let cur='',inQ=false;
                        for(let i=0;i<line.length;i++){
                            if(line[i]==='"'){inQ=!inQ;}
                            else if(line[i]===','&&!inQ){r.push(cur);cur='';}
                            else{cur+=line[i];}
                        }
                        r.push(cur);return r;
                    }
                    const allRows=lines.slice(1).map(parseCSVLine);
                    const rows=allRows.filter(r=>r.length>5&&r[5]);
                    // Log pre-filtered rows (no email, empty rows)
                    allRows.forEach(r=>{
                        if(!r[5]||r[5].trim()===''){
                            allCustLogRows.push([r[5]||'(empty)', 'skipped', 'No email in CSV row']);
                        }
                    });
                    if(!rows.length){
                        $('#eg-cust-log').append('<div class="eg-log-line">❌ No valid rows found.</div>').show();
                        $btn.prop('disabled',false).text('Import Customers');return;
                    }
                    $('#eg-cust-progress-meta,#eg-cust-progress-track,#eg-cust-log').show();
                    $('#eg-cust-prog-label').text('Total rows in CSV: '+rows.length+' — Importing…');
                    $btn.text('Importing…');
                    const resumeKey='eg_cust_offset_'+custFile.name.replace(/\W/g,'_');
                    let offset=parseInt(localStorage.getItem(resumeKey)||'0');
                    let created=0,skipped=0,duplicate=0,allErrors=[];
                    $('#eg-cust-resume-btn').hide();
                    $('#eg-cust-resume-hint').hide();
                    if(offset>0){
                        $('#eg-cust-log').append('<div class="eg-log-line" style="color:#fbbf24;">⚡ Resuming from row '+offset+' of '+rows.length+'…</div>');
                    } else {
                        $('#eg-cust-log').append('<div class="eg-log-line" style="color:#60a5fa;">🚀 Starting fresh import of '+rows.length+' rows…</div>');
                    }
                    function runBatch(){
                        const slice=rows.slice(offset,offset+BATCH_CUST);
                        if(!slice.length){
                            if(offset>=rows.length){
                                finish();
                            } else {
                                // Shouldn't happen — log and finish
                                $('#eg-cust-log').append('<div class="eg-log-line" style="color:#fbbf24;">⚠️ No more rows at offset '+offset+' — done.</div>');
                                finish();
                            }
                            return;
                        }
                        $.post(AJAX,{action:'erpgulf_import_customers',nonce:NONCE,rows_json:JSON.stringify(slice)})
                        .done(function(r){
                            if(!r.success){$('#eg-cust-log').append('<div class="eg-log-line">❌ '+(r.data||'Server error')+'</div>');finish();return;}
                            const d=r.data;
                            created+=d.created;skipped+=d.skipped;duplicate+=d.duplicate;
                            allErrors=allErrors.concat(d.errors||[]);
                            if(d.rows)d.rows.forEach(row=>allCustLogRows.push(row));
                            // Log roles skipped client-side (admins etc shown in server response)
                            offset+=BATCH_CUST;
                            localStorage.setItem(resumeKey, offset);
                            const totalProcessed=created+duplicate+skipped;
                            const pct=Math.min(100,Math.round(offset/rows.length*100));
                            $('#eg-cust-progress-bar').css('width',pct+'%');
                            $('#eg-cust-prog-label').text('Total rows: '+rows.length+' — Importing…');
                            $('#eg-cust-prog-count').text('Processed: '+totalProcessed+' / '+rows.length+' (✅ '+created+' new  ⏭ '+duplicate+' dupes  ➖ '+skipped+' skipped)');
                            const totalSoFar=created+duplicate+skipped;
                    $('#eg-cust-log').append('<div class="eg-log-line">['+totalSoFar+'/'+rows.length+'] ✅ Created: '+d.created+'  ⏭ Dupes: '+d.duplicate+'  ➖ Skipped: '+d.skipped+(d.errors.length?'  ❌ '+d.errors.length+' errors':'')+'</div>');
                    $('#eg-cust-log').scrollTop($('#eg-cust-log')[0].scrollHeight);
                            runBatch();
                        })
                        .fail(function(){
                            $('#eg-cust-log').append('<div class="eg-log-line">❌ Server error — import paused at row '+offset+'. Upload the same file and click Resume.</div>');
                            localStorage.setItem(resumeKey, offset);
                            $('#eg-cust-resume-row').text(offset);
                            $('#eg-cust-resume-row2').text(offset);
                            $('#eg-cust-resume-btn').show().prop('disabled',false);
                            $('#eg-cust-resume-hint').show();
                            $('#eg-cust-import-btn').prop('disabled',false).text('Start Import');
                        });
                    }

                    function finish(){
                        localStorage.removeItem(resumeKey);
                        $('#eg-cust-resume-btn').hide();
                        $('#eg-cust-resume-hint').hide();
                        $('#eg-cust-progress-bar').css('width','100%');
                        $('#eg-cust-prog-label').text('Done ✓');
                        const blob=buildCsvBlob(['Email','Status','Role/Reason'],allCustLogRows);
                        const url=URL.createObjectURL(blob);
                        const ts=new Date().toISOString().slice(0,16).replace('T','_').replace(/:/g,'-');
                        const errHtml=allErrors.length?'<div class="eg-errors"><strong>Errors:</strong><ul>'+allErrors.map(e=>'<li>'+e+'</li>').join('')+'</ul></div>':'';
                        const logBtn='<div style="margin-top:16px"><a href="'+url+'" download="customer-import-'+ts+'.csv" class="eg-btn eg-btn-success"><svg width="16" height="16" fill="none" viewBox="0 0 24 24"><path d="M12 3v13m0 0l-4-4m4 4l4-4" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/><path d="M5 20h14" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg> Download Log (CSV)</a></div>';
                        $('#eg-cust-result').html(
                            '<div style="display:flex;gap:12px;flex-wrap:wrap;margin-bottom:12px">'+
                            '<div class="eg-stat eg-stat-green"><span>'+created+'</span><label>Created</label></div>'+
                            '<div class="eg-stat"><span>'+duplicate+'</span><label>Duplicates</label></div>'+
                            '<div class="eg-stat"><span>'+skipped+'</span><label>Skipped</label></div>'+
                            '<div class="eg-stat eg-stat-red"><span>'+allErrors.length+'</span><label>Errors</label></div>'+
                            '</div>'+errHtml+logBtn
                        ).show();
                        $btn.prop('disabled',false).text('Import Customers');
                    }
                    runBatch();
                };
                reader.readAsText(custFile,'UTF-8');
            });
        })();

    })(jQuery);
    </script>

    <style>
    #erpgulf-wrap*{box-sizing:border-box}
    #erpgulf-wrap{font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif;max-width:960px;margin:20px 20px 40px;color:#1a2332}
    .eg-tabs{display:flex;gap:4px;margin-bottom:24px;border-bottom:2px solid #e2e8f0}
    .eg-tab{background:none;border:none;padding:10px 20px;font-size:14px;font-weight:600;color:#64748b;cursor:pointer;border-bottom:3px solid transparent;margin-bottom:-2px;transition:all .15s;border-radius:6px 6px 0 0}
    .eg-tab:hover{color:#1e40af;background:#f8fafc}
    .eg-tab-active{color:#1e40af;border-bottom-color:#1e40af;background:#fff}
    .eg-header{background:linear-gradient(135deg,#1e40af 0%,#1e3a8a 100%);border-radius:12px;padding:28px 32px;color:#fff;margin-bottom:24px;display:flex;flex-direction:column;gap:6px}
    .eg-logo{display:flex;align-items:center;gap:10px;margin-bottom:4px}
    .eg-logo span{font-weight:700;font-size:13px;letter-spacing:.08em;text-transform:uppercase;opacity:.85}
    .eg-header h1{margin:0;font-size:22px;font-weight:700;color:#fff}
    .eg-subtitle{margin:0;opacity:.75;font-size:13px}
    .eg-body{max-width:900px}
    .eg-card{background:#fff;border:1px solid #e2e8f0;border-radius:10px;padding:24px 28px;margin-bottom:20px;box-shadow:0 1px 3px rgba(0,0,0,.06)}
    .eg-card h2{margin:0 0 16px;font-size:15px;font-weight:600;display:flex;align-items:center;gap:8px}
    .eg-dot{width:8px;height:8px;border-radius:50%;background:#cbd5e1;display:inline-block;flex-shrink:0}
    .eg-dot-active{background:#1e40af;box-shadow:0 0 0 3px rgba(30,64,175,.2)}
    .eg-hint{font-size:13px;color:#64748b;margin:0 0 16px}
    .eg-example-box{background:#fffbeb;border:1px solid #fde68a;border-radius:6px;padding:12px 16px;margin-bottom:16px;font-size:12px;color:#64748b;line-height:2}
    .eg-example-box strong{color:#1a2332;display:block;margin-bottom:4px;font-size:13px}
    .eg-upload-zone{border:2px dashed #e2e8f0;border-radius:10px;padding:36px 20px;text-align:center;cursor:pointer;transition:all .2s;background:#f8fafc}
    .eg-upload-zone:hover,.eg-drag-over{border-color:#1e40af;background:#eff6ff}
    .eg-upload-zone p{margin:8px 0 0;color:#64748b;font-size:14px}
    .eg-file-label{color:#1e40af;cursor:pointer;text-decoration:underline}
    .eg-file-name{font-weight:600;color:#1a2332;margin-top:10px!important}
    .eg-stats,.eg-result-stats{display:flex;gap:12px;flex-wrap:wrap;margin-bottom:20px}
    .eg-stat{background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;padding:14px 20px;text-align:center;min-width:90px}
    .eg-stat span{display:block;font-size:26px;font-weight:700;color:#1a2332}
    .eg-stat label{font-size:11px;color:#64748b;font-weight:500}
    .eg-stat-green{border-color:#bbf7d0;background:#f0fdf4}.eg-stat-green span{color:#16a34a}
    .eg-stat-blue{border-color:#bfdbfe;background:#eff6ff}.eg-stat-blue span{color:#1e40af}
    .eg-stat-red{border-color:#fecaca;background:#fef2f2}.eg-stat-red span{color:#dc2626}
    .eg-preview-table{width:100%;border-collapse:collapse;margin-bottom:8px;font-size:13px}
    .eg-preview-table th{background:#f8fafc;padding:10px 12px;text-align:left;font-weight:600;color:#64748b;border-bottom:2px solid #e2e8f0}
    .eg-preview-table td{padding:9px 12px;border-bottom:1px solid #f1f5f9;color:#334155}
    .eg-preview-table tr:hover td{background:#f8fafc}
    .eg-preview-table code{background:#f1f5f9;padding:2px 6px;border-radius:4px;font-size:12px}
    .eg-badge{padding:2px 8px;border-radius:99px;font-size:11px;font-weight:600}
    .eg-badge-green{background:#dcfce7;color:#166534}
    .eg-badge-blue{background:#dbeafe;color:#1e40af}
    .eg-badge-gray{background:#e2e8f0;color:#475569}
    .eg-progress-meta{display:flex;justify-content:space-between;font-size:13px;color:#64748b;margin-bottom:10px}
    #eg-prog-label,#eg-cmp-label{font-weight:600;color:#1a2332}
    .eg-progress-track{height:10px;background:#e2e8f0;border-radius:99px;overflow:hidden;margin-bottom:20px}
    .eg-progress-bar{height:100%;width:0%;background:linear-gradient(90deg,#1e40af,#3b82f6);border-radius:99px;transition:width .4s ease}
    .eg-bar-orange{background:linear-gradient(90deg,#f59e0b,#fbbf24)!important}
    .eg-log{background:#0f172a;border-radius:8px;padding:14px 16px;max-height:220px;overflow-y:auto;font-family:"SF Mono",monospace;font-size:12px;color:#94a3b8;margin-bottom:20px}
    .eg-log:empty{display:none}
    .eg-log-line{padding:3px 0;border-bottom:1px solid rgba(255,255,255,.04)}
    .eg-result-box{background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;padding:20px}
    .eg-errors{margin-top:12px}.eg-errors ul{margin:6px 0 0;padding-left:18px;font-size:12px;color:#dc2626}
    .eg-actions{display:flex;gap:12px;flex-wrap:wrap;align-items:center}
    .eg-btn{display:inline-flex;align-items:center;gap:7px;padding:9px 18px;border-radius:7px;font-size:14px;font-weight:600;cursor:pointer;border:none;transition:all .15s;text-decoration:none}
    .eg-btn:disabled{opacity:.5;cursor:not-allowed}
    .eg-btn-primary{background:#1e40af;color:#fff}.eg-btn-primary:hover:not(:disabled){background:#1e3a8a;color:#fff}
    .eg-btn-secondary{background:#f1f5f9;color:#334155;border:1px solid #e2e8f0}.eg-btn-secondary:hover{background:#e2e8f0}
    .eg-btn-danger{background:#dc2626;color:#fff}.eg-btn-danger:hover{background:#b91c1c;color:#fff}
    .eg-btn-success{background:#16a34a;color:#fff}.eg-btn-success:hover{background:#15803d;color:#fff}
    .eg-count-result{margin-top:14px;padding:10px 14px;background:#eff6ff;border:1px solid #bfdbfe;border-radius:6px;font-size:14px;color:#1e40af}
    .eg-error{color:#dc2626}
    .eg-dimmed{opacity:.45;pointer-events:none;user-select:none}
    .eg-diag{background:#f8fafc;border:1px solid #e2e8f0;border-radius:8px;padding:14px 18px;margin-bottom:20px;font-size:13px}
    .eg-diag strong{display:block;margin-bottom:8px;color:#1a2332}
    .eg-diag ul{margin:0;padding-left:20px;color:#475569;line-height:1.8}
    .eg-diag li{font-family:"SF Mono",monospace;font-size:12px}
    .eg-old-val{color:#dc2626;font-size:12px;max-width:220px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
    .eg-new-val{color:#16a34a;font-size:12px;max-width:220px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
    .eg-toggle-wrap{display:inline-flex;align-items:center;gap:10px;cursor:pointer;user-select:none;padding:8px 14px;background:#f8fafc;border:1px solid #e2e8f0;border-radius:7px}
    .eg-toggle-wrap input{display:none}
    .eg-toggle-slider{width:38px;height:22px;background:#cbd5e1;border-radius:99px;position:relative;transition:background .2s;flex-shrink:0}
    .eg-toggle-slider::after{content:'';position:absolute;width:16px;height:16px;background:#fff;border-radius:50%;top:3px;left:3px;transition:transform .2s;box-shadow:0 1px 3px rgba(0,0,0,.2)}
    .eg-toggle-wrap input:checked+.eg-toggle-slider{background:#f59e0b}
    .eg-toggle-wrap input:checked+.eg-toggle-slider::after{transform:translateX(16px)}
    .eg-toggle-label{font-size:13px;font-weight:600;color:#334155}
    .eg-toggle-label small{font-weight:400;color:#64748b}
    </style>
    <?php
}
