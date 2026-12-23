<?php
declare(strict_types=1);
namespace App;

/* Escaping and small template helpers shared by storefront and admin. */
final class View
{
    public static function e(mixed $v): string { return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }

    /** Render a PHP template from app/views with variables; templates must escape with $e(). */
    public static function render(string $tpl, array $vars = []): string
    {
        $e = [self::class, 'e'];
        $money = [Money::class, 'format'];
        extract($vars, EXTR_SKIP);
        ob_start();
        try { require APP_ROOT . '/views/' . $tpl . '.php'; }
        catch (\Throwable $t) { ob_end_clean(); throw $t; }
        return (string) ob_get_clean();
    }

    public static function asset(string $path): string
    {
        $f = PUBLIC_ROOT . '/' . $path;
        return $path . (is_file($f) ? '?v=' . substr(md5(filemtime($f) . ':' . filesize($f)), 0, 10) : '');
    }

    private static ?array $img = null;

    public static function images(): array
    {
        return self::$img ??= (is_file(APP_ROOT . '/views/images.json') ? json_decode((string) file_get_contents(APP_ROOT . '/views/images.json'), true) : []) + Media::manifest();
    }

    /** <picture> with AVIF/WebP srcset and the original as fallback (same markup as UI.pic in components.js). */
    public static function pic(string $f, string $alt = '', string $sizes = '100vw', string $attrs = 'loading="lazy"'): string
    {
        $m = self::images()[$f] ?? null;
        if (!$m) return '<img src="assets/img/' . self::e($f) . '" alt="' . self::e($alt) . '" ' . $attrs . ' decoding="async">';
        $base = preg_replace('/\.[^.]+$/', '', $f);
        $set = fn ($ext) => implode(', ', array_map(fn ($w) => "assets/img/opt/$base-$w.$ext {$w}w", $m['sizes']));
        return '<picture>' . (($m['fmt'] ?? '') === 'webp' ? '' : '<source type="image/avif" srcset="' . $set('avif') . '" sizes="' . $sizes . '">') . '<source type="image/webp" srcset="' . $set('webp') . '" sizes="' . $sizes . '">'
            . '<img src="assets/img/' . self::e($f) . '" alt="' . self::e($alt) . '" width="' . $m['w'] . '" height="' . $m['h'] . '" ' . $attrs . ' decoding="async"></picture>';
    }

    /** Several stylesheets as one file with a content-based name, made on first use. If the folder is not writable the single files are linked. */
    public static function css(array $names): string
    {
        $dir = PUBLIC_ROOT . '/assets/css'; $files = array_map(fn ($n) => "$dir/$n.css", $names); $id = '';
        foreach ($files as $f) $id .= basename($f) . filesize($f) . filemtime($f);
        $out = 'all-' . substr(sha1($id), 0, 12) . '.css';
        if (!is_file("$dir/$out")) {
            $css = ''; foreach ($files as $f) $css .= preg_replace('#/\*(?!!).*?\*/#s', '', (string) file_get_contents($f)) . "\n";
            $css = preg_replace('/\n\s*/', "\n", $css);
            if (@file_put_contents("$dir/$out.tmp", $css, LOCK_EX) && @rename("$dir/$out.tmp", "$dir/$out")) { foreach (glob("$dir/all-*.css") ?: [] as $old) if (filemtime($old) < time() - 7 * 86400) @unlink($old); }
            else return implode("\n", array_map(fn ($n) => '<link rel="stylesheet" href="' . self::asset("assets/css/$n.css") . '">', $names));
        }
        return '<link rel="stylesheet" href="assets/css/' . $out . '">';
    }
}
