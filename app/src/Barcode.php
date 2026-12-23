<?php
declare(strict_types=1);
namespace App;

/* Code 128 (set B) as SVG, made on demand. Internal labels only: SKU / variant code or order number, never customer details. */
final class Barcode
{
    private const W = ['212222','222122','222221','121223','121322','131222','122213','122312','132212','221213','221312','231212','112232','122132','122231','113222','123122','123221','223211','221132','221231','213212','223112','312131','311222','321122','321221','312212','322112','322211','212123','212321','232121','111323','131123','131321','112313','132113','132311','211313','231113','231311','112133','112331','132131','113123','113321','133121','313121','211331','231131','213113','213311','213131','311123','311321','331121','312113','312311','332111','314111','221411','431111','111224','111422','121124','121421','141122','141221','112214','112412','122114','122411','142112','142211','241211','221114','413111','241112','134111','111242','121142','121241','114212','124112','124211','411212','421112','421211','212141','214121','412121','111143','111341','131141','114113','114311','411113','411311','113141','114131','311141','411131','211412','211214','211232','2331112'];

    public static function valid(string $s): bool { return (bool) preg_match('/^[\x20-\x7e]{1,32}$/', $s); }

    /** Bar/space widths for the whole symbol: start B, data, checksum, stop. */
    public static function widths(string $s): string
    {
        if (!self::valid($s)) throw new \InvalidArgumentException('Barcodes take 1–32 plain characters');
        $sum = 104; $o = self::W[104];
        foreach (str_split($s) as $i => $c) { $v = ord($c) - 32; $sum += $v * ($i + 1); $o .= self::W[$v]; }
        return $o . self::W[$sum % 103] . self::W[106];
    }

    public static function svg(string $s, int $height = 44): string
    {
        $x = 10; $r = '';
        foreach (str_split(self::widths($s)) as $i => $w) { if ($i % 2 === 0) $r .= "<rect x=\"$x\" width=\"$w\" height=\"$height\"/>"; $x += (int) $w; }
        $x += 10;
        return "<svg class=\"bc\" viewBox=\"0 0 $x $height\" preserveAspectRatio=\"none\" role=\"img\" aria-label=\"Barcode " . View::e($s) . "\" shape-rendering=\"crispEdges\">$r</svg>";
    }

    /** Short unique internal code for a variant: ETV + zero-padded id + a check digit, so a mistyped number is noticed. */
    public static function forVariant(int $id): string { $n = str_pad((string) $id, 6, '0', STR_PAD_LEFT); $c = 0; foreach (str_split($n) as $i => $d) $c += (int) $d * ($i % 2 ? 3 : 1); return 'ETV' . $n . ((10 - $c % 10) % 10); }
    public static function forOrder(int $number, int $parcel = 1): string { return 'ETO' . $number . '-' . $parcel; }
}
