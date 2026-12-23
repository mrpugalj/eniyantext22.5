<?php
declare(strict_types=1);
namespace App\Shipping;

/* Who pays the freight. Pure rules, shown to staff in Shipping → Rules & calculator. */
final class Policy
{
    public const RULES = [
        'The threshold is compared with the goods value after sale prices and coupons, before delivery and COD charges. Exactly the threshold counts.',
        'If every item is marked “free delivery”, or the threshold is reached, standard delivery costs the customer ₹0 and the shop pays the full freight.',
        'In a mixed bag the customer pays the lower of (a) freight for only the chargeable items in their own box and (b) freight for the whole parcel. The shop pays the difference.',
        'The courier is always booked for the complete parcel at its real weight.',
        'Express is an upgrade: the customer pays the standard charge plus the full difference between express and standard freight.',
        'The cash-on-delivery fee is a separate, fixed charge. The courier’s own COD cost is shown to staff as a shop cost and is never added to the delivery price.',
        'PIN rules can block delivery, block COD or switch free delivery off for remote areas. The customer is told before paying.',
        'If a coupon drops the bag below the threshold, delivery is charged again and the page says so.',
        'When an item is returned the delivery and COD charges are not refunded automatically; staff can include them for damaged or wrong items.',
    ];

    /** @return array{0:int,1:int} [customer pays, shop pays] for standard delivery. $subset = null when nothing is chargeable. */
    public static function split(int $full, ?int $subset, bool $free): array
    {
        $pay = $free || $subset === null ? 0 : min($full, $subset);
        return [$pay, $full - $pay];
    }

    /** @return array{0:int,1:int} for the express upgrade */
    public static function express(int $expressFull, int $standardFull, int $standardPrice): array
    {
        $pay = $standardPrice + max(0, $expressFull - $standardFull);
        return [$pay, $expressFull - $pay];
    }

    public static function thresholdReached(bool $enabled, int $threshold, int $goodsAfterDiscount): bool
    {
        return $enabled && $threshold > 0 && $goodsAfterDiscount >= $threshold;
    }

    /** First two PIN digits → GST state codes that use them. Catches a wrong state, which would also give the wrong GST split. */
    private const PIN = ['11' => '07', '12' => '06', '13' => '06', '14' => '03', '15' => '03', '16' => '04,03,06', '17' => '02', '18' => '01', '19' => '01,38', '20' => '09', '21' => '09', '22' => '09', '23' => '09', '24' => '09,05', '25' => '09', '26' => '09,05',
        '27' => '09', '28' => '09', '30' => '08', '31' => '08', '32' => '08', '33' => '08', '34' => '08', '36' => '24', '37' => '24', '38' => '24', '39' => '24,26', '40' => '27,30', '41' => '27', '42' => '27', '43' => '27', '44' => '27', '45' => '23', '46' => '23', '47' => '23',
        '48' => '23', '49' => '22', '50' => '36', '51' => '37', '52' => '37', '53' => '37,34', '56' => '29', '57' => '29', '58' => '29', '59' => '29', '60' => '33,34', '61' => '33', '62' => '33', '63' => '33', '64' => '33', '67' => '32,34', '68' => '32,31', '69' => '32',
        '70' => '19', '71' => '19', '72' => '19', '73' => '19,11', '74' => '19,35', '75' => '21', '76' => '21', '77' => '21', '78' => '18', '79' => '12,13,14,15,16,17', '80' => '10', '81' => '10,20', '82' => '20,10', '83' => '20', '84' => '10', '85' => '10,20'];

    public static function pinMatchesState(string $pin, string $state): bool
    {
        $s = self::PIN[substr($pin, 0, 2)] ?? null;
        return $s === null || in_array($state, explode(',', $s), true);
    }
}
