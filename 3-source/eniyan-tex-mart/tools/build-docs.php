<?php
/* Rebuilds the three reference documents from the code, so they can never drift apart: php tools/build-docs.php
   Needs no database. */
declare(strict_types=1);
$root = dirname(__DIR__);
spl_autoload_register(function ($c) use ($root) { $f = $root . '/app/src/' . str_replace('\\', '/', substr($c, 4)) . '.php'; if (is_file($f)) require $f; });
$note = "\n> Made by `php tools/build-docs.php` from the code. Do not edit by hand.\n";
$put = function (string $f, string $s) use ($root) { file_put_contents("$root/docs/$f", $s); echo "docs/$f\n"; };

$roles = ['owner', 'manager', 'catalog', 'fulfilment', 'support', 'finance'];
$s = "# Role matrix\n$note\nChecked on the server for every admin page, action and download. Test 16a opens every screen with every role and compares the answer with this table.\n\n| Permission | " . implode(' | ', array_map('ucfirst', $roles)) . " |\n|---|" . str_repeat(':-:|', 6) . "\n";
foreach (App\Perm::MATRIX as $p => $who) $s .= "| `$p` | " . implode(' | ', array_map(fn ($r) => in_array($r, $who, true) ? '✓' : '', $roles)) . " |\n";
$s .= "\n## Extra checks on top of the role\n\n- **Password again:** downloads with full personal details, and removing a person's details.\n- **Written reason:** showing contact details, refunds, cancellations, stock corrections, downloads with personal details.\n- **Two-step sign-in:** required for every staff account.\n- The last active owner can't be removed or downgraded.\n\n## Downloads\n\n| File | Permission to see | Personal columns |\n|---|---|---|\n";
foreach (App\Exporter::SETS as $k => [$n, $p]) $s .= "| $n | `$p` | " . (implode(', ', array_keys(array_filter(App\Exporter::COLS[$k], fn ($c) => $c[1]))) ?: 'none') . " |\n";
$s .= "\nStock, Stock movements and Shipments need only that permission. Every other file also needs `reports.export` or `customers.export`.\n\nPersonal columns are masked unless the person also has `customers.export`, enters their password and gives a reason.\n";
$put('ROLE-MATRIX.md', $s);

$s = "# Metric definitions\n$note\nThe same text appears in the admin next to each figure. Every figure opens the list behind it.\n\n| Figure | Exact meaning |\n|---|---|\n";
foreach (App\Sales::DEFS as [$n, $d]) $s .= "| **$n** | $d |\n";
$s .= <<<'T'

## Rules that apply to all of them

- **Dates:** stored in UTC. Days start and end at midnight, Indian time.
- **When a sale counts:** an online order on the day of its first captured payment; a cash-on-delivery order on the day it was placed.
- **Left out:** unpaid and expired checkouts, and ₹0 replacement orders sent as an exchange.
- **Refund timing:** “Refunds paid” uses the date the refund completed. “Net merchandise sales” takes cancelled and returned pieces out of the period of the *original* order, so an old period can go down later.
- **Rounding:** all money is whole paise. GST is rounded per order line, never on the total. A part of a line (one piece out of three) is rounded down and the last piece takes the rest, so the parts always add up.
- **Rates** show the two numbers they come from. When the lower number is 0 the rate shows “—”, not 0%.
- **Four different amounts, never mixed:** booked (order total), paid (captured), delivered (value of delivered pieces), settled (received in the bank).
- **Not available:** visitor numbers and conversion rate. The shop has no visitor tracking, so these are not shown.

T;
$put('METRICS.md', $s);

/* Sample values: invented people and orders, only to show the format. */
$v = ['order' => '900001', 'placed_ist' => '2026-01-05 11:20', 'confirmed_ist' => '2026-01-05 11:24', 'customer_ref' => 'C900001', 'name' => 'Sample Person', 'email' => 'sample@example.com', 'phone' => '9000000001', 'city' => 'Sampletown', 'state' => 'Tamil Nadu', 'pin' => '600001', 'method' => 'prepaid', 'status' => 'delivered', 'payment_status' => 'paid',
    'items' => '1000.00', 'coupon_discount' => '50.00', 'delivery' => '75.00', 'cod_fee' => '0.00', 'gst_included' => '45.24', 'total' => '1025.00', 'refunded' => '0.00', 'freight_estimate' => '120.00', 'shop_paid_delivery' => '45.00', 'freight_billed' => '', 'invoice' => 'SAMPLE/0001', 'date_ist' => '2026-01-05 11:24', 'sku' => 'SAMPLE-1', 'product' => 'Sample saree', 'variant' => 'M / Blue',
    'qty_ordered' => '2', 'qty_cancelled' => '0', 'qty_delivered' => '2', 'qty_returned' => '0', 'unit_price' => '500.00', 'line_total' => '950.00', 'refund' => '0.00', 'net' => '950.00', 'code' => 'SAMPLE', 'category' => 'Sample category', 'units_ordered' => '2', 'units_cancelled' => '0', 'units_delivered' => '2', 'units_returned' => '0', 'units_net' => '2', 'buyers' => '1', 'discounts' => '50.00', 'realized' => '950.00', 'last_sale_ist' => '2026-01-05 11:24',
    'barcode' => 'SAMPLE000001', 'on_hand' => '8', 'reserved' => '1', 'available' => '7', 'incoming' => '0', 'low_at' => '2', 'sold' => '2', 'returned' => '0', 'damaged' => '0', 'price' => '500.00', 'when_ist' => '2026-01-05 11:24', 'kind' => 'sale', 'shelf_change' => '-2', 'held_change' => '-2', 'shelf_after' => '8', 'reason' => '', 'reference' => 'SAMPLE-REF', 'by' => 'system', 'type' => 'payment', 'amount' => '1025.00', 'channel' => 'upi', 'fee' => '', 'fee_gst' => '', 'settlement' => '', 'bank_reference' => '',
    'parcel' => '1', 'courier' => 'Sample Courier', 'awb' => '00012345678', 'planned_g' => '1000', 'measured_g' => '1010', 'billed_g' => '', 'size_mm' => '300x200x100', 'freight_booked' => '120.00', 'cod_amount' => '0.00', 'cod_remitted' => '', 'cod_utr' => '', 'delivered_ist' => '2026-01-08 16:05', 'email_checked' => 'yes', 'first_order_ist' => '2026-01-05 11:24', 'last_order_ist' => '2026-01-05 11:24', 'orders' => '1', 'spend_net' => '950.00', 'favourite' => 'Sample saree (2)', 'returns' => '0', 'offers' => 'active',
    'address' => 'sample@example.com', 'source' => 'checkout', 'asked_ist' => '2026-01-05 11:24', 'withdrawn_ist' => '', 'received_ist' => '2026-01-05 10:00', 'subject' => 'Sample question', 'quantity' => '10', 'priority' => 'normal', 'owner' => 'Sample Staff', 'found_ist' => '2026-01-06 00:05', 'expected' => '1025.00', 'actual' => '1024.00', 'difference' => '-1.00', 'detail' => 'Sample difference', 'resolution' => ''];
$over = ['customers' => ['type' => 'guest'], 'products' => ['state' => 'published'], 'shipments' => ['kind' => 'forward'], 'enquiries' => ['type' => 'service', 'status' => 'open', 'reference' => 'E900001'], 'exceptions' => ['kind' => 'amount', 'status' => 'open'], 'consent' => ['channel' => 'email', 'status' => 'active'], 'money' => ['status' => 'captured', 'reference' => 'pay_SAMPLE'], 'orders' => ['items' => '1000.00']];
$s = "# CSV dictionary\n$note\nDownloads are under **Reports & downloads → Downloads**. All sample rows below are invented.\n\n## Format\n\n- UTF-8 with a byte-order mark, so Excel shows Tamil and ₹ correctly. Comma separated; purchase lines are also available as tab-separated plain text.\n- Money is in rupees with two decimals. Times are Indian time, `YYYY-MM-DD HH:MM`. An empty cell means *not known* or *not yet*, never zero.\n- Phone numbers, PIN codes, barcodes and tracking numbers are text. In Excel use **Data → From Text/CSV** and choose *Text* for these columns to keep leading zeros.\n- A cell that a spreadsheet could run as a formula starts with an apostrophe.\n- A link works once, only for the person who made it, for 15 minutes. The file is then deleted.\n- **To add up money, use one file:** order-level amounts (delivery, COD fee, totals) are only in *Orders*. *Purchase lines* has one row per product line, so an order can appear on several rows.\n";
foreach (App\Exporter::COLS as $k => $cols) {
    $s .= "\n## " . App\Exporter::SETS[$k][0] . "\n\n| Column | Meaning | Personal |\n|---|---|:-:|\n";
    foreach ($cols as $c => [$m, $p]) $s .= "| `$c` | $m | " . ($p ? 'yes' : '') . " |\n";
    $q = fn ($x) => preg_match('/[",]/', $x) ? '"' . $x . '"' : $x;
    $s .= "\n```csv\n" . implode(',', array_keys($cols)) . "\n" . implode(',', array_map(fn ($c) => $q(($over[$k][$c] ?? $v[$c]) ?? ''), array_keys($cols))) . "\n```\n";
}
$s .= "\n## Files you can upload\n\n| Upload | Where | Columns |\n|---|---|---|\n| Products and stock | Products → Import from CSV | Any order: you match the columns on screen. **Download all products in this format** gives a ready example. |\n| Settlements | Finance → Settlements | `settlement_id, payment_id, amount, fee, tax, utr, settled_at` |\n| COD remittance | Finance → Cash on delivery | `awb, amount, utr, date` |\n| Courier bill | Packing & shipping → Freight costs | `awb, amount` |\n\nUploading the same settlement or remittance file twice changes nothing.\n";
$put('CSV-DICTIONARY.md', $s);
