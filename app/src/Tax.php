<?php
declare(strict_types=1);
namespace App;

/* GST on tax-inclusive prices. Rate can depend on the per-piece value (apparel thresholds).
   Intra-state supply (ship-to state = seller state) splits into CGST + SGST; otherwise IGST. */
final class Tax
{
    /** @param array{rate_bp:int,threshold_paise:?int,rate_above_bp:?int} $class */
    public static function rateFor(array $class, int $unitValuePaise): int
    {
        if ($class['threshold_paise'] !== null && $class['rate_above_bp'] !== null && $unitValuePaise > (int) $class['threshold_paise']) return (int) $class['rate_above_bp'];
        return (int) $class['rate_bp'];
    }

    /** Tax contained in an inclusive amount: amount × r / (1 + r), rounded half-up to the paisa. */
    public static function includedTax(int $inclusivePaise, int $rateBp): int
    {
        if ($rateBp <= 0 || $inclusivePaise <= 0) return 0;
        return intdiv($inclusivePaise * $rateBp * 2 + (10000 + $rateBp), 2 * (10000 + $rateBp));
    }

    /** @return array{cgst:int,sgst:int,igst:int} */
    public static function split(int $taxPaise, string $shipStateCode, string $sellerStateCode): array
    {
        if ($shipStateCode === $sellerStateCode) { $c = intdiv($taxPaise, 2); return ['cgst' => $c, 'sgst' => $taxPaise - $c, 'igst' => 0]; }
        return ['cgst' => 0, 'sgst' => 0, 'igst' => $taxPaise];
    }

    /** GST state codes (first two digits of GSTIN). */
    public const STATES = [
        '01' => 'Jammu and Kashmir', '02' => 'Himachal Pradesh', '03' => 'Punjab', '04' => 'Chandigarh', '05' => 'Uttarakhand', '06' => 'Haryana',
        '07' => 'Delhi', '08' => 'Rajasthan', '09' => 'Uttar Pradesh', '10' => 'Bihar', '11' => 'Sikkim', '12' => 'Arunachal Pradesh', '13' => 'Nagaland',
        '14' => 'Manipur', '15' => 'Mizoram', '16' => 'Tripura', '17' => 'Meghalaya', '18' => 'Assam', '19' => 'West Bengal', '20' => 'Jharkhand',
        '21' => 'Odisha', '22' => 'Chhattisgarh', '23' => 'Madhya Pradesh', '24' => 'Gujarat', '26' => 'Dadra and Nagar Haveli and Daman and Diu',
        '27' => 'Maharashtra', '29' => 'Karnataka', '30' => 'Goa', '31' => 'Lakshadweep', '32' => 'Kerala', '33' => 'Tamil Nadu', '34' => 'Puducherry',
        '35' => 'Andaman and Nicobar Islands', '36' => 'Telangana', '37' => 'Andhra Pradesh', '38' => 'Ladakh',
    ];
}
