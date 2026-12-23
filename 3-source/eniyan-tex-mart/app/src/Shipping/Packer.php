<?php
declare(strict_types=1);
namespace App\Shipping;

/* Pure packing arithmetic (no I/O). Grams and millimetres are integers.
   goods weight = Σ quantity × unit weight, where the unit weight already includes the item's own polybag or box.
   packed weight = goods + the outer box once per parcel. Items lie flat and are stacked in columns inside one box. */
final class Packer
{
    /**
     * @param array<int,array{qty:int,weight_g:int,length_mm:int,width_mm:int,height_mm:int,preset_id?:?int}> $lines
     * @param array<int,array{id:int,name:string,length_mm:int,width_mm:int,height_mm:int,wall_mm:int,tare_g:int,max_weight_g:int}> $presets
     * @return ?array<int,array> parcels, or null when the basket cannot be packed automatically
     */
    public static function pack(array $lines, array $presets, int $maxParcels): ?array
    {
        if (!$lines || !$presets) return null;
        $units = [];
        foreach ($lines as $i => $l) {
            if ($l['weight_g'] <= 0 || min($l['length_mm'], $l['width_mm'], $l['height_mm']) <= 0) return null;
            $d = [$l['length_mm'], $l['width_mm'], $l['height_mm']]; rsort($d); // flat: the thinnest side is the height
            for ($n = 0; $n < $l['qty']; $n++) $units[] = ['line' => $i, 'g' => $l['weight_g'], 'l' => $d[0], 'w' => $d[1], 'h' => $d[2], 'preset' => $l['preset_id'] ?? null];
        }
        usort($units, fn ($a, $b) => [$b['l'] * $b['w'], $b['h'], $a['line']] <=> [$a['l'] * $a['w'], $a['h'], $b['line']]);
        usort($presets, fn ($a, $b) => [self::volume($a), $a['tare_g'], $a['id']] <=> [self::volume($b), $b['tare_g'], $b['id']]);
        $parcels = [];
        while ($units) {
            if (count($parcels) >= $maxParcels) return null;
            if ($box = self::smallest($units, $presets)) { $parcels[] = self::parcel($units, $box); break; }
            // too much for one box: fill one parcel as far as it goes, then start the next
            $take = [];
            foreach ($units as $k => $u) if (self::smallest(array_merge(array_values($take), [$u]), $presets)) { $take[$k] = $u; }
            if (!$take) return null; // a single item fits no box
            $parcels[] = self::parcel(array_values($take), self::smallest(array_values($take), $presets));
            $units = array_values(array_diff_key($units, $take));
        }
        return $parcels;
    }

    private static function volume(array $p): int { return $p['length_mm'] * $p['width_mm'] * $p['height_mm']; }

    private static function smallest(array $units, array $presets): ?array
    {
        $want = array_unique(array_column($units, 'preset'));
        if (count($want) === 1 && $want[0]) foreach ($presets as $p) if ((int) $p['id'] === (int) $want[0] && self::fits($units, $p)) return $p; // the product's own box first
        foreach ($presets as $p) if (self::fits($units, $p)) return $p;
        return null;
    }

    public static function fits(array $units, array $p): bool
    {
        if (array_sum(array_column($units, 'g')) + $p['tare_g'] > $p['max_weight_g']) return false;
        $in = [$p['length_mm'] - 2 * $p['wall_mm'], $p['width_mm'] - 2 * $p['wall_mm'], $p['height_mm'] - 2 * $p['wall_mm']];
        $l = max(array_column($units, 'l')); $w = max(array_column($units, 'w'));
        $cols = max(intdiv($in[0], $l) * intdiv($in[1], $w), intdiv($in[0], $w) * intdiv($in[1], $l));
        if ($cols < 1) return false;
        $hs = array_column($units, 'h'); rsort($hs);
        $stack = array_fill(0, min($cols, count($hs)), 0);
        foreach ($hs as $h) {
            foreach ($stack as $c => $used) if ($used + $h <= $in[2]) { $stack[$c] += $h; continue 2; }
            return false;
        }
        return true;
    }

    private static function parcel(array $units, array $p): array
    {
        $qty = []; foreach ($units as $u) $qty[$u['line']] = ($qty[$u['line']] ?? 0) + 1;
        ksort($qty);
        $goods = array_sum(array_column($units, 'g'));
        return ['preset' => $p['name'], 'length_mm' => $p['length_mm'], 'width_mm' => $p['width_mm'], 'height_mm' => $p['height_mm'], 'goods_g' => $goods, 'tare_g' => $p['tare_g'], 'weight_g' => $goods + $p['tare_g'], 'lines' => $qty];
    }

    /** Volumetric grams = packed cm³ ÷ divisor, in kg, rounded up to the gram. mm³ ÷ divisor gives grams directly. */
    public static function volumetricG(int $lMm, int $wMm, int $hMm, int $divisor = 5000): int
    {
        $v = $lMm * $wMm * $hMm; return intdiv($v + $divisor - 1, $divisor);
    }

    /** The weight a courier is expected to charge for: the higher of the two, at least the minimum, rounded up to a slab. An estimate only. */
    public static function chargeableG(int $actualG, int $volumetricG, int $slabG = 500, int $minG = 500): int
    {
        $g = max($actualG, $volumetricG, $minG); $slabG = max(1, $slabG);
        return intdiv($g + $slabG - 1, $slabG) * $slabG;
    }

    public static function kg(int $grams): string { return sprintf('%d.%03d', intdiv($grams, 1000), $grams % 1000); }
    /** Whole centimetres, rounded up, because the courier's rate call accepts integers. */
    public static function cm(int $mm): int { return max(1, intdiv($mm + 9, 10)); }
}
