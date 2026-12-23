<?php
declare(strict_types=1);
namespace App;

/* What still has to be entered or proven before real online sales. Read-only; the switches themselves are in .env and Settings. */
final class Readiness
{
    /** @return array<int,array{0:string,1:bool,2:string}> [text, done, link] */
    public static function items(): array
    {
        $s = '/admin/settings?tab=store';
        return [
            ['Legal business name on invoices', Settings::get('seller_legal_name') !== '', $s], ['GSTIN', Settings::get('seller_gstin') !== '', $s],
            ['GST rates confirmed by your accountant', !(int) Db::val('SELECT COUNT(*) FROM tax_classes WHERE confirmed=0'), $s], ['Tax on delivery and COD charges confirmed by your accountant', Settings::bool('charge_tax_confirmed'), $s],
            ['Your real box sizes and box weights', !(int) Db::val("SELECT COUNT(*) FROM package_presets WHERE active=1 AND name LIKE '%(starter size)%'"), '/admin/shipping/rules'],
            ['Shipping, returns, terms and privacy policies published', (int) Db::val('SELECT COUNT(DISTINCT kind) FROM policies WHERE published_at IS NOT NULL') === 4, '/admin/content?tab=policies'],
            ['At least one product ready to sell online', (bool) Db::val("SELECT 1 FROM products WHERE status='published' AND listing_verified=1 LIMIT 1"), '/admin/products?state=enquiry'],
            ['Online payments switched on (.env)', Env::paymentsMode() !== 'off', ''], ['Courier account switched on (.env), or the flat tariff allowed', Env::shippingMode() !== 'off' || Settings::bool('fallback_enabled'), '/admin/shipping/rules'],
            ['Order emails are really sent (MAIL_MODE=mail)', Env::get('MAIL_MODE', 'log') === 'mail', ''], ['Backup key set, and a backup from the last 26 hours', (bool) Env::get('BACKUP_KEY') && (bool) Db::val("SELECT 1 FROM heartbeats WHERE name='backup' AND at > UTC_TIMESTAMP() - INTERVAL 26 HOUR"), '/admin/settings?tab=system'],
        ];
    }
}
