<?php
declare(strict_types=1);
namespace App\Web;

use App\Response;
use App\Security;
use App\Session;
use App\Storefront;
use App\View;

/* Helpers for the transactional storefront pages (bag, checkout, account, order) — private, never cached, never indexed. */
final class Pages
{
    public static function shell(string $title, string $body, array $extra = []): string
    {
        $flash = '';
        foreach (Session::takeFlash() as [$t, $m]) $flash .= '<div class="notice ' . ($t === 'ok' ? 'ok' : 'err') . '" role="status">' . View::e($m) . '</div>';
        return Storefront::layout($extra + ['key' => 'account', 'title' => $title . ' | ' . Storefront::NAME, 'desc' => $title, 'noindex' => true, 'csrf' => true,
            'main' => '<section style="padding-top:clamp(20px,3vw,36px)"><div class="wrap shop-flow">' . $flash . $body . '</div></section>',
            'extraHead' => '<link rel="stylesheet" href="' . View::asset('assets/css/shop.css') . '">' . ($extra['extraHead'] ?? '')]);
    }

    public static function private(string $html, int $status = 200): Response
    {
        return Response::html($html, $status, ['Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex, nofollow']);
    }

    public static function message(string $title, string $msg): string
    {
        return self::shell($title, '<div class="panel"><h1>' . View::e($title) . '</h1><p>' . View::e($msg) . '</p><p><a class="btn btn-primary" href="/">Back to the shop</a></p></div>');
    }

    public static function field(string $name, string $label, string $value = '', array $errors = [], string $attrs = '', string $type = 'text'): string
    {
        $err = $errors[$name] ?? '';
        $id = 'f-' . $name;
        return '<div class="fld' . ($err ? ' bad' : '') . '"><label for="' . $id . '">' . View::e($label) . '</label>'
            . ($type === 'textarea' ? '<textarea class="field" id="' . $id . '" name="' . $name . '" ' . $attrs . '>' . View::e($value) . '</textarea>'
            : '<input class="field" id="' . $id . '" name="' . $name . '" type="' . $type . '" value="' . View::e($value) . '" ' . $attrs . ($err ? ' aria-invalid="true" aria-describedby="' . $id . '-e"' : '') . '>')
            . ($err ? '<small class="err" id="' . $id . '-e">' . View::e($err) . '</small>' : '') . '</div>';
    }

    public static function csrf(): string { return Security::csrfField(); }
    public static function e(mixed $v): string { return View::e($v); }
}
