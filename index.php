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
    Alerts::countError();
    $msg = App\Env::bool('APP_DEBUG') ? $t->getMessage() : 'Something went wrong on our side. Please try again in a minute. Reference: ' . $req->id;
    $res = $req->wantsJson() ? Response::json(['error' => $msg], 500) : Response::html(App\Web\Pages::message('Sorry', $msg), 500);
}
$res->headers['X-Request-Id'] = $req->id;
if ($req->method === 'HEAD') $res->body = '';
$res->send();
