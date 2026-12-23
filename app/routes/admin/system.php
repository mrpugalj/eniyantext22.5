<?php
declare(strict_types=1);
/* Settings, staff & roles, storage, audit log, system health and the incident switch. */

use App\Admin\{Grid, Ui};
use App\{Audit, Db, Env, HttpException, Media, Migrator, Money, Perm, Request, Response, Scheduler, Settings, StaffAuth};

/** group => key => [label, type]. Shipping and COD settings are on the Boxes and delivery rules page. */
const ADMIN_STORE_SETTINGS = [
    'Business details on invoices' => ['seller_legal_name' => ['Legal name', 'text'], 'seller_gstin' => ['GSTIN (15 characters)', 'text'], 'seller_state_code' => ['GST state code', 'text'], 'seller_address' => ['Registered address', 'text'], 'invoice_prefix' => ['Invoice numbers start with', 'text'], 'shipping_sac' => ['SAC code for delivery charges', 'text'], 'charge_tax_confirmed' => ['My accountant confirmed how delivery and COD charges are taxed', 'check']],
    'Contact' => ['store_name' => ['Shop name', 'text'], 'support_email' => ['Email for customers', 'text'], 'support_phone' => ['Phone', 'text'], 'whatsapp' => ['WhatsApp number with 91, digits only', 'text']],
    'Orders and returns' => ['hold_minutes' => ['Hold stock while a customer pays, minutes', 'int'], 'return_window_days' => ['Days to ask for a return after delivery', 'int'], 'reviews_enabled' => ['Customers can review what they received', 'check']],
    'Offers by email' => ['campaigns_enabled' => ['Campaigns can be sent', 'check'], 'campaign_per_minute' => ['At most this many emails a minute (ask your host for the limit)', 'int']],
    'Photos and space' => ['media_max_mb' => ['Largest photo, MB', 'int'], 'media_per_product' => ['Photos per product', 'int'], 'media_product_mb' => ['Space per product, MB', 'int'], 'media_total_mb' => ['Space for all uploads, MB', 'int'], 'host_quota_mb' => ['Disk size of your hosting plan, MB (from hPanel)', 'int']],
    'How long data is kept' => ['keep_logs_days' => ['Log files, days', 'int'], 'keep_carts_days' => ['Unused bags, days', 'int'], 'keep_events_days' => ['Content of gateway messages, days', 'int']],
];

$router->get('/admin/system', fn () => Response::redirect('/admin/settings?tab=system'));
$router->get('/admin/settings', function (Request $r) {
    $u = Ui::staff('system.view'); $all = ['system' => ['System health', 'system.view'], 'store' => ['Store settings', 'settings.edit'], 'staff' => ['Staff & roles', 'staff.manage'], 'storage' => ['Space', 'storage.manage'], 'audit' => ['Audit log', 'audit.view']];
    $all = array_filter($all, fn ($x) => Perm::can($u, $x[1])); $tab = $r->q('tab') ?: 'system'; if (!isset($all[$tab])) Perm::require($u, ['store' => 'settings.edit', 'staff' => 'staff.manage', 'audit' => 'audit.view'][$tab] ?? 'system.view'); if (!isset($all[$tab])) $tab = 'system';
    $tabs = Ui::tabs('/admin/settings', array_map(fn ($x) => $x[0], $all), $tab); $page = fn (string $h) => Ui::page('settings', 'Settings & system', $tabs . $h, $u);
    if ($tab === 'store') {
        $h = '<section class="panel"><h2>GST rates</h2><p class="small">Prices include GST. Ask your accountant to confirm each rate. An unconfirmed rate stops a product from being sold online.</p>' . implode('', array_map(fn ($t) => '<form method="post" action="/admin/tax/' . $t['id'] . '" class="row wrap">' . Ui::csrf() . '<b>' . Ui::e($t['name']) . '</b>' . Ui::input('hsn', 'HSN', $t['hsn'], 'text', 'pattern="[0-9]{4,8}"') . Ui::input('rate', 'GST % up to the limit', (int) $t['rate_bp'] / 100, 'number', 'step="0.01" min="0" max="40"') . Ui::input('threshold', 'Limit ₹ per piece (empty = none)', $t['threshold_paise'] === null ? '' : Money::plain((int) $t['threshold_paise']), 'text', 'inputmode="decimal"')
            . Ui::input('rate_above', 'GST % above the limit', $t['rate_above_bp'] === null ? '' : (int) $t['rate_above_bp'] / 100, 'number', 'step="0.01" min="0" max="40"') . Ui::input('confirmed', 'My accountant confirmed this', $t['confirmed'], 'checkbox') . '<button class="btn sm">Save</button></form>', Db::all('SELECT * FROM tax_classes ORDER BY id'))) . '</section><form method="post" action="/admin/settings" class="guard">' . Ui::csrf();
        foreach (ADMIN_STORE_SETTINGS as $g => $keys) $h .= '<section class="panel"><h2>' . $g . '</h2><div class="grid2">' . admin_setting_fields($keys) . '</div></section>';
        return $page($h . '<p><button class="btn">Save settings</button> <a href="/admin/shipping/rules">Delivery, boxes and cash on delivery</a></p></form><p class="small">Passwords, API keys and webhook secrets are not stored or shown here. They are only in the <code>.env</code> file on the server.</p>');
    }
    if ($tab === 'staff') {
        $roles = ['owner' => 'Owner (everything)', 'manager' => 'Manager', 'catalog' => 'Catalogue', 'fulfilment' => 'Packing and shipping', 'support' => 'Customer support', 'finance' => 'Finance'];
        $rows = Db::all('SELECT s.*, (SELECT COUNT(*) FROM staff_sessions x WHERE x.staff_id=s.id AND x.revoked_at IS NULL AND x.last_seen_at > UTC_TIMESTAMP() - INTERVAL 8 HOUR) live FROM staff_users s ORDER BY s.active DESC, s.id');
        $t = Ui::table($rows, ['Name' => 'name', 'Email' => 'email', 'Role' => fn ($x) => '<form method="post" action="/admin/staff/' . $x['id'] . '" class="inline">' . Ui::csrf() . '<input type="hidden" name="do" value="role"><select name="role" aria-label="Role of ' . Ui::e($x['name']) . '">' . implode('', array_map(fn ($k, $l) => '<option value="' . $k . '"' . ($k === $x['role'] ? ' selected' : '') . '>' . $l . '</option>', array_keys($roles), $roles)) . '</select><button class="btn sm ghost">Set</button></form>',
            'Two-step sign-in' => fn ($x) => !StaffAuth::mfaRequired() ? 'Off (password only)' : ($x['mfa_enabled'] ? 'On' : '<b class="warnc">Not set up</b>'), 'Active' => fn ($x) => $x['active'] ? 'Yes' : 'No', 'Signed in' => fn ($x) => (string) $x['live'], 'Last sign-in' => fn ($x) => Ui::ist($x['last_login_at']),
            '' => fn ($x) => (int) $x['id'] === (int) $u['id'] ? '<small>you</small>' : Ui::button('/admin/staff/' . $x['id'], 'Sign out everywhere', ['do' => 'revoke'], 'ghost') . Ui::button('/admin/staff/' . $x['id'], 'Reset two-step', ['do' => 'mfa'], 'ghost', false, 'First make sure it is really this person. They set up two-step sign-in again at the next sign-in.') . Ui::button('/admin/staff/' . $x['id'], $x['active'] ? 'Switch off' : 'Switch on', ['do' => 'active'], $x['active'] ? 'danger' : '')]);
        $new = '<form method="post" action="/admin/staff" class="panel grid2">' . Ui::csrf() . '<h2 class="span">Add a staff member</h2>' . Ui::input('name', 'Name', '', 'text', 'required maxlength="120"') . Ui::input('email', 'Email', '', 'email', 'required') . Ui::select('role', 'Role', $roles, 'support') . Ui::select('how', 'First sign-in', ['password' => 'Show me a one-time password to pass on', 'email' => 'Email an invitation link (valid 48 hours)']) . '<p class="span small">They choose their own password and set up two-step sign-in the first time. Give each person their own account.</p><div class="span"><button class="btn">Add</button></div></form>';
        $m = Ui::table(array_map(fn ($p, $who) => ['p' => $p] + array_fill_keys($who, 1), array_keys(Perm::MATRIX), Perm::MATRIX), ['Permission' => 'p'] + array_combine(array_values($roles), array_map(fn ($k) => fn ($x) => isset($x[$k]) ? '✓' : '', array_keys($roles))));
        return $page($t . $new . '<details class="panel"><summary>What each role can do</summary>' . $m . '</details>');
    }
    if ($tab === 'storage') {
        $s = Media::usage(); $un = Media::unused(); $h = '<div class="kpis">' . admin_kpi('Uploads', Media::mb($s['uploads']), 'limit ' . Media::mb($s['upload_limit'])) . admin_kpi('Files on the server', Media::mb(array_sum($s['parts']))) . admin_kpi('Database', $s['database'] === null ? 'unknown' : Media::mb($s['database']), 'estimate by MySQL') . admin_kpi('Hosting plan', $s['quota'] ? Media::mb($s['quota']) : 'Not entered', $s['quota'] ? Media::mb(max(0, $s['left'])) . ' left for this shop, before other sites and mail' : '<a href="/admin/settings?tab=store">Enter it</a>') . '</div><section class="panel"><h2>Where the space goes</h2>' . Ui::table(array_map(fn ($k, $v) => ['k' => $k, 'v' => $v], array_keys($s['parts']), $s['parts']), ['What' => 'k', 'Size' => fn ($x) => Media::mb($x['v'])]) . '</section>';
        $h .= '<section class="panel"><h2>Uploaded photos nobody uses</h2><p class="small">Not used by any product, page, offer, old order or older version. Photos from the last day are not listed.</p>' . ($un ? '<form method="post" action="/admin/storage/cleanup" data-confirm="Delete the ticked photos? This cannot be undone.">' . Ui::csrf() . '<p>' . count($un) . ' photos, ' . Media::mb((int) array_sum(array_column($un, 'bytes'))) . '</p>' . Ui::table(array_slice($un, 0, 200), [' ' => fn ($f) => '<input type="checkbox" name="files[]" value="' . Ui::e($f['file']) . '" aria-label="Delete ' . Ui::e($f['file']) . '">', 'Photo' => fn ($f) => App\View::pic($f['file'], '', '80px'), 'File' => 'file', 'Size' => fn ($f) => Media::mb((int) $f['bytes']), 'Uploaded' => fn ($f) => Ui::ist($f['created_at'])]) . '<button class="btn danger sm">Delete the ticked photos</button></form>' : '<p>None.</p>') . '</section>';
        return $page($h);
    }
    if ($tab === 'audit') {
        $w = []; $a = []; foreach (['action' => 'a.action LIKE ?', 'target' => 'a.target_id=?', 'request' => 'a.request_id=?'] as $k => $sql) if ($r->q($k) !== '') { $w[] = $sql; $a[] = $k === 'action' ? addcslashes($r->q($k), '%_\\') . '%' : $r->q($k); } if ($r->q('actor') !== '') { $w[] = "a.actor_type='staff' AND a.actor_id=?"; $a[] = (int) $r->q('actor'); } Grid::dates($r, 'a.created_at', $w, $a); $who = ['' => 'Anyone'] + array_column(Db::all('SELECT id, name FROM staff_users ORDER BY name'), 'name', 'id');
        return $page('<p class="small muted">Every staff action: who, what, the change (without personal data), the reason and the time. Entries cannot be edited here.</p>' . Grid::render($r, ['screen' => 'audit', 'path' => '/admin/settings', 'reset' => 'tab=audit', 'id' => 'a.id', 'select' => 'a.*, s.name', 'from' => "audit_log a LEFT JOIN staff_users s ON s.id=a.actor_id AND a.actor_type='staff'", 'where' => $w, 'args' => $a, 'sort' => '-at', 'filters' => Grid::filters($r, '/admin/settings', ['actor' => ['Who', $who], 'action' => ['Action starts with', 'text'], 'target' => ['Target number', 'text'], 'request' => ['Request id', 'text'], 'from' => ['From', 'date'], 'to' => ['To', 'date']], ['tab' => 'audit']),
            'cols' => ['at' => ['l' => 'When', 's' => 'a.id', 'h' => fn ($x) => Ui::ist($x['created_at'], 'd M Y H:i:s')], 'who' => ['l' => 'Who', 'h' => fn ($x) => Ui::e($x['name'] ?? $x['actor_type'])], 'act' => ['l' => 'Action', 's' => 'a.action', 'h' => 'action'], 'tgt' => ['l' => 'Target', 'h' => fn ($x) => Ui::e($x['target_type'] . ' ' . $x['target_id'])], 'chg' => ['l' => 'Change', 'h' => fn ($x) => $x['changes'] ? '<details><summary>view</summary><pre>' . Ui::e(json_encode(json_decode($x['changes'], true), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . '</pre></details>' : ''], 'why' => ['l' => 'Reason', 'h' => 'reason'], 'req' => ['l' => 'Request', 'h' => fn ($x) => '<code>' . Ui::e($x['request_id']) . '</code>']]]));
    }
    // system health
    $hb = array_column(Db::all('SELECT * FROM heartbeats'), null, 'name'); $ago = fn (?string $at) => $at ? Ui::ist($at) . ' (' . Ui::age($at) . ' ago)' : 'never'; $old = fn (?string $at, int $s) => !$at || strtotime($at . ' UTC') < time() - $s; $bad = fn (string $t) => '<b class="warnc">' . $t . '</b>';
    $jobs = array_column(Db::all('SELECT status, COUNT(*) n, MIN(run_at) oldest FROM jobs GROUP BY status'), null, 'status'); $late = Db::val("SELECT MIN(run_at) FROM jobs WHERE status='queued' AND run_at < UTC_TIMESTAMP() - INTERVAL 5 MINUTE"); $failed = Db::all("SELECT * FROM jobs WHERE status IN ('dead','failed') ORDER BY id DESC LIMIT 50");
    $hook = array_column(Db::all("SELECT provider, MAX(IF(signature_ok=1 AND processed_at IS NOT NULL, processed_at, NULL)) ok, SUM(received_at > UTC_TIMESTAMP() - INTERVAL 1 DAY) n, SUM(signature_ok=0 AND received_at > UTC_TIMESTAMP() - INTERVAL 1 DAY) bad, SUM(processed_at IS NULL AND signature_ok=1) open FROM provider_events GROUP BY provider"), null, 'provider'); $mail = Db::one("SELECT SUM(status='done' AND finished_at > UTC_TIMESTAMP() - INTERVAL 1 DAY) ok, SUM(status IN ('failed','dead')) bad, MAX(IF(status='done', finished_at, NULL)) last FROM jobs WHERE type LIKE 'notify.%'");
    $cron = $hb['cron']['at'] ?? $hb['worker']['at'] ?? (max(array_map(fn ($x) => $x['at'], array_filter($hb, fn ($x) => str_starts_with($x['name'], 'task:')) ?: [['at' => null]])) ?: null); $bk = $hb['backup']['at'] ?? null; $pm = Env::paymentsMode(); $sm = Env::shippingMode(); $mask = fn (string $k) => Ui::e(Env::masked($k)); $pend = Migrator::pending();
    $tick = '<div class="kpis">' . admin_kpi('Cron', $old($cron, 300) ? $bad('Not running') : 'Running', 'last ' . $ago($cron)) . admin_kpi('Waiting tasks', (string) ($jobs['queued']['n'] ?? 0), $late ? $bad('oldest is late since ' . Ui::ist($late, 'd M, H:i')) : 'on time') . admin_kpi('Failed tasks', (string) (($jobs['dead']['n'] ?? 0) + ($jobs['failed']['n'] ?? 0))) . admin_kpi('Backup', $old($bk, 93600) ? $bad('Old or missing') : 'Fresh', 'last ' . $ago($bk)) . admin_kpi('Emails, 24 hours', (string) (int) $mail['ok'], (int) $mail['bad'] ? $bad((int) $mail['bad'] . ' failed') : 'none failed') . admin_kpi('Database', $pend ? $bad(count($pend) . ' updates waiting') : 'Up to date', 'PHP ' . PHP_VERSION) . '</div>';
    $int = [['Payments', strtoupper($pm) . (Env::get('PAYMENTS_MODE') === 'live' && $pm !== 'live' ? ' (live was asked for, but LIVE_LAUNCH_APPROVED is not “yes”)' : ''), 'Key ' . $mask('RAZORPAY_KEY_ID') . ', secret ' . $mask('RAZORPAY_KEY_SECRET') . ', webhook secret ' . $mask('RAZORPAY_WEBHOOK_SECRET'), $hook['razorpay'] ?? null], ['Courier', strtoupper($sm), 'Login ' . $mask('SHIPROCKET_EMAIL') . ', password ' . $mask('SHIPROCKET_PASSWORD') . ', webhook token ' . $mask('SHIPROCKET_WEBHOOK_TOKEN'), $hook['shiprocket'] ?? null], ['Email', strtoupper(Env::get('MAIL_MODE', 'log')), 'From ' . Ui::e(Env::get('MAIL_FROM', '') ?: 'not set'), null], ['WhatsApp messages', 'OFF', 'Needs an approved WhatsApp Business API account', null], ['Backups', Env::get('BACKUP_KEY') ? 'ON' : 'OFF', 'Key ' . $mask('BACKUP_KEY'), null], ['Content security policy', Env::bool('CSP_ENFORCE') ? 'ENFORCED' : 'REPORT ONLY', '', null], ['HTTPS only (HSTS)', Env::bool('HSTS') ? 'ON' : 'OFF', '', null]];
    $off = Settings::bool('checkout_disabled'); $inc = Perm::can($u, 'settings.edit') ? '<section class="panel ' . ($off ? 'warn' : '') . '"><h2>Stop new orders</h2><p>' . ($off ? '<b>Online checkout is stopped.</b> Products show “ask on WhatsApp”. Payments already made are still confirmed.' : 'Use this when payments or stock look wrong. Orders already paid are not affected.') . '</p>' . Ui::button('/admin/settings/incident', $off ? 'Open checkout again' : 'Stop new checkouts now', ['on' => $off ? 0 : 1], $off ? '' : 'danger', true) . '</section>' : '';
    $sim = $sm === 'simulate' && Perm::can($u, 'settings.edit') ? '<section class="panel sim"><h2>Test controls (simulator only)</h2><div class="row wrap">' . Ui::button('/admin/settings/fail-booking', Settings::bool('fail_next_booking') ? 'Next booking will fail: cancel' : 'Make the next courier booking fail', ['on' => Settings::bool('fail_next_booking') ? 0 : 1], 'ghost') . Ui::button('/admin/settings/fail-booking', Settings::bool('sim_rates_down') ? 'Courier prices are down: bring back' : 'Take courier prices down', ['what' => 'rates', 'on' => Settings::bool('sim_rates_down') ? 0 : 1], 'ghost') . '</div></section>' : '';
    $ready = App\Readiness::items();
    return $page(Ui::stamp() . $tick . '<div class="grid2"><section class="panel"><h2>Connections</h2>' . Ui::table($int, ['What' => fn ($x) => Ui::e($x[0]), 'Mode' => fn ($x) => '<b>' . Ui::e($x[1]) . '</b>', 'Set up (secrets are never shown)' => fn ($x) => '<small>' . $x[2] . '</small>', 'Webhooks' => fn ($x) => $x[3] ? 'Last good one ' . $ago($x[3]['ok']) . '<br><small>' . (int) $x[3]['n'] . ' in 24 hours, ' . (int) $x[3]['bad'] . ' with a bad signature, ' . (int) $x[3]['open'] . ' not processed</small>' : ($x[0] === 'Payments' || $x[0] === 'Courier' ? 'none yet' : '')]) . '</section><section class="panel"><h2>Ready for online sales?</h2><ul class="ready">' . implode('', array_map(fn ($x) => '<li' . ($x[1] ? ' class="ok"' : '') . '>' . Ui::e($x[0]) . (!$x[1] && $x[2] ? ' <a href="' . $x[2] . '">Open</a>' : '') . '</li>', $ready)) . '</ul></section></div>'
        . '<section class="panel" id="alerts"><h2>Alerts</h2>' . Ui::table(Db::all('SELECT * FROM alerts ORDER BY status, last_at DESC LIMIT 30'), ['Alert' => 'message', 'Status' => fn ($x) => Ui::pill($x['status']), 'Times' => 'count', 'First' => fn ($x) => Ui::ist($x['first_at']), 'Last' => fn ($x) => Ui::ist($x['last_at']), '' => fn ($x) => $x['status'] === 'open' ? Ui::button('/admin/alerts/resolve', 'Done', ['kind' => $x['kind']], 'ghost') : ''], 'No alerts.') . '<form method="post" action="/admin/alerts/check" class="inline">' . Ui::csrf() . '<button class="btn sm ghost">Run the checks now</button></form></section>'
        . '<section class="panel"><h2>Failed tasks</h2><p class="small">Retrying is safe: every task checks what was already done.</p>' . Ui::table($failed, ['Task' => 'type', 'Tries' => fn ($x) => $x['attempts'] . ' of ' . $x['max_attempts'], 'Error' => 'last_error', 'Created' => fn ($x) => Ui::ist($x['created_at']), '' => fn ($x) => Ui::button('/admin/queue/retry', 'Retry', ['job' => $x['id'], 'back' => 'system'], 'ghost')], 'No failed tasks.') . '</section><details class="panel"><summary>Regular tasks</summary>' . Ui::table(array_map(fn ($t, $s) => ['t' => $t, 's' => $s] + ($hb['task:' . $t] ?? ['at' => null, 'info' => '']), array_keys(Scheduler::TASKS), Scheduler::TASKS), ['Task' => 't', 'Runs every' => fn ($x) => $x['s'] < 3600 ? $x['s'] / 60 . ' min' : $x['s'] / 3600 . ' h', 'Last run' => fn ($x) => $x['at'] ? $ago($x['at']) : 'never', 'Result' => 'info']) . '</details>' . $inc . $sim);
});

$router->post('/admin/alerts/resolve', function (Request $r) { Ui::act($r, 'system.view'); App\Alerts::resolve($r->p('kind')); Audit::log('alert.resolve', 'alert', mb_substr($r->p('kind'), 0, 64)); return Ui::back('/admin/settings?tab=system', 'Marked done. It comes back if it happens again.'); });
$router->post('/admin/storage/cleanup', function (Request $r) { Ui::act($r, 'storage.manage'); $n = Media::cleanup(array_map('strval', $r->arr('files'))); return Ui::back('/admin/settings?tab=storage', "$n photos deleted."); });
$router->post('/admin/settings', function (Request $r) {
    $u = Ui::act($r, 'settings.edit');
    try { $m = admin_save_settings($r->arr('s'), array_merge(...array_values(ADMIN_STORE_SETTINGS)), (int) $u['id'], 'store'); } catch (DomainException $e) { return Ui::back('/admin/settings?tab=store', $e->getMessage() . ' Nothing was saved.', 'bad'); }
    return Ui::back('/admin/settings?tab=store', $m);
});

$router->post('/admin/settings/incident', function (Request $r) {
    $u = Ui::act($r, 'settings.edit');
    if ($r->p('reason') === '') return Ui::back('/admin/settings', 'Give a reason.', 'bad');
    $on = $r->int('on') === 1;
    Settings::set('checkout_disabled', $on ? '1' : '0', (int) $u['id']);
    Audit::log($on ? 'incident.checkout_off' : 'incident.checkout_on', 'settings', 'checkout_disabled', ['checkout_disabled' => $on], $r->p('reason'));
    if ($on) \App\Alerts::raise('checkout_disabled', 'Online checkout was switched off: ' . mb_substr($r->p('reason'), 0, 150));
    else \App\Alerts::resolve('checkout_disabled');
    \App\Catalog::flush();
    return Ui::back('/admin/settings', $on ? 'New checkouts are stopped.' : 'Checkout is back on.');
});

$router->post('/admin/settings/fail-booking', function (Request $r) {
    $u = Ui::act($r, 'settings.edit');
    if (Env::shippingMode() !== 'simulate') throw HttpException::forbidden('Only in simulate mode.');
    $k = $r->p('what') === 'rates' ? 'sim_rates_down' : 'fail_next_booking';
    Settings::set($k, $r->int('on') === 1 ? '1' : '0', (int) $u['id']);
    Audit::log('test.' . $k, 'settings', $k, ['on' => $r->int('on')]);
    return Ui::back('/admin/settings', 'Saved.');
});

$router->post('/admin/staff', function (Request $r) {
    Ui::act($r, 'staff.manage');
    $email = strtolower($r->p('email'));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL) || $r->p('name') === '') return Ui::back('/admin/settings?tab=staff', 'Enter a name and a valid email.', 'bad');
    if (Db::val('SELECT 1 FROM staff_users WHERE email=?', [$email])) return Ui::back('/admin/settings?tab=staff', 'That email already has an account.', 'bad');
    $pass = rtrim(strtr(base64_encode(random_bytes(12)), '+/', 'Kx'), '=');
    try { $id = StaffAuth::create($email, $r->p('name'), $r->p('role'), $pass, true); } catch (InvalidArgumentException) { return Ui::back('/admin/settings?tab=staff', 'Choose a role.', 'bad'); }
    Audit::log('staff.create', 'staff', $id, ['email' => $email, 'role' => $r->p('role')]);
    if ($r->p('how') === 'email') {
        \App\Mail::send($email, 'Your staff account at Eniyan Tex Mart', 'Hello ' . $r->p('name') . ",\n\nChoose your password here within 48 hours: " . \App\Storefront::url('admin/reset?t=' . StaffAuth::issueReset('staff', $id, 172800)) . "\n\nAfter that you set up two-step sign-in on your phone. Never share this link.");
        return Ui::back('/admin/settings?tab=staff', 'Invitation sent to ' . $email . '.');
    }
    return Ui::page('settings', 'Staff member added', '<section class="panel narrow"><p>Give <b>' . Ui::e($email) . '</b> this one-time password in person or by phone (not by email). It is shown only once:</p><p class="key">' . Ui::e($pass) . '</p><p class="small">They choose their own password and set up two-step sign-in when they first sign in at /admin/login.</p><a class="btn" href="/admin/settings?tab=staff">Done</a></section>');
});

$router->post('/admin/staff/{id}', function (Request $r, array $a) {
    $u = Ui::act($r, 'staff.manage');
    $id = (int) $a['id'];
    $s = Db::one('SELECT * FROM staff_users WHERE id=?', [$id]) ?? throw HttpException::notFound();
    $owners = (int) Db::val("SELECT COUNT(*) FROM staff_users WHERE role='owner' AND active=1");
    $lastOwner = $s['role'] === 'owner' && $s['active'] && $owners <= 1;
    switch ($r->p('do')) {
        case 'role':
            $role = $r->p('role');
            if ($lastOwner && $role !== 'owner') return Ui::back('/admin/settings?tab=staff', 'Keep at least one active owner.', 'bad');
            if (!isset(array_flip(['owner', 'manager', 'catalog', 'fulfilment', 'support', 'finance'])[$role])) throw HttpException::notFound();
            Db::update('staff_users', ['role' => $role], 'id=?', [$id]);
            Db::run('UPDATE staff_sessions SET revoked_at=UTC_TIMESTAMP() WHERE staff_id=? AND revoked_at IS NULL', [$id]);
            Audit::log('staff.role', 'staff', $id, ['role' => ['from' => $s['role'], 'to' => $role]]);
            break;
        case 'revoke':
            Db::run('UPDATE staff_sessions SET revoked_at=UTC_TIMESTAMP() WHERE staff_id=? AND revoked_at IS NULL', [$id]);
            Audit::log('staff.sessions_revoked', 'staff', $id);
            break;
        case 'mfa':
            Db::update('staff_users', ['mfa_enabled' => 0, 'mfa_secret_enc' => null, 'recovery_codes' => null], 'id=?', [$id]);
            Db::run('UPDATE staff_sessions SET revoked_at=UTC_TIMESTAMP() WHERE staff_id=? AND revoked_at IS NULL', [$id]);
            Audit::log('staff.mfa_reset', 'staff', $id);
            break;
        case 'active':
            if ($id === (int) $u['id'] || $lastOwner) return Ui::back('/admin/settings?tab=staff', 'You cannot deactivate yourself or the last owner.', 'bad');
            Db::update('staff_users', ['active' => $s['active'] ? 0 : 1], 'id=?', [$id]);
            Db::run('UPDATE staff_sessions SET revoked_at=UTC_TIMESTAMP() WHERE staff_id=? AND revoked_at IS NULL', [$id]);
            Audit::log($s['active'] ? 'staff.deactivate' : 'staff.reactivate', 'staff', $id);
            break;
        default: throw HttpException::notFound();
    }
    return Ui::back('/admin/settings?tab=staff', 'Saved. Their open sessions were signed out.');
});

$router->post('/admin/tax/{id}', function (Request $r, array $a) {
    Ui::act($r, 'settings.edit');
    $t = Db::one('SELECT * FROM tax_classes WHERE id=?', [(int) $a['id']]) ?? throw HttpException::notFound();
    $bp = fn (string $v) => $v === '' ? null : (int) round((float) $v * 100);
    $set = ['hsn' => preg_replace('/\D/', '', $r->p('hsn')), 'rate_bp' => (int) $bp($r->p('rate')), 'threshold_paise' => $r->p('threshold') === '' ? null : Money::fromRupees($r->p('threshold')),
        'rate_above_bp' => $bp($r->p('rate_above')), 'confirmed' => $r->p('confirmed') ? 1 : 0];
    if ($set['rate_bp'] < 0 || $set['rate_bp'] > 4000 || ($set['threshold_paise'] !== null) !== ($set['rate_above_bp'] !== null)) return Ui::back('/admin/settings?tab=store', 'Rates are 0 to 40%. Give both a threshold and the rate above it, or neither.', 'bad');
    Db::update('tax_classes', $set, 'id=?', [$t['id']]);
    Audit::log('tax.update', 'tax_class', $t['code'], Audit::diff($t, $set));
    \App\Catalog::flush();
    return Ui::back('/admin/settings?tab=store', 'GST class saved.');
});