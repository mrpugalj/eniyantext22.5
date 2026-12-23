<?php
declare(strict_types=1);
namespace App;

/* Safe rich text for policies and descriptions: a small Markdown subset. Everything is escaped first, then only
   headings, lists, bold and http(s)/mailto/tel links are turned into tags — no raw HTML can get through. */
final class Markup
{
    public static function safe(string $src): string
    {
        $out = []; $list = false;
        $src = preg_replace('/^\xEF\xBB\xBF/', '', $src); // files saved by some editors start with a byte-order mark
        foreach (preg_split('/\R{2,}/', trim(str_replace("\r", '', $src))) as $block) {
            $lines = explode("\n", $block);
            if (preg_match('/^(#{1,3}) (.+)$/', $lines[0], $m) && count($lines) === 1) { $h = max(2, strlen($m[1])); $out[] = "<h$h>" . self::inline($m[2]) . "</h$h>"; continue; } // the page owns <h1>
            if (preg_match('/^[-*] /', $lines[0])) { $out[] = '<ul>' . implode('', array_map(fn ($l) => '<li>' . self::inline(preg_replace('/^[-*] /', '', $l)) . '</li>', $lines)) . '</ul>'; continue; }
            $out[] = '<p>' . implode('<br>', array_map([self::class, 'inline'], $lines)) . '</p>';
        }
        return implode("\n", $out);
    }

    private static function inline(string $s): string
    {
        $s = View::e($s);
        $s = preg_replace('/\*\*(.+?)\*\*/', '<strong>$1</strong>', $s);
        return preg_replace_callback('/\[([^\]]+)\]\(((?:https?:\/\/|mailto:|tel:|\/(?!\/))[^\s)]*)\)/', fn ($m) => '<a href="' . $m[2] . '"' . ($m[2][0] === '/' ? '' : ' rel="nofollow noopener"') . '>' . $m[1] . '</a>', $s);
    }
}
