<?php
declare(strict_types=1);
/* Staff sign-in: password → forced rotation → MFA enrolment / check. Password reset by emailed one-time link. */

use App\Admin\Ui;
use App\{Audit, Crypto, Db, Env, HttpException, Mail, Request, Response, Security, Session, StaffAuth, Totp};

$router->get('/admin/login', function () {
    if (StaffAuth::ready()) return Response::redirect('/admin/');
    return Ui::page('', 'Staff sign-in', '<form method="post" class="panel narrow stack" action="/admin/login">' . Ui::csrf()
        . Ui::input('email', 'Email', '', 'email', 'required autocomplete="username"') . Ui::input('password', 'Password', '', 'password', 'required autocomplete="current-password"')
        . '<button class="btn">Sign in</button><a href="/admin/forgot">Forgot password?</a></form>', null);
});

$router->post('/admin/login', function (Request $r) {
    Security::checkCsrf($r);
    $err = StaffAuth::attempt($r->p('email'), $r->p('password'), $r->ip);
    if ($err) return Ui::back('/admin/login', $err, 'bad');
    return Response::redirect('/admin/');
});

$router->post('/admin/logout', function (Request $r) {
    Security::checkCsrf($r);
    if ($u = StaffAuth::user()) Audit::log('staff.logout', 'staff', $u['id']);
    StaffAuth::logout();
    return Response::redirect('/admin/login');
});

$router->get('/admin/rotate', function () {
    $u = StaffAuth::user() ?? throw HttpException::redirect('/admin/login');
    return Ui::page('', 'Choose a new password', '<form method="post" class="panel narrow stack" action="/admin/rotate">' . Ui::csrf()
        . '<p>' . ($u['must_rotate'] ? 'Your password was set by someone else. Choose your own before you continue.' : 'Change your password.') . ' Use at least 12 characters.</p>'
        . Ui::input('current', 'Current password', '', 'password', 'required autocomplete="current-password"')
        . Ui::input('password', 'New password', '', 'password', 'required minlength="12" autocomplete="new-password"')
        . Ui::input('confirm', 'Repeat new password', '', 'password', 'required minlength="12" autocomplete="new-password"') . '<button class="btn">Save password</button></form>', null);
});

$router->post('/admin/rotate', function (Request $r) {
    Security::checkCsrf($r);
    $u = StaffAuth::user() ?? throw HttpException::redirect('/admin/login');
    $new = $r->post['password'] ?? '';
    if (!password_verify((string) ($r->post['current'] ?? ''), $u['password_hash'])) return Ui::back('/admin/rotate', 'Current password is wrong.', 'bad');
    if ($new !== ($r->post['confirm'] ?? null)) return Ui::back('/admin/rotate', 'The two new passwords do not match.', 'bad');
    if (password_verify($new, $u['password_hash'])) return Ui::back('/admin/rotate', 'Choose a password you have not used here.', 'bad');
    if ($e = StaffAuth::validPassword($new)) return Ui::back('/admin/rotate', $e, 'bad');
    StaffAuth::setPassword((int) $u['id'], $new);
    Audit::log('staff.password_changed', 'staff', $u['id']);
    return Ui::back('/admin/', 'Password saved. Other sessions were signed out.');
});

$router->get('/admin/mfa/enrol', function () {
    $u = StaffAuth::user() ?? throw HttpException::redirect('/admin/login');
    if (!StaffAuth::mfaRequired()) throw HttpException::redirect('/admin/');
    if ($u['must_rotate']) throw HttpException::redirect('/admin/rotate');
    if ($u['mfa_enabled']) throw HttpException::redirect('/admin/mfa');
    $secret = Session::get('mfa_pending') ?: Totp::newSecret();
    Session::set('mfa_pending', $secret);
    $uri = Totp::uri($secret, $u['email']);
    return Ui::page('', 'Set up two-step sign-in', '<div class="panel narrow stack"><p>Open an authenticator app (Google Authenticator, Microsoft Authenticator, 1Password…), choose <b>add account → enter a setup key</b>, and type this key:</p>'
        . '<p class="key" aria-label="Setup key">' . Ui::e(trim(chunk_split($secret, 4, ' '))) . '</p><details><summary>Setup link (for apps that accept one)</summary><code class="wrap">' . Ui::e($uri) . '</code></details>'
        . '<form method="post" action="/admin/mfa/enrol" class="stack">' . Ui::csrf() . Ui::input('code', '6-digit code from the app', '', 'text', 'required inputmode="numeric" pattern="[0-9]{6}" autocomplete="one-time-code"')
        . '<button class="btn">Turn on</button></form></div>', null);
});

$router->post('/admin/mfa/enrol', function (Request $r) {
    Security::checkCsrf($r);
    $u = StaffAuth::user() ?? throw HttpException::redirect('/admin/login');
    $secret = (string) Session::get('mfa_pending');
    if ($u['mfa_enabled'] || !$secret) throw HttpException::redirect('/admin/mfa');
    if (!Totp::verify($secret, $r->p('code'))) return Ui::back('/admin/mfa/enrol', 'That code did not match. Check the time on your phone and try again.', 'bad');
    $codes = StaffAuth::enrolMfa($u, $secret);
    Session::forget('mfa_pending');
    StaffAuth::passMfa();
    return Ui::page('', 'Save your recovery codes', '<div class="panel narrow stack"><p>Each code works once if you lose your phone. They are shown <b>only now</b>. Store them somewhere safe and offline.</p><ul class="codes">'
        . implode('', array_map(fn ($c) => '<li><code>' . Ui::e($c) . '</code></li>', $codes)) . '</ul><a class="btn" href="/admin/">I have saved them</a></div>', StaffAuth::user());
});

$router->get('/admin/mfa', function () {
    $u = StaffAuth::user() ?? throw HttpException::redirect('/admin/login');
    if (!StaffAuth::mfaRequired()) throw HttpException::redirect('/admin/');
    if (!$u['mfa_enabled']) throw HttpException::redirect('/admin/mfa/enrol');
    if ($u['mfa_passed']) throw HttpException::redirect('/admin/');
    return Ui::page('', 'Two-step sign-in', '<form method="post" class="panel narrow stack" action="/admin/mfa">' . Ui::csrf()
        . Ui::input('code', 'Code from your authenticator app, or a recovery code', '', 'text', 'required autocomplete="one-time-code" maxlength="11"') . '<button class="btn">Continue</button></form>', null);
});

$router->post('/admin/mfa', function (Request $r) {
    Security::checkCsrf($r);
    $u = StaffAuth::user() ?? throw HttpException::redirect('/admin/login');
    if (!Security::throttle('mfa:' . $u['id'], 6, 900)) return Ui::back('/admin/mfa', 'Too many tries. Wait 15 minutes.', 'bad');
    if (!StaffAuth::verifyMfa($u, $r->p('code'))) { Audit::log('staff.mfa_failed', 'staff', $u['id'], [], '', $u); return Ui::back('/admin/mfa', 'That code did not work.', 'bad'); }
    Security::clearThrottle('mfa:' . $u['id']);
    StaffAuth::passMfa();
    return Response::redirect('/admin/');
});

$router->get('/admin/forgot', fn () => Ui::page('', 'Reset staff password', '<form method="post" class="panel narrow stack" action="/admin/forgot">' . Ui::csrf()
    . Ui::input('email', 'Your staff email', '', 'email', 'required') . '<button class="btn">Email me a reset link</button></form>', null));

$router->post('/admin/forgot', function (Request $r) {
    Security::checkCsrf($r);
    $email = strtolower($r->p('email'));
    if (Security::throttle('staff-reset:' . $email, 3, 3600) && ($u = Db::one('SELECT * FROM staff_users WHERE email=? AND active=1', [$email]))) {
        $t = StaffAuth::issueReset('staff', (int) $u['id']);
        Mail::send($u['email'], 'Reset your admin password', "Open this link within 30 minutes to choose a new password:\n" . Env::siteUrl() . '/admin/reset?t=' . $t . "\n\nIf you did not ask for this, ignore this email.");
        Audit::log('staff.reset_requested', 'staff', $u['id'], [], '', $u);
    }
    return Ui::back('/admin/login', 'If that email belongs to a staff account, a reset link is on its way.');
});

$router->get('/admin/reset', function (Request $r) {
    $t = $r->q('t');
    if ($t !== '') { Session::set('staff_reset', $t); return Response::redirect('/admin/reset'); } // keep the token out of the address bar and referrers
    return Ui::page('', 'Choose a new password', '<form method="post" class="panel narrow stack" action="/admin/reset">' . Ui::csrf()
        . Ui::input('password', 'New password (12+ characters)', '', 'password', 'required minlength="12" autocomplete="new-password"') . '<button class="btn">Save</button></form>', null);
});

$router->post('/admin/reset', function (Request $r) {
    Security::checkCsrf($r);
    $p = (string) ($r->post['password'] ?? '');
    if ($e = StaffAuth::validPassword($p)) return Ui::back('/admin/reset', $e, 'bad');
    $id = StaffAuth::consumeReset('staff', (string) Session::get('staff_reset'));
    Session::forget('staff_reset');
    if (!$id) return Ui::back('/admin/forgot', 'That link has expired or was already used. Ask for a new one.', 'bad');
    StaffAuth::setPassword($id, $p);
    Db::run('UPDATE staff_sessions SET revoked_at=UTC_TIMESTAMP() WHERE staff_id=? AND revoked_at IS NULL', [$id]);
    Audit::log('staff.password_reset', 'staff', $id, [], '', ['id' => $id, '_type' => 'staff']);
    return Ui::back('/admin/login', 'Password changed. Sign in with the new one.');
});
