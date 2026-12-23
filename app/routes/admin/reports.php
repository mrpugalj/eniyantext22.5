<?php
declare(strict_types=1);
/* Reports on screen and the download centre. Figures use the same definition of a sale as the dashboard (Sales::DEFS). */

use App\Admin\Ui;
use App\{Csv, Db, Exporter, HttpException, Metrics, Money, Perm, Request, Response, Sales, Settings, StaffAuth};

/** @return array{0:array,1:array} [header, rows] for a report. A sale counts on the day it was confirmed: first payment, or placing a COD order. Cancelled and returned pieces are shown apart. */
function admin_report(string $kind, string $from, string $to): array
{
    $sold = "o.kind='sale' AND o.confirmed_at >= :f AND o.confirmed_at < :t"; $args = ['f' => $from, 't' => $to];
    $seller = Settings::get('seller_state_code');
    $m = fn ($p) => Money::plain((int) $p);
    switch ($kind) {
        case 'category':
            $rows = Db::all("SELECT c.name, SUM(oi.qty) qty, SUM(oi.line_total_paise) total, SUM(oi.discount_paise) disc, SUM(oi.tax_paise) tax, SUM(oi.line_total_paise-" . Sales::BACK . ") net FROM order_items oi JOIN orders o ON o.id=oi.order_id
                             JOIN products p ON p.id=oi.product_id JOIN categories c ON c.id=p.category_id WHERE $sold GROUP BY c.id, c.name ORDER BY total DESC", $args);
            return [['category', 'pieces', 'sales_incl_gst', 'coupon_discounts', 'gst_included', 'net_after_cancelled_and_returned'], array_map(fn ($r) => [$r['name'], $r['qty'], $m($r['total']), $m($r['disc']), $m($r['tax']), $m($r['net'])], $rows)];
        case 'tax':
            $rows = Db::all("SELECT oi.tax_rate_bp rate, oi.hsn, o.ship_state_code = :s intra, SUM(oi.line_total_paise) total, SUM(oi.tax_paise) tax FROM order_items oi JOIN orders o ON o.id=oi.order_id WHERE $sold GROUP BY rate, oi.hsn, intra ORDER BY rate", $args + ['s' => $seller]);
            foreach (Db::all("SELECT o.charge_tax_bp rate, o.ship_state_code = :s intra, SUM(o.shipping_paise+o.cod_fee_paise) total, SUM(o.charge_tax_paise) tax FROM orders o WHERE $sold AND o.shipping_paise+o.cod_fee_paise > 0 GROUP BY rate, intra ORDER BY rate", $args + ['s' => $seller]) as $c) $rows[] = $c + ['hsn' => (Settings::get('shipping_sac') ?: 'no SAC') . ' delivery and COD charges'];
            return [['gst_rate_%', 'hsn', 'supply', 'taxable_value', 'cgst', 'sgst', 'igst', 'invoice_value'], array_map(function ($r) use ($m) {
                $tax = (int) $r['tax']; $half = intdiv($tax, 2);
                return [(int) $r['rate'] / 100, $r['hsn'], $r['intra'] ? 'within state' : 'other state', $m((int) $r['total'] - $tax), $m($r['intra'] ? $half : 0), $m($r['intra'] ? $tax - $half : 0), $m($r['intra'] ? 0 : $tax), $m($r['total'])];
            }, $rows)];
        case 'invoices':
            $rows = Db::all("SELECT i.number, i.issued_at at, o.number onr, o.ship_state, o.ship_state_code sc, o.total_paise-o.tax_paise txb, o.tax_paise tax, o.total_paise tot, 'invoice' k FROM invoices i JOIN orders o ON o.id=i.order_id WHERE i.issued_at >= ? AND i.issued_at < ?
                UNION ALL SELECT c.number, c.issued_at, o.number, o.ship_state, o.ship_state_code, NULL, NULL, -c.amount_paise, 'credit note' FROM credit_notes c JOIN orders o ON o.id=c.order_id WHERE c.issued_at >= ? AND c.issued_at < ? ORDER BY at", [$from, $to, $from, $to]);
            return [["document", "number", "date", "order", "state", "taxable", "gst", "total"], array_map(fn ($r) => [$r["k"], $r["number"], Ui::ist($r["at"], "Y-m-d"), $r["onr"], $r["ship_state"], $r["txb"] === null ? "" : $m($r["txb"]), $r["tax"] === null ? "" : $m($r["tax"]), ($r["tot"] < 0 ? "-" : "") . $m(abs((int) $r["tot"]))], $rows)];
        case 'discounts':
            $rows = Db::all("SELECT c.code, COUNT(*) n, SUM(cr.amount_paise) amt FROM coupon_redemptions cr JOIN coupons c ON c.id=cr.coupon_id JOIN orders o ON o.id=cr.order_id WHERE $sold GROUP BY c.id, c.code ORDER BY amt DESC", $args);
            return [['coupon', 'orders', 'discount_given'], array_map(fn ($r) => [$r['code'], $r['n'], $m($r['amt'])], $rows)];
        case 'refunds':
            $rows = Db::all("SELECT r.*, o.number FROM refunds r JOIN orders o ON o.id=r.order_id WHERE r.status='processed' AND r.processed_at >= ? AND r.processed_at < ? ORDER BY r.processed_at", [$from, $to]);
            return [['processed_utc', 'order', 'amount', 'reason', 'gateway_ref', 'from_return'], array_map(fn ($r) => [$r['processed_at'], $r['number'], $m($r['amount_paise']), $r['reason'], $r['provider_refund_id'], $r['return_id'] ? 'yes' : 'no'], $rows)];
        case 'valuation':
            $rows = Db::all('SELECT v.sku, p.name, i.on_hand, i.reserved, v.price_paise FROM inventory i JOIN variants v ON v.id=i.variant_id JOIN products p ON p.id=v.product_id WHERE i.on_hand > 0 ORDER BY p.sort');
            return [['sku', 'product', 'on_hand', 'held', 'selling_price', 'value_at_selling_price'], array_map(fn ($r) => [$r['sku'], $r['name'], $r['on_hand'], $r['reserved'], $r['price_paise'] === null ? 'no price' : $m($r['price_paise']), $r['price_paise'] === null ? '' : $m((int) $r['on_hand'] * (int) $r['price_paise'])], $rows)];
        case 'couriers':
            $rows = Db::all("SELECT COALESCE(courier,'(none)') courier, COUNT(*) n, SUM(status='delivered') d, SUM(status IN ('rto_initiated','rto_delivered')) rto, SUM(status='ndr') ndr,
                             AVG(CASE WHEN delivered_at IS NOT NULL AND pickup_at IS NOT NULL THEN TIMESTAMPDIFF(HOUR, pickup_at, delivered_at) END) hrs, SUM(rate_paise) cost
                             FROM shipments WHERE kind='forward' AND created_at >= ? AND created_at < ? GROUP BY courier", [$from, $to]);
            return [['courier', 'shipments', 'delivered', 'rto', 'open_ndr', 'avg_days_pickup_to_delivery', 'shipping_cost'], array_map(fn ($r) => [$r['courier'], $r['n'], $r['d'], $r['rto'], $r['ndr'], $r['hrs'] === null ? '' : round($r['hrs'] / 24, 1), $m($r['cost'] ?? 0)], $rows)];
        case 'settlements':
            $rows = Db::all("SELECT p.provider_payment_id, o.number, p.amount_paise, p.captured_at, SUM(s.amount_paise) settled, SUM(s.fee_paise) fee, SUM(s.tax_paise) ftax FROM payments p JOIN orders o ON o.id=p.order_id
                             LEFT JOIN settlements s ON s.provider_payment_id=p.provider_payment_id WHERE p.status='captured' AND p.captured_at >= ? AND p.captured_at < ? GROUP BY p.id, p.provider_payment_id, o.number, p.amount_paise, p.captured_at", [$from, $to]);
            return [['payment', 'order', 'captured', 'settled', 'fee', 'gst_on_fee', 'difference', 'note'], array_map(function ($r) use ($m) {
                $diff = $r['settled'] === null ? null : (int) $r['amount_paise'] - (int) $r['settled'] - (int) $r['fee'] - (int) $r['ftax'];
                return [$r['provider_payment_id'], $r['number'], $m($r['amount_paise']), $r['settled'] === null ? '' : $m($r['settled']), $m($r['fee'] ?? 0), $m($r['ftax'] ?? 0), $diff === null ? '' : $m($diff), $r['settled'] === null ? 'not settled yet' : ($diff === 0 ? 'matches' : 'check (refund or adjustment?)')];
            }, $rows)];
        default: // sku
            $rows = Db::all("SELECT oi.sku, oi.name, SUM(oi.qty) qty, SUM(oi.returned_qty) ret, SUM(oi.cancelled_qty) gone, SUM(oi.line_total_paise) total, SUM(oi.discount_paise) disc, SUM(oi.tax_paise) tax, SUM(oi.line_total_paise-" . Sales::BACK . ") net FROM order_items oi JOIN orders o ON o.id=oi.order_id WHERE $sold GROUP BY oi.sku, oi.name ORDER BY total DESC", $args);
            return [['sku', 'item', 'pieces', 'cancelled', 'returned', 'sales_incl_gst', 'coupon_discounts', 'gst_included', 'net_after_cancelled_and_returned'], array_map(fn ($r) => [$r['sku'], $r['name'], $r['qty'], $r['gone'], $r['ret'], $m($r['total']), $m($r['disc']), $m($r['tax']), $m($r['net'])], $rows)];
    }
}

const ADMIN_REPORTS = ['sku' => 'Sales by item', 'category' => 'Sales by category', 'tax' => 'GST summary', 'invoices' => 'Invoices & credit notes', 'discounts' => 'Coupons & discounts', 'refunds' => 'Refunds', 'valuation' => 'Stock valuation', 'couriers' => 'Courier performance & RTO', 'settlements' => 'Settlement differences'];


$router->get('/admin/reports', function (Request $r) {
    $u = Ui::staff('dashboard.view'); $view = Perm::can($u, 'reports.view'); $tab = $r->q('tab') === 'exports' || !$view ? 'exports' : 'reports'; $sets = array_filter(Exporter::SETS, fn ($s) => Perm::can($u, $s[1]));
    $top = $view ? Ui::tabs('/admin/reports', ['reports' => 'Reports', 'exports' => 'Downloads'], $tab) : ''; if (!$view && (!$sets || $r->q('kind') !== '')) throw HttpException::forbidden('Your role has no reports.');
    if ($tab === 'exports') return Ui::page('reports', 'Reports & downloads', $top . admin_export_form($r, $u, $sets), $u);
    $kind = isset(ADMIN_REPORTS[$r->q('kind')]) ? $r->q('kind') : 'sku'; [$from, $to, $pick] = Ui::period($r, '/admin/reports', '30d', ['kind' => $kind]); [$head, $rows] = admin_report($kind, $from, $to);
    $exp = Perm::can($u, 'reports.export') && $rows ? '<form method="post" action="/admin/reports/export" class="inline">' . Ui::csrf() . '<input type="hidden" name="kind" value="' . $kind . '"><input type="hidden" name="from" value="' . Ui::e($from) . '"><input type="hidden" name="to" value="' . Ui::e($to) . '"><button class="btn sm ghost">Download as CSV</button></form>' : '';
    $cols = []; foreach ($head as $i => $h) $cols[ucfirst(str_replace('_', ' ', $h))] = fn ($row) => Ui::e($row[$i]);
    return Ui::page('reports', 'Reports & downloads', $top . Ui::tabs('/admin/reports?' . http_build_query(array_filter(['range' => $r->q('range'), 'from' => $r->q('from'), 'to' => $r->q('to')])), ADMIN_REPORTS, $kind, 'kind') . $pick
        . '<p class="small muted">Amounts in rupees. A sale counts on the day it was confirmed: first payment, or placing a cash-on-delivery order. ' . ($kind === 'tax' ? 'This lists sales as invoiced. Cancelled and returned pieces are reversed by credit notes, see “Invoices & credit notes”. Check with your accountant before filing.' : '') . '</p>' . $exp . Ui::table(array_slice($rows, 0, 500), $cols, 'No data in this period.') . (count($rows) > 500 ? '<p>The first 500 of ' . count($rows) . ' rows are shown. The download has all of them.</p>' : ''), $u);
});
$router->post('/admin/reports/export', function (Request $r) {
    $u = Ui::act($r, 'reports.export'); $kind = isset(ADMIN_REPORTS[$r->p('kind')]) ? $r->p('kind') : throw HttpException::notFound(); [$head, $rows] = admin_report($kind, $r->p('from'), $r->p('to'));
    return Response::redirect('/' . Csv::exportStream('report-' . $kind, $head, $rows, $u)['link']);
});

/* ------------------------------ downloads ------------------------------ */
/** Lists without personal columns follow the screen permission; the rest needs an export right. Personal columns are readable only with customers.export and the password. */
function admin_export_allowed(array $u, string $set): bool
{
    return isset(Exporter::SETS[$set]) && Perm::can($u, Exporter::SETS[$set][1]) && (in_array($set, ['stock', 'movements', 'shipments'], true) || Perm::can($u, 'reports.export') || Perm::can($u, 'customers.export'));
}
function admin_export_form(Request $r, array $u, array $sets): string
{
    $sets = array_filter($sets, fn ($s) => admin_export_allowed($u, $s), ARRAY_FILTER_USE_KEY); if (!$sets) return '<p class="empty big">Your role cannot download lists.</p>';
    $set = isset($sets[$r->q('set')]) ? $r->q('set') : (string) array_key_first($sets); $nav = Ui::tabs('/admin/reports?tab=exports', array_map(fn ($s) => $s[0], $sets), $set, 'set'); $cols = ''; $pii = false;
    foreach (Exporter::COLS[$set] as $k => [$l, $p]) { $pii = $pii || $p; $cols .= '<label class="opt"><input type="checkbox" name="cols[]" value="' . $k . '" checked> <code>' . $k . '</code> ' . Ui::e($l) . ($p ? ' <b>(personal, hidden as r***@example.com)</b>' : '') . '</label>'; }
    $all = in_array($set, ['products', 'stock', 'customers', 'consent'], true); $rev = $pii && Perm::can($u, 'customers.export');
    $mine = Db::all('SELECT label, rows_count, created_at, downloaded_at, expires_at, reason FROM export_files WHERE staff_id=? ORDER BY id DESC LIMIT 10', [$u['id']]);
    return $nav . '<form method="post" action="/admin/exports" class="panel stack">' . Ui::csrf() . '<input type="hidden" name="set" value="' . $set . '"><h2>' . Ui::e($sets[$set][0]) . '</h2>' . ($all ? '<p class="small">This list holds everything up to now. It has no period.</p>' : '<div class="row wrap">' . Ui::select('range', 'Period', Metrics::PRESETS, '30d') . Ui::input('from', 'From (for Custom)', '', 'date') . Ui::input('to', 'To (for Custom)', '', 'date') . '</div>')
        . '<details><summary>Choose columns</summary><fieldset><legend>Columns</legend>' . $cols . '</fieldset></details>' . Ui::select('fmt', 'File', ['csv' => 'CSV for Excel or Google Sheets', 'tsv' => 'Plain text, separated by tabs'], $set === 'lines' ? 'tsv' : 'csv') . Ui::input('reason', 'What is it for?', '', 'text', 'required maxlength="200"')
        . ($rev ? '<fieldset><legend>Personal details</legend>' . Ui::input('reveal', 'Include full names, emails and mobile numbers', 0, 'checkbox') . Ui::input('password', 'Your password (only for full details)', '', 'password', 'autocomplete="current-password"') . '</fieldset>' : '') . '<button class="btn">Make the file</button></form><section class="panel"><h2>Your last files</h2>' . Ui::table($mine, ['File' => 'label', 'Rows' => 'rows_count', 'Made' => fn ($x) => Ui::ist($x['created_at']), 'Reason' => 'reason', 'Downloaded' => fn ($x) => $x['downloaded_at'] ? Ui::ist($x['downloaded_at']) : (strtotime($x['expires_at'] . ' UTC') < time() ? 'expired' : 'not yet')], 'None. Finished files are deleted by themselves.') . '</section>';
}
function admin_export(Request $r, array $u, string $set): Response
{
    $back = "/admin/reports?tab=exports&set=$set"; if (!admin_export_allowed($u, $set)) { Perm::require($u, 'settings.edit'); }
    if ($r->p('reason') === '') return Ui::back($back, 'Write what the file is for.', 'bad');
    $reveal = $r->p('reveal') === '1';
    if ($reveal) { Perm::require($u, 'customers.export'); try { if (!StaffAuth::reauth($u, (string) ($r->post['password'] ?? ''))) return Ui::back($back, 'That password is not right. Nothing was made.', 'bad'); } catch (DomainException $e) { return Ui::back($back, $e->getMessage(), 'bad'); } }
    [$from, $to] = Metrics::range(isset(Metrics::PRESETS[$r->p('range')]) ? $r->p('range') : '30d', $r->p('from'), $r->p('to')); @set_time_limit(120);
    $x = Exporter::make($set, array_map('strval', $r->arr('cols')), $from, $to, $r->p('fmt') === 'tsv' ? 'tsv' : 'csv', $reveal, $r->p('reason'), $u);
    return Ui::page('reports', 'File ready', '<section class="panel"><p><b>' . number_format($x['rows']) . '</b> rows' . (in_array($set, ['products', 'stock', 'customers', 'consent'], true) ? '' : ', ' . Ui::ist($from, 'd M Y') . ' to ' . Ui::ist(gmdate('Y-m-d H:i:s', strtotime($to . ' UTC') - 1), 'd M Y')) . '. The link works <b>once</b>, only for you, for 15 minutes.' . ($reveal ? ' <b>The file has personal details: keep it safe and delete it when you are done.</b>' : ' Personal details are hidden.') . '</p><p><a class="btn" href="/' . Ui::e($x['link']) . '">Download</a> <a class="btn ghost" href="' . $back . '">Back</a></p></section>', $u);
}
$router->post('/admin/exports', function (Request $r) { $u = Ui::act($r, 'dashboard.view'); $set = $r->p('set'); if (!isset(Exporter::SETS[$set])) throw HttpException::notFound(); return admin_export($r, $u, $set); });
