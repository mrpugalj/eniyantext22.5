<?php
declare(strict_types=1);
/* Front controller. On Hostinger this file sits directly in public_html with app/ beside it
   (older layout: app/ one level up). Set APP_DIR if it lives elsewhere. */
$appDir = getenv('APP_DIR') ?: (is_dir(__DIR__ . '/app') ? __DIR__ . '/app' : dirname(__DIR__) . '/app');
require $appDir . '/bootstrap.php';

use App\{Alerts, Audit, HttpException, Request, Response, Router, Storefront};

$req = Request::fromGlobals();
Audit::$requestId = $req->id;
Audit::$ip = $req->ip;
$router = new Router();
require APP_ROOT . '/routes/web.php';
require APP_ROOT . '/routes/admin.php';

try {
    $res = $router->dispatch($req);
} catch (HttpException $e) {
    if ($e->location) $res = Response::redirect($e->location, $e->status);
    elseif ($req->wantsJson()) $res = Response::json(['error' => $e->getMessage(), 'errors' => $e->errors], $e->status);
    elseif ($e->status === 404 && ($to = App\Cms::redirect($req->path))) $res = Response::redirect($to, 301);
    elseif ($e->status === 404) $res = Response::html(Storefront::notFound(), 404);
    else $res = Response::html(App\Web\Pages::message($e->status === 403 ? 'Not allowed' : 'Something needs attention', $e->getMessage()), $e->status);
} catch (Throwable $t) {
    error_log(sprintf('[%s] %s: %s in %s:%d', $req->id, get_class($t), $t->getMessage(), $t->getFile(), $t->getLine()));
    $msg = App\Env::bool('APP_DEBUG') ? $t->getMessage() : 'Something went wrong on our side. Please try again in a minute. Reference: ' . $req->id;
    try {
        Alerts::countError();
        $res = $req->wantsJson() ? Response::json(['error' => $msg], 500) : Response::html(App\Web\Pages::message('Sorry', $msg), 500);
    } catch (Throwable $t2) {
        // The normal error page needs the database. When that is down (or .env is missing), answer with a page that needs nothing.
        error_log(sprintf('[%s] error page failed: %s: %s', $req->id, get_class($t2), $t2->getMessage()));
        $res = etm_offline_page($t instanceof PDOException || $t2 instanceof PDOException, $req->id);
    }
}
$res->headers['X-Request-Id'] = $req->id;
if ($req->method === 'HEAD') $res->body = '';
$res->send();

/** A self-contained page for when the shop cannot start. It never shows secrets or error details. */
function etm_offline_page(bool $dbDown, string $id): Response
{
    $noEnv = !is_file(BASE_ROOT . '/.env') && getenv('DB_HOST') === false;
    if ($noEnv) {
        $title = 'Setup needed';
        $body = '<p>The website files are installed, but the settings file <code>.env</code> is missing.</p>'
            . '<p>In Hostinger File Manager, open <code>public_html</code>, copy <code>.env.example</code> to <code>.env</code> and fill in the database name, user and password from hPanel &rarr; Databases. Then import <code>database/schema.sql</code> and <code>database/seed.sql</code> in phpMyAdmin.</p>';
    } elseif ($dbDown) {
        $title = 'Back soon';
        $body = '<p>The shop cannot reach its database right now. Please try again in a few minutes.</p>'
            . '<p class="s">Owner: check DB_HOST, DB_NAME, DB_USER and DB_PASS in <code>.env</code>, and that the tables were imported.</p>';
    } else {
        $title = 'Sorry';
        $body = '<p>Something went wrong on our side. Please try again in a minute.</p>';
    }
    $html = '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<meta name="robots" content="noindex"><title>' . $title . ' | Eniyan Tex Mart</title><style>'
        . 'body{margin:0;font-family:system-ui,sans-serif;background:#faf6f1;color:#2b1a22;display:grid;place-items:center;min-height:100vh}'
        . 'main{max-width:34rem;padding:2rem;background:#fff;border-radius:14px;box-shadow:0 4px 24px #4b1d3118}'
        . 'h1{color:#4b1d31;margin-top:0}code{background:#f3ece6;padding:0 .3em;border-radius:4px}.s,.r{color:#6b5a62;font-size:.9rem}</style></head>'
        . '<body><main><h1>' . $title . '</h1>' . $body . '<p class="r">Reference: ' . htmlspecialchars($id) . '</p></main></body></html>';
    return Response::html($html, 503);
}
