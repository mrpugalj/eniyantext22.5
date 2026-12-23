<?php
declare(strict_types=1);
namespace App;

/* Money is always integer paise. These helpers convert and format; they never use floats for arithmetic. */
final class Money
{
    public static function fromRupees(string $s): ?int
    {
        $s = str_replace([',', '₹', ' '], '', trim($s));
        if ($s === '') return null;
        if (!preg_match('/^\d{1,9}(\.\d{1,2})?$/', $s)) return null; // not an amount: callers show a friendly message
        [$r, $p] = array_pad(explode('.', $s), 2, '0');
        return (int) $r * 100 + (int) str_pad($p, 2, '0');
    }

    public static function format(?int $paise, bool $symbol = true): string
    {
        if ($paise === null) return '—';
        $neg = $paise < 0; $paise = abs($paise);
        $r = intdiv($paise, 100); $p = $paise % 100;
        $s = (string) $r;
        if (strlen($s) > 3) { $last = substr($s, -3); $rest = substr($s, 0, -3); $rest = preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', $rest); $s = $rest . ',' . $last; }
        return ($neg ? '−' : '') . ($symbol ? '₹' : '') . $s . ($p ? '.' . str_pad((string) $p, 2, '0', STR_PAD_LEFT) : '');
    }

    public static function plain(int $paise): string { return sprintf('%d.%02d', intdiv($paise, 100), abs($paise % 100)); }

    /** Split $total across $weights proportionally; remainders go to the largest weights so the parts always sum exactly. */
    public static function allocate(int $total, array $weights): array
    {
        $sum = array_sum($weights);
        if ($sum <= 0) return array_map(fn () => 0, $weights);
        $parts = []; $rema = [];
        foreach ($weights as $k => $w) { $parts[$k] = intdiv($total * $w, $sum); $rema[$k] = ($total * $w) % $sum; }
        $left = $total - array_sum($parts);
        arsort($rema);
        foreach (array_keys($rema) as $k) { if ($left <= 0) break; $parts[$k]++; $left--; }
        return $parts;
    }
}
