<?php
declare(strict_types=1);
namespace App;

/* Merchant settings editable in the admin console (non-secret). Secrets live only in .env. */
final class Settings
{
    public const DEFAULTS = [
        'store_name' => 'Eniyan Tex Mart',
        'seller_legal_name' => '',            // merchant input
        'seller_gstin' => '',                 // merchant input
        'seller_state_code' => '33',          // Tamil Nadu
        'pickup_name' => 'Eniyan Tex Mart',
        'pickup_location_code' => 'Primary',  // Shiprocket pickup location nickname
        'pickup_address' => '48C, TVS Street',
        'pickup_city' => 'Rasipuram',
        'pickup_pin' => '637408',
        'pickup_state_code' => '33',
        'pickup_email' => '',
        'pickup_phone' => '9597023901',
        'shipping_flat_paise' => '9900',
        'free_shipping_above_paise' => '199900',
        'free_threshold_enabled' => '0',      // off = the limit above never triggers
        'fallback_enabled' => '0',            // allow the flat charge when no live courier price can be read
        'fallback_max_g' => '5000',
        'fallback_cod' => '0',
        'ship_markup_paise' => '0',           // packing/handling added to the courier price
        'rate_tax_included' => '1',           // 1 = the courier price already contains GST (check with the courier account)
        'rate_tax_bp' => '1800',
        'volumetric_divisor' => '5000',
        'slab_g' => '500',
        'min_chargeable_g' => '500',
        'max_parcels' => '3',
        'courier_block' => '',                // courier ids never offered, comma separated
        'express_enabled' => '0',
        'quote_minutes' => '10',
        'charge_tax_confirmed' => '0',        // accountant confirmed how delivery and COD charges are taxed
        'shipping_sac' => '',
        'cod_enabled' => '0',
        'cod_max_paise' => '500000',
        'cod_fee_paise' => '4900',
        'cod_verify' => '1',                  // staff confirm a COD order by phone before it is booked
        'hold_minutes' => '15',
        'return_window_days' => '7',
        'default_parcel_g' => '800',
        'default_parcel_dims_mm' => '350x250x50',
        'invoice_prefix' => 'ETM/',
        'seller_address' => '48C, TVS Street, Rasipuram, Tamil Nadu 637408',
        'media_max_mb' => '5', 'media_per_product' => '12', 'media_product_mb' => '20', 'media_total_mb' => '2048',
        'host_quota_mb' => '',                // the hosting plan's disk size: merchant input, shown as "not entered" until filled in
        'keep_logs_days' => '30', 'keep_carts_days' => '60', 'keep_events_days' => '180',
        'reviews_enabled' => '1',
        'campaigns_enabled' => '0', 'campaign_per_minute' => '10',
        'support_email' => 'eniyantexmart@gmail.com',
        'support_phone' => '+91 95970 23901',
        'whatsapp' => '919597023901',
        'checkout_disabled' => '0',           // incident switch: stops new checkouts, keeps verification/reconciliation running
        'sim_rates_down' => '0',              // staging only: simulate a courier outage
        'fail_next_booking' => '0',           // staging only: make the next simulated courier booking fail once
    ];

    private static ?array $cache = null;

    public static function all(): array
    {
        if (self::$cache === null) {
            $rows = [];
            try { foreach (Db::all('SELECT k, v FROM settings') as $r) $rows[$r['k']] = $r['v']; } catch (\Throwable) {}
            self::$cache = $rows + self::DEFAULTS;
        }
        return self::$cache;
    }

    public static function get(string $k): string { return (string) (self::all()[$k] ?? ''); }
    public static function int(string $k): int { return (int) self::get($k); }
    public static function bool(string $k): bool { return self::get($k) === '1'; }

    public static function set(string $k, string $v, ?int $staffId = null): void
    {
        if (!array_key_exists($k, self::DEFAULTS)) throw new \InvalidArgumentException("Unknown setting $k");
        Db::run('INSERT INTO settings (k, v, updated_by) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE v=VALUES(v), updated_by=VALUES(updated_by)', [$k, $v, $staffId]);
        self::$cache = null;
    }

    /** Short fingerprint of every rule that can change a delivery price. Stored with each accepted quote. */
    public static function ruleVersion(): string
    {
        $k = ['shipping_flat_paise', 'free_shipping_above_paise', 'free_threshold_enabled', 'fallback_enabled', 'fallback_max_g', 'fallback_cod', 'ship_markup_paise', 'rate_tax_included', 'rate_tax_bp', 'max_parcels',
            'courier_block', 'express_enabled', 'cod_enabled', 'cod_max_paise', 'cod_fee_paise', 'pickup_pin'];
        return substr(sha1(json_encode([array_map([self::class, 'get'], $k), Db::all('SELECT prefix, rule FROM pin_rules WHERE active=1 ORDER BY id'), Db::all('SELECT id, length_mm, width_mm, height_mm, wall_mm, tare_g, max_weight_g FROM package_presets WHERE active=1 ORDER BY id'), Env::shippingMode()])), 0, 12);
    }

    public static function flush(): void { self::$cache = null; }
}
