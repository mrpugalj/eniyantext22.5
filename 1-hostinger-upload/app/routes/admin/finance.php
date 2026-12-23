<?php
declare(strict_types=1);
/* Finance: money received, refunds, settlements, COD and everything that does not match. There is deliberately no button that marks an online order as paid:
   only a verified gateway answer does that. */

use App\Admin\{Grid, Ui};
use App\{Audit, Csv, Db, Env, HttpException, Jobs, Money, Perm, Reconcile, Request, Response, Sales, Session};
use App\Payments\Payments;

const ADMIN_FIN_TABS = ['payments' => 'Payments', 'refunds' => 'Refunds', 'cod' => 'Cash on delivery', 'settlements' => 'Settlements', 'mismatches' => 'Mismatches', 'daily' => 'Daily reconciliation', 'disputes' => 'Disputes', 'events' => 'Gateway events'];

// earlier address of this screen
$router->get('/admin/payments', function (Request $r) { Ui::staff('payments.view'); $q = $r->query; if (($q['tab'] ?? '') === 'captures') $q['tab'] = 'payments'; return Response::redirect('/admin/finance' . ($q ? '?' . http_build_query($q) : '')); });

$router->get('/admin/finance', function (Request $r) {
    $u = Ui::staff('finance.view'); $tab = isset(ADMIN_FIN_TABS[$r->q('tab')]) ? $r->q('tab') : 'payments'; $m = fn ($p) => Ui::m($p === null ? null : (int) $p); $rec = Perm::can($u, 'payments.reconcile');
    $ord = fn ($x) => '<a href="/admin/orders/' . Ui::e($x['public_id']) . '">#' . $x['number'] . '</a>'; $w = []; $a = []; $q = $r->q('q'); $hid = ['tab' => $tab]; $base = ['screen' => 'finance', 'path' => '/admin/finance', 'reset' => 'tab=' . $tab];
    $dates = ['from' => ['From', 'date'], 'to' => ['To', 'date']]; $body = '';
    $upload = fn (string $to, string $title, string $help, string $btn) => '<form method="post" enctype="multipart/form-data" action="' . $to . '" class="panel stack">' . Ui::csrf() . '<h2>' . $title . '</h2><p class="small">' . $help . '</p><input type="file" name="csv" accept=".csv" required aria-label="' . $title . '"><button class="btn sm">' . $btn . '</button></form>';
    if ($res = Session::get('bulk_results')) { Session::forget('bulk_results'); $body .= '<section class="panel"><h2>Result of the last import</h2>' . Ui::table($res, ['Row' => 'id', 'Result' => fn ($x) => ($x['ok'] ? '✓ ' : '<b class="warnc">✗</b> ') . Ui::e($x['message'])]) . '</section>'; }
    switch ($tab) {
        case 'refunds':
            if ($q !== '') { $w[] = '(r.provider_refund_id=? OR r.reference=? OR o.number=?)'; array_push($a, $q, $q, (int) ltrim($q, '#')); }
            if (in_array($r->q('status'), ['pending', 'processed', 'failed'], true)) { $w[] = 'r.status=?'; $a[] = $r->q('status'); }
            Grid::dates($r, $r->q('status') === 'processed' ? 'r.processed_at' : 'r.created_at', $w, $a);
            $body .= Grid::render($r, $base + ['id' => 'r.id', 'select' => 'r.*, o.number, o.public_id', 'from' => 'refunds r JOIN orders o ON o.id=r.order_id', 'where' => $w, 'args' => $a, 'sort' => '-created', 'empty' => 'No refunds.',
                'filters' => Grid::filters($r, '/admin/finance', ['q' => ['Order, refund or bank reference', 'search'], 'status' => ['Status', ['' => 'Any', 'pending' => 'Pending', 'processed' => 'Processed', 'failed' => 'Failed']]] + $dates, $hid),
                'cols' => ['order' => ['l' => 'Order', 's' => 'o.number', 'h' => $ord], 'amount' => ['l' => 'Amount', 'n' => 1, 's' => 'r.amount_paise', 't' => 'SUM(r.amount_paise)', 'tf' => Grid::money(), 'h' => fn ($x) => $m($x['amount_paise'])], 'status' => ['l' => 'Status', 's' => 'r.status', 'h' => fn ($x) => Ui::pill($x['status']) . ($x['unsure'] && $x['status'] === 'pending' ? '<br><small class="warnc">No clear answer yet</small>' : '')], 'why' => ['l' => 'Reason', 'h' => 'reason'], 'channel' => ['l' => 'Way', 's' => 'r.channel', 'h' => 'channel'],
                    'ref' => ['l' => 'Reference', 'h' => fn ($x) => '<code>' . Ui::e($x['provider_refund_id'] ?? $x['reference'] ?? '—') . '</code>'], 'created' => ['l' => 'Asked', 's' => 'r.created_at', 'h' => fn ($x) => Ui::ist($x['created_at'])], 'processed' => ['l' => 'Completed', 's' => 'r.processed_at', 'h' => fn ($x) => Ui::ist($x['processed_at'])], 'err' => ['l' => 'Problem', 'h' => 'last_error'],
                    'act' => ['l' => '', 'h' => fn ($x) => $x['status'] === 'pending' && $x['channel'] === 'gateway' && Perm::can($u, 'payments.refund') ? Ui::button('/admin/finance/refund/' . $x['id'] . '/retry', 'Check and resend', [], 'ghost') : '']]]);
            break;
        case 'cod':
            $due = "s.kind='forward' AND s.cod_amount_paise > 0 AND s.status<>'cancelled' AND o.status<>'cancelled'"; $late = "s.cod_collected_at IS NOT NULL AND s.cod_remitted_at IS NULL AND s.cod_collected_at < UTC_TIMESTAMP() - INTERVAL 10 DAY";
            $st = ['due' => 's.cod_collected_at IS NULL AND s.status NOT IN ("rto_initiated","rto_delivered")', 'collected' => 's.cod_collected_at IS NOT NULL AND s.cod_remitted_at IS NULL', 'remitted' => 's.cod_remitted_at IS NOT NULL', 'disputed' => 's.cod_disputed=1', 'overdue' => $late];
            $sum = Db::one('SELECT ' . implode(', ', array_map(fn ($k, $c) => "COALESCE(SUM(IF($c, s.cod_amount_paise, 0)),0) $k, COALESCE(SUM($c),0) n_$k", array_keys($st), $st)) . " FROM shipments s JOIN orders o ON o.id=s.order_id WHERE $due");
            $body .= '<div class="kpis">'; foreach (['due' => 'Still to collect', 'collected' => 'Collected, not in the bank', 'overdue' => 'Not in the bank after 10 days', 'disputed' => 'Amount disputed', 'remitted' => 'Received in the bank'] as $k => $l) $body .= admin_kpi($l, $m($sum[$k]), $sum["n_$k"] . ' parcels', "/admin/finance?tab=cod&cod=$k"); $body .= '</div>';
            $w[] = $due; if (isset($st[$r->q('cod')])) $w[] = $st[$r->q('cod')]; if ($q !== '') { $w[] = '(s.awb=? OR s.cod_utr=? OR o.number=?)'; array_push($a, $q, $q, (int) ltrim($q, '#')); } Grid::dates($r, 's.cod_collected_at', $w, $a);
            if (Perm::can($u, 'shipping.manage') || $rec) $body .= $upload('/admin/shipping/cod', 'Import COD remittance', 'CSV from the courier with the columns awb, amount, utr, date. Importing the same file twice changes nothing.', 'Import and match');
            $body .= Grid::render($r, $base + ['id' => 's.id', 'select' => 's.*, o.number, o.public_id', 'from' => 'shipments s JOIN orders o ON o.id=s.order_id', 'where' => $w, 'args' => $a, 'sort' => '-collected', 'empty' => 'No cash-on-delivery parcels here.',
                'filters' => Grid::filters($r, '/admin/finance', ['q' => ['Order, AWB or UTR', 'search'], 'cod' => ['State', ['' => 'Any', 'due' => 'Still to collect', 'collected' => 'Collected', 'overdue' => 'Overdue', 'disputed' => 'Disputed', 'remitted' => 'In the bank']]] + $dates, $hid),
                'cols' => ['order' => ['l' => 'Order', 's' => 'o.number', 'h' => $ord], 'awb' => ['l' => 'Tracking', 'h' => 'awb'], 'courier' => ['l' => 'Courier', 's' => 's.courier', 'h' => 'courier'], 'status' => ['l' => 'Parcel', 's' => 's.status', 'h' => fn ($x) => Ui::pill($x['status'])], 'cod' => ['l' => 'To collect', 'n' => 1, 's' => 's.cod_amount_paise', 't' => 'SUM(s.cod_amount_paise)', 'tf' => Grid::money(), 'h' => fn ($x) => $m($x['cod_amount_paise'])],
                    'collected' => ['l' => 'Collected', 's' => 's.cod_collected_at', 'h' => fn ($x) => Ui::ist($x['cod_collected_at'], 'd M Y')], 'got' => ['l' => 'In the bank', 'n' => 1, 't' => 'SUM(s.cod_remitted_paise)', 'tf' => Grid::money(), 'h' => fn ($x) => $x['cod_remitted_at'] ? $m($x['cod_remitted_paise'] ?? $x['cod_amount_paise']) : '—'], 'utr' => ['l' => 'Bank reference', 'h' => 'cod_utr'], 'when' => ['l' => 'Received', 's' => 's.cod_remitted_at', 'h' => fn ($x) => Ui::ist($x['cod_remitted_at'], 'd M Y')], 'disp' => ['l' => 'Disputed', 'h' => fn ($x) => $x['cod_disputed'] ? '<b class="warnc">Yes</b>' : '—']]]);
            break;
        case 'settlements':
            if ($rec) $body .= '<div class="grid2">' . $upload('/admin/payments/settlements', 'Import settlement report', 'CSV from Razorpay → Reports → Settlements (columns: settlement_id, payment_id, amount, fee, tax, utr, settled_at).', 'Import and compare') . '<form method="post" action="/admin/payments/reconcile" class="panel stack">' . Ui::csrf() . '<h2>Reconcile now</h2><p class="small">Compares payments, refunds and settlements with orders and lists differences under Mismatches. It also runs every night.</p><button class="btn sm">Run reconciliation</button></form></div>';
            if ($q !== '') { $w[] = '(s.provider_settlement_id=? OR s.provider_payment_id=? OR s.utr=?)'; array_push($a, $q, $q, $q); } Grid::dates($r, 's.settled_at', $w, $a);
            $body .= Grid::render($r, $base + ['id' => 's.id', 'select' => 's.*, p.amount_paise cap, o.number, o.public_id', 'from' => 'settlements s LEFT JOIN payments p ON p.provider_payment_id=s.provider_payment_id LEFT JOIN orders o ON o.id=p.order_id', 'where' => $w, 'args' => $a, 'sort' => '-settled', 'empty' => 'No settlements imported yet.', 'filters' => Grid::filters($r, '/admin/finance', ['q' => ['Settlement, payment or UTR', 'search']] + $dates, $hid),
                'cols' => ['sid' => ['l' => 'Settlement', 's' => 's.provider_settlement_id', 'h' => 'provider_settlement_id'], 'pay' => ['l' => 'Payment', 'h' => 'provider_payment_id'], 'order' => ['l' => 'Order', 'h' => fn ($x) => $x['number'] ? $ord($x) : '<b class="warnc">unknown</b>'], 'cap' => ['l' => 'Captured', 'n' => 1, 't' => 'SUM(p.amount_paise)', 'tf' => Grid::money(), 'h' => fn ($x) => $m($x['cap'])], 'amt' => ['l' => 'Settled', 'n' => 1, 's' => 's.amount_paise', 't' => 'SUM(s.amount_paise)', 'tf' => Grid::money(), 'h' => fn ($x) => $m($x['amount_paise'])],
                    'fee' => ['l' => 'Fee', 'n' => 1, 't' => 'SUM(s.fee_paise)', 'tf' => Grid::money(), 'h' => fn ($x) => $m($x['fee_paise'])], 'tax' => ['l' => 'GST on fee', 'n' => 1, 't' => 'SUM(s.tax_paise)', 'tf' => Grid::money(), 'h' => fn ($x) => $m($x['tax_paise'])], 'diff' => ['l' => 'Difference', 'n' => 1, 'h' => fn ($x) => $x['cap'] === null ? '—' : $m((int) $x['cap'] - (int) $x['amount_paise'] - (int) $x['fee_paise'] - (int) $x['tax_paise'])], 'utr' => ['l' => 'Bank reference', 'h' => 'utr'], 'settled' => ['l' => 'Settled on', 's' => 's.settled_at', 'h' => fn ($x) => Ui::ist($x['settled_at'], 'd M Y')]]]);
            break;
        case 'mismatches':
            $s = $r->q('status') ?: 'open'; if ($s !== 'any') { $w[] = 'x.status=?'; $a[] = $s; } if ($q !== '') { $w[] = '(x.ref=? OR x.kind=?)'; array_push($a, $q, $q); }
            $kinds = ['' => 'Any']; foreach (Db::all('SELECT DISTINCT kind FROM recon_mismatches ORDER BY kind') as $k) $kinds[$k['kind']] = str_replace('_', ' ', $k['kind']); if (isset($kinds[$r->q('kind')]) && $r->q('kind') !== '') { $w[] = 'x.kind=?'; $a[] = $r->q('kind'); }
            $body .= Grid::render($r, $base + ['id' => 'x.id', 'select' => 'x.*, u.name', 'from' => 'recon_mismatches x LEFT JOIN staff_users u ON u.id=x.resolved_by', 'where' => $w, 'args' => $a, 'sort' => '-found', 'empty' => 'No mismatches. Every payment matches its order.', 'filters' => Grid::filters($r, '/admin/finance', ['q' => ['Reference', 'search'], 'kind' => ['Kind', $kinds], 'status' => ['Status', ['' => 'Open', 'resolved' => 'Resolved', 'any' => 'All']]], $hid),
                'cols' => ['found' => ['l' => 'Found', 's' => 'x.created_at', 'h' => fn ($x) => Ui::ist($x['created_at'])], 'kind' => ['l' => 'What', 's' => 'x.kind', 'h' => fn ($x) => Ui::e(ucfirst(str_replace('_', ' ', $x['kind']))) . '<br><small>' . Ui::e($x['detail']) . '</small>'], 'ref' => ['l' => 'Reference', 'h' => fn ($x) => str_starts_with($x['ref'], 'shipment:') ? '<a href="/admin/shipping/' . (int) substr($x['ref'], 9) . '">parcel ' . (int) substr($x['ref'], 9) . '</a>' : '<code>' . Ui::e($x['ref']) . '</code>'], 'exp' => ['l' => 'Expected', 'n' => 1, 'h' => fn ($x) => $m($x['expected_paise'])], 'act' => ['l' => 'Actual', 'n' => 1, 'h' => fn ($x) => $m($x['actual_paise'])],
                    'status' => ['l' => 'Status', 's' => 'x.status', 'h' => fn ($x) => Ui::pill($x['status'])], 'do' => ['l' => 'How it was settled', 'h' => fn ($x) => $x['status'] === 'open' && $rec ? '<form method="post" action="/admin/payments/mismatch/' . $x['id'] . '" class="row">' . Ui::csrf() . '<input name="note" required maxlength="500" placeholder="How was it settled?" aria-label="Resolution"><button class="btn sm">Resolve</button></form>' : Ui::e((string) $x['resolution_note']) . ($x['name'] ? '<br><small>' . Ui::e($x['name']) . '</small>' : '')]]]) . '<p><a href="/admin/reports?tab=exports&set=exceptions">Download the exception report</a></p>';
            break;
        case 'daily':
            [$from, $to, $pick] = Ui::period($r, '/admin/finance', '7d', ['tab' => 'daily']); $days = [];
            $add = function (string $k, string $col, string $sql) use (&$days, $from, $to) { foreach (Db::all("SELECT DATE(CONVERT_TZ($col,'+00:00','+05:30')) d, COUNT(*) n, $sql v FROM " . ['cap' => "payments WHERE status='captured'", 'ref' => "refunds WHERE status='processed'", 'set' => 'settlements WHERE 1', 'cod' => 'shipments WHERE cod_amount_paise > 0', 'bank' => 'shipments WHERE cod_remitted_at IS NOT NULL', 'bad' => 'recon_mismatches WHERE 1'][$k] . " AND $col >= ? AND $col < ? GROUP BY d", [$from, $to]) as $x) $days[$x['d']][$k] = $x; };
            $add('cap', 'captured_at', 'SUM(amount_paise)'); $add('ref', 'processed_at', 'SUM(amount_paise)'); $add('set', 'settled_at', 'SUM(amount_paise)'); $add('cod', 'cod_collected_at', 'SUM(cod_amount_paise)'); $add('bank', 'cod_remitted_at', 'SUM(COALESCE(cod_remitted_paise, cod_amount_paise))'); $add('bad', 'created_at', "SUM(status='open')");
            krsort($days); $rows = array_map(fn ($d, $x) => $x + ['d' => $d], array_keys($days), $days); $c = fn (string $k) => fn ($x) => isset($x[$k]) ? $m($x[$k]['v']) . ' <small class="muted">(' . $x[$k]['n'] . ')</small>' : '—'; $n = Sales::summary($from, $to);
            $body .= $pick . '<p class="small muted">Each amount counts on the Indian day it happened; the number of records is in brackets. Money captured online reaches the bank only when it is settled, usually some days later.</p>'
                . Ui::table($rows, ['Day' => fn ($x) => gmdate('D, j M Y', strtotime($x['d'])), 'Captured online' => $c('cap'), 'Refunded' => $c('ref'), 'Settled by the gateway' => $c('set'), 'COD collected' => $c('cod'), 'COD in the bank' => $c('bank'), 'Differences found' => fn ($x) => isset($x['bad']) ? $x['bad']['n'] . ($x['bad']['v'] ? ' <b class="warnc">' . $x['bad']['v'] . ' open</b>' : '') : '—'], 'No money moved in this period.')
                . '<div class="kpis">' . admin_kpi('Captured', $m($n['captured'])) . admin_kpi('Refunded', $m($n['refunds'])) . admin_kpi('COD collected', $m($n['cod_collected'])) . admin_kpi('COD in the bank', $m($n['cod_remitted'])) . admin_kpi('Captured, not settled yet', $m($n['pending_settlement']), 'today') . '</div><p><a href="/admin/reports?tab=exports&set=money">Download payments and refunds</a> · <a href="/admin/reports?tab=exports&set=exceptions">Download exceptions</a></p>';
            break;
        case 'disputes': $body .= Ui::table(Db::all('SELECT * FROM disputes ORDER BY id DESC'), ['Dispute' => 'provider_dispute_id', 'Payment' => 'provider_payment_id', 'Amount' => fn ($x) => $m($x['amount_paise']), 'Reason' => 'reason', 'Status' => fn ($x) => Ui::pill($x['status']), 'Respond by' => fn ($x) => Ui::ist($x['respond_by'])], 'No disputes. Answer new ones in the Razorpay dashboard before the deadline.'); break;
        case 'events':
            if (in_array($r->q('provider'), ['razorpay', 'shiprocket'], true)) { $w[] = 'e.provider=?'; $a[] = $r->q('provider'); } if ($r->q('bad') === '1') $w[] = '(e.signature_ok=0 OR e.processed_at IS NULL OR e.error IS NOT NULL)'; Grid::dates($r, 'e.received_at', $w, $a);
            $body .= Grid::render($r, $base + ['id' => 'e.id', 'select' => 'e.*', 'from' => 'provider_events e', 'where' => $w, 'args' => $a, 'sort' => '-at', 'empty' => 'No messages received.', 'filters' => Grid::filters($r, '/admin/finance', ['provider' => ['From', ['' => 'Any', 'razorpay' => 'Payments', 'shiprocket' => 'Courier']], 'bad' => ['Show', ['' => 'All', '1' => 'Only problems']]] + $dates, $hid),
                'cols' => ['at' => ['l' => 'Received', 's' => 'e.received_at', 'h' => fn ($x) => Ui::ist($x['received_at'], 'd M, H:i:s')], 'prov' => ['l' => 'From', 'h' => 'provider'], 'type' => ['l' => 'Event', 's' => 'e.event_type', 'h' => 'event_type'], 'sig' => ['l' => 'Signature', 'h' => fn ($x) => $x['signature_ok'] ? '✓ valid' : '<b class="warnc">not valid, ignored</b>'], 'done' => ['l' => 'Processed', 'h' => fn ($x) => $x['processed_at'] ? Ui::ist($x['processed_at'], 'd M, H:i:s') : '<b class="warnc">no</b>'], 'err' => ['l' => 'Error', 'h' => 'error'],
                    'body' => ['l' => 'Content (personal data removed)', 'h' => fn ($x) => '<details><summary>show</summary><pre>' . Ui::e(json_encode(json_decode($x['payload_redacted'], true), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) . '</pre></details>'],
                    'act' => ['l' => '', 'h' => fn ($x) => $rec && $x['provider'] === 'razorpay' && $x['signature_ok'] && !$x['processed_at'] ? Ui::button('/admin/finance/event/' . $x['id'] . '/retry', 'Process again', [], 'ghost') : '']]]);
            break;
        default:
            if ($q !== '') { $w[] = '(p.provider_payment_id=? OR p.provider_order_id=? OR o.number=? OR s.sid=? OR s.utr=?)'; array_push($a, $q, $q, (int) ltrim($q, '#'), $q, $q); }
            if (in_array($r->q('status'), ['created', 'authorized', 'captured', 'failed'], true)) { $w[] = 'p.status=?'; $a[] = $r->q('status'); }
            if ($r->q('settled') === 'no') $w[] = "p.status='captured' AND s.pid IS NULL"; elseif ($r->q('settled') === 'yes') $w[] = 's.pid IS NOT NULL';
            if ($r->q('more') === '1') $w[] = '(SELECT COUNT(*) FROM payments z WHERE z.order_id=p.order_id) > 1';
            Grid::dates($r, $r->q('status') === 'captured' ? 'p.captured_at' : 'p.created_at', $w, $a);
            $body .= Grid::render($r, $base + ['id' => 'p.id', 'select' => 'p.*, o.number, o.public_id, o.total_paise, s.fee, s.tax, s.amt, s.sid, s.utr', 'where' => $w, 'args' => $a, 'sort' => '-created', 'empty' => 'No payments here.',
                'from' => 'payments p JOIN orders o ON o.id=p.order_id LEFT JOIN (SELECT provider_payment_id pid, SUM(amount_paise) amt, SUM(fee_paise) fee, SUM(tax_paise) tax, MIN(provider_settlement_id) sid, MIN(utr) utr FROM settlements GROUP BY provider_payment_id) s ON s.pid=p.provider_payment_id',
                'filters' => Grid::filters($r, '/admin/finance', ['q' => ['Razorpay ID, order, settlement or UTR', 'search'], 'status' => ['Status', ['' => 'Any', 'created' => 'Started', 'authorized' => 'Authorised, not captured', 'captured' => 'Captured', 'failed' => 'Failed']], 'settled' => ['Settled', ['' => 'Any', 'yes' => 'Yes', 'no' => 'Not yet']], 'more' => ['Attempts', ['' => 'Any', '1' => 'More than one']]] + $dates, $hid),
                'cols' => ['order' => ['l' => 'Order', 's' => 'o.number', 'h' => $ord], 'exp' => ['l' => 'Expected', 'n' => 1, 'h' => fn ($x) => $m($x['total_paise'])], 'amt' => ['l' => 'Received', 'n' => 1, 's' => 'p.amount_paise', 't' => "SUM(IF(p.status='captured',p.amount_paise,0))", 'tf' => Grid::money(), 'h' => fn ($x) => $x['status'] === 'captured' ? $m($x['amount_paise']) : '—'], 'status' => ['l' => 'Status', 's' => 'p.status', 'h' => fn ($x) => Ui::pill($x['status']) . ($x['error_reason'] ? '<br><small>' . Ui::e($x['error_reason']) . '</small>' : '')], 'method' => ['l' => 'Method', 's' => 'p.method', 'h' => 'method'],
                    'pid' => ['l' => 'Payment ID', 'h' => fn ($x) => '<code>' . Ui::e($x['provider_payment_id'] ?? '—') . '</code>'], 'oid' => ['l' => 'Gateway order', 'off' => 1, 'h' => 'provider_order_id'], 'sig' => ['l' => 'Signature', 'h' => fn ($x) => $x['signature_ok'] === null ? 'by webhook or check' : ($x['signature_ok'] ? '✓ valid' : '<b class="warnc">not valid</b>')], 'via' => ['l' => 'Confirmed by', 'off' => 1, 'h' => 'confirmed_via'],
                    'fee' => ['l' => 'Fee + GST', 'n' => 1, 't' => 'SUM(s.fee+s.tax)', 'tf' => Grid::money(), 'h' => fn ($x) => $x['sid'] ? $m((int) $x['fee'] + (int) $x['tax']) : 'not settled'], 'sid' => ['l' => 'Settlement', 'off' => 1, 'h' => 'sid'], 'utr' => ['l' => 'Bank reference', 'off' => 1, 'h' => 'utr'], 'created' => ['l' => 'Started', 's' => 'p.created_at', 'h' => fn ($x) => Ui::ist($x['created_at'])], 'cap' => ['l' => 'Captured', 's' => 'p.captured_at', 'h' => fn ($x) => Ui::ist($x['captured_at'])],
                    'act' => ['l' => '', 'h' => fn ($x) => $rec && $x['status'] !== 'captured' ? Ui::button('/admin/orders/' . $x['public_id'] . '/sync', 'Ask gateway', [], 'ghost') : '']]]);
    }
    return Ui::page('finance', 'Finance', Ui::tabs('/admin/finance', ADMIN_FIN_TABS, $tab) . $body, $u);
});

$router->post('/admin/finance/refund/{id}/retry', function (Request $r, array $a) {
    Ui::act($r, 'payments.refund'); $x = Db::one('SELECT r.*, o.public_id FROM refunds r JOIN orders o ON o.id=r.order_id WHERE r.id=?', [(int) $a['id']]) ?? throw HttpException::notFound();
    Payments::sendRefund((int) $x['id']); Audit::log('payment.refund_retry', 'refund', (int) $x['id']);
    $n = Db::one('SELECT status, last_error, provider_refund_id FROM refunds WHERE id=?', [$x['id']]);
    return Ui::back('/admin/orders/' . $x['public_id'], $n['provider_refund_id'] ? 'The gateway has this refund: ' . $n['status'] . '.' : 'Still no clear answer: ' . $n['last_error'] . ' It is tried again automatically.', $n['provider_refund_id'] ? 'ok' : 'bad');
});
$router->post('/admin/finance/event/{id}/retry', function (Request $r, array $a) {
    Ui::act($r, 'payments.reconcile'); $e = Db::one("SELECT * FROM provider_events WHERE id=? AND provider='razorpay' AND signature_ok=1", [(int) $a['id']]) ?? throw HttpException::notFound();
    Jobs::push('events.retry', ['key' => $e['event_key']], 'events.retry:' . $e['id'] . ':' . time()); Audit::log('event.retry', 'provider_event', (int) $e['id']);
    return Ui::back('/admin/finance?tab=events', 'Queued. It is processed within a minute.');
});

$router->post('/admin/payments/mismatch/{id}', function (Request $r, array $a) {
    $u = Ui::act($r, 'payments.reconcile'); $to = admin_ref($r, '/admin/finance?tab=mismatches');
    if ($r->p('note') === '') return Ui::back($to, 'Write how it was settled.', 'bad');
    Db::run("UPDATE recon_mismatches SET status='resolved', resolution_note=?, resolved_by=? WHERE id=? AND status='open'", [mb_substr($r->p('note'), 0, 1000), $u['id'], (int) $a['id']]);
    Audit::log('recon.resolve', 'mismatch', (int) $a['id'], [], $r->p('note'));
    return Ui::back($to, 'Resolved.');
});

/** Read an uploaded CSV and check that the needed columns are there. */
function admin_csv(Request $r, array $need): array
{
    $f = $r->files['csv'] ?? null;
    if (!$f || $f['error'] !== UPLOAD_ERR_OK || $f['size'] > 5 * 1048576) throw new InvalidArgumentException('Choose a CSV file under 5 MB.');
    $rows = Csv::parse((string) file_get_contents($f['tmp_name']));
    if (!$rows) throw new InvalidArgumentException('The file has no rows.');
    if ($miss = array_diff($need, array_keys($rows[0]))) throw new InvalidArgumentException('Missing column: ' . implode(', ', $miss) . '. The first row must hold the column names.');
    return $rows;
}
function admin_results(array $res): void { Session::set('bulk_results', array_map(fn ($x) => ['id' => 'line ' . $x[0], 'ok' => $x[1], 'message' => $x[2]], array_slice($res, 0, 500))); }

$router->post('/admin/payments/settlements', function (Request $r) {
    Ui::act($r, 'payments.reconcile');
    try { $res = Reconcile::importSettlementCsv(admin_csv($r, ['settlement_id', 'payment_id', 'amount'])); } catch (InvalidArgumentException $e) { return Ui::back('/admin/finance?tab=settlements', $e->getMessage(), 'bad'); }
    $ok = count(array_filter($res, fn ($x) => $x[1])); Audit::log('settlement.import', 'settlements', 'csv', ['rows' => count($res), 'accepted' => $ok]); admin_results($res);
    return Ui::back('/admin/finance?tab=settlements', "$ok of " . count($res) . ' rows accepted.');
});
$router->post('/admin/payments/reconcile', function (Request $r) {
    Ui::act($r, 'payments.reconcile'); $res = Reconcile::run(); Audit::log('recon.run', 'payments', 'manual', $res);
    return Ui::back('/admin/finance?tab=mismatches', $res['new_mismatches'] ? $res['new_mismatches'] . ' new differences found.' : 'Checked. No new differences.');
});
