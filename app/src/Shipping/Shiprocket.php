<?php
declare(strict_types=1);
namespace App\Shipping;

use App\Db;
use App\Env;
use App\Http\Client;
use App\Payments\ProviderError;
use App\Settings;

/* Shiprocket external API v1 (https://apiv2.shiprocket.in/v1/external). The API user's login comes from .env;
   the 10-day token is cached in the settings table, never shown in the admin. */
final class Shiprocket implements Courier
{
    private const BASE = 'https://apiv2.shiprocket.in/v1/external';

    public function __construct(private ?Client $http = null) { $this->http ??= new Client(); }
    public function name(): string { return 'shiprocket'; }

    private function token(bool $refresh = false): string
    {
        $cached = Db::one("SELECT v, updated_at FROM settings WHERE k='_shiprocket_token'");
        if (!$refresh && $cached && strtotime($cached['updated_at'] . ' UTC') > time() - 8 * 86400) return \App\Crypto::decrypt($cached['v'], 'shiprocket');
        $r = $this->http->request('POST', self::BASE . '/auth/login', ['Content-Type' => 'application/json'], json_encode(['email' => Env::get('SHIPROCKET_EMAIL'), 'password' => Env::get('SHIPROCKET_PASSWORD')]));
        $j = json_decode($r['body'], true) ?: [];
        if (empty($j['token'])) throw new ProviderError('Shiprocket login failed (' . $r['status'] . ')', $r['status']);
        Db::run("INSERT INTO settings (k, v) VALUES ('_shiprocket_token', ?) ON DUPLICATE KEY UPDATE v=VALUES(v)", [\App\Crypto::encrypt($j['token'], 'shiprocket')]);
        return $j['token'];
    }

    private function call(string $method, string $path, ?array $body = null, bool $retried = false): array
    {
        if (!Env::get('SHIPROCKET_EMAIL') || !Env::get('SHIPROCKET_PASSWORD')) throw new ProviderError('Shiprocket login is not configured', 401);
        $r = $this->http->request($method, self::BASE . $path, ['Authorization' => 'Bearer ' . $this->token(), 'Content-Type' => 'application/json'], $body === null ? null : json_encode($body));
        if ($r['status'] === 401 && !$retried) { $this->token(true); return $this->call($method, $path, $body, true); }
        $j = json_decode($r['body'], true) ?: [];
        if ($r['status'] >= 400) throw new ProviderError('Shiprocket ' . $r['status'] . ': ' . ($j['message'] ?? 'request failed'), $r['status']);
        return $j;
    }

    /** Real weight and box size go to Shiprocket, which applies volumetric weight itself. "rate" is its all-in price; cod_charges is the COD part of it. */
    public function rates(string $fromPin, string $toPin, int $weightG, bool $cod, int $declaredPaise, array $dimsMm): array
    {
        $j = $this->call('GET', '/courier/serviceability/?' . http_build_query(['pickup_postcode' => $fromPin, 'delivery_postcode' => $toPin, 'weight' => Packer::kg($weightG), 'cod' => $cod ? 1 : 0,
            'declared_value' => intdiv($declaredPaise + 99, 100), 'length' => Packer::cm($dimsMm[0]), 'breadth' => Packer::cm($dimsMm[1]), 'height' => Packer::cm($dimsMm[2])]));
        if (!isset($j['data']['available_courier_companies'])) {
            if ((int) ($j['status'] ?? 0) === 404) return []; // Shiprocket answers 200 with status 404 when no courier serves the pair
            throw new ProviderError('Shiprocket sent no courier list', 502);
        }
        $out = [];
        foreach ($j['data']['available_courier_companies'] as $c) {
            $rate = self::paise($c['rate'] ?? null);
            if (!$rate || !empty($c['blocked'])) continue; // never offer a courier without a real price
            $days = preg_match('/^\d+$/', (string) ($c['estimated_delivery_days'] ?? '')) ? (int) $c['estimated_delivery_days'] : null;
            $out[] = ['id' => (int) $c['courier_company_id'], 'name' => (string) $c['courier_name'], 'rate_paise' => $rate, 'cod_paise' => $cod ? min($rate, (int) self::paise($c['cod_charges'] ?? 0)) : 0, 'etd_days' => $days, 'cod' => (bool) (int) ($c['cod'] ?? 0)];
        }
        return $out;
    }

    /** "98.5" / 98.5 → 9850 without float drift; null when it is not an amount. */
    public static function paise(mixed $v): ?int { return is_numeric($v) && $v >= 0 ? (int) round((float) number_format((float) $v, 2, '.', '') * 100) : null; }
    private static function rs(int $paise): string { return \App\Money::plain($paise); }

    /** Shiprocket works out what the courier collects as sub_total + shipping_charges + transaction_charges, so the COD fee must go in transaction_charges. */
    public function createOrder(array $o, array $items, array $s): array
    {
        $j = $this->call('POST', '/orders/create/adhoc', [
            'order_id' => $s['ref'], 'order_date' => (new \DateTimeImmutable($o['placed_at'], new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('Asia/Kolkata'))->format('Y-m-d H:i'), 'pickup_location' => Settings::get('pickup_location_code'),
            'billing_customer_name' => $o['name'], 'billing_last_name' => '', 'billing_address' => $o['ship_line1'], 'billing_address_2' => $o['ship_line2'], 'billing_city' => $o['ship_city'],
            'billing_pincode' => $o['ship_pin'], 'billing_state' => $o['ship_state'], 'billing_country' => 'India', 'billing_email' => $o['email'], 'billing_phone' => $o['phone'], 'shipping_is_billing' => true,
            'order_items' => array_map(fn ($i) => ['name' => mb_substr($i['name'], 0, 100), 'sku' => $i['sku'], 'units' => (int) $i['qty'], 'selling_price' => self::rs(intdiv((int) $i['net_paise'], max(1, (int) $i['qty']))), 'hsn' => $i['hsn']], $items),
            'payment_method' => $o['payment_method'] === 'cod' ? 'COD' : 'Prepaid', 'sub_total' => self::rs($s['money']['goods']), 'shipping_charges' => self::rs($s['money']['shipping']),
            'transaction_charges' => self::rs($s['money']['cod_fee']), 'giftwrap_charges' => 0, 'total_discount' => 0,
            'length' => self::cmExact((int) $s['length_mm']), 'breadth' => self::cmExact((int) $s['width_mm']), 'height' => self::cmExact((int) $s['height_mm']), 'weight' => Packer::kg((int) $s['weight_g']),
        ]);
        if (empty($j['shipment_id'])) throw new ProviderError('Shiprocket did not return a shipment id: ' . ($j['message'] ?? ''), 422);
        return ['order_id' => (string) $j['order_id'], 'shipment_id' => (string) $j['shipment_id']];
    }

    private static function cmExact(int $mm): string { return sprintf('%d.%d', intdiv(max(5, $mm), 10), max(5, $mm) % 10); }

    public function findOrder(string $ref): ?array
    {
        $j = $this->call('GET', '/orders?' . http_build_query(['search' => $ref, 'per_page' => 20]));
        foreach ($j['data'] ?? [] as $x) {
            if (strcasecmp((string) ($x['channel_order_id'] ?? ''), $ref) !== 0 || stripos((string) ($x['status'] ?? ''), 'cancel') !== false) continue;
            if ($sid = $x['shipments'][0]['id'] ?? null) return ['order_id' => (string) $x['id'], 'shipment_id' => (string) $sid];
        }
        return null;
    }

    public function cancelOrder(string $id): void { $this->call('POST', '/orders/cancel', ['ids' => [(int) $id]]); }

    public function assignAwb(string $shipmentId, ?int $courierId): array
    {
        $j = $this->call('POST', '/courier/assign/awb', array_filter(['shipment_id' => (int) $shipmentId, 'courier_id' => $courierId]));
        $d = $j['response']['data'] ?? [];
        if (empty($d['awb_code'])) throw new ProviderError('AWB not assigned: ' . ($j['message'] ?? 'no courier'), 422);
        return ['awb' => (string) $d['awb_code'], 'courier' => (string) ($d['courier_name'] ?? ''), 'courier_id' => (int) ($d['courier_company_id'] ?? 0)];
    }

    public function schedulePickup(array $ids): array { return $this->call('POST', '/courier/generate/pickup', ['shipment_id' => array_map('intval', $ids)]); }
    public function label(array $ids): string { return (string) ($this->call('POST', '/courier/generate/label', ['shipment_id' => array_map('intval', $ids)])['label_url'] ?? ''); }
    public function manifest(array $ids): string { return (string) ($this->call('POST', '/manifests/generate', ['shipment_id' => array_map('intval', $ids)])['manifest_url'] ?? ''); }

    public function track(string $awb): array
    {
        $j = $this->call('GET', '/courier/track/awb/' . rawurlencode($awb));
        $t = $j['tracking_data'] ?? [];
        $events = array_map(fn ($a) => ['status' => Shipping::mapStatus((string) ($a['sr-status-label'] ?? $a['activity'] ?? '')), 'location' => (string) ($a['location'] ?? ''), 'note' => (string) ($a['activity'] ?? ''), 'at' => \App\Webhooks::time((string) ($a['date'] ?? ''))], $t['shipment_track_activities'] ?? []);
        return ['status' => Shipping::mapStatus((string) ($t['shipment_track'][0]['current_status'] ?? '')), 'events' => $events];
    }

    public function createReturn(array $o, array $items, array $s): array
    {
        $p = Settings::all();
        $j = $this->call('POST', '/orders/create/return', [
            'order_id' => $s['ref'], 'order_date' => gmdate('Y-m-d'),
            'pickup_customer_name' => $o['name'], 'pickup_address' => $o['ship_line1'], 'pickup_address_2' => $o['ship_line2'], 'pickup_city' => $o['ship_city'], 'pickup_state' => $o['ship_state'],
            'pickup_country' => 'India', 'pickup_pincode' => $o['ship_pin'], 'pickup_email' => $o['email'], 'pickup_phone' => $o['phone'],
            'shipping_customer_name' => $p['pickup_name'], 'shipping_address' => $p['pickup_address'], 'shipping_city' => $p['pickup_city'], 'shipping_country' => 'India', 'shipping_pincode' => $p['pickup_pin'],
            'shipping_state' => \App\Tax::STATES[$p['pickup_state_code']] ?? throw new ProviderError('Set the pickup state in Store settings first', 422), 'shipping_email' => $p['pickup_email'] ?: $p['support_email'], 'shipping_phone' => $p['pickup_phone'],
            'order_items' => array_map(fn ($i) => ['name' => $i['name'], 'sku' => $i['sku'], 'units' => (int) $i['qty'], 'selling_price' => self::rs(intdiv((int) $i['net_paise'], max(1, (int) $i['qty'])))], $items),
            'payment_method' => 'Prepaid', 'sub_total' => self::rs((int) array_sum(array_column($items, 'net_paise'))),
            'length' => self::cmExact((int) $s['length_mm']), 'breadth' => self::cmExact((int) $s['width_mm']), 'height' => self::cmExact((int) $s['height_mm']), 'weight' => Packer::kg((int) $s['weight_g']),
        ]);
        if (empty($j['shipment_id'])) throw new ProviderError('Shiprocket did not return a shipment id for the return', 422);
        return ['order_id' => (string) $j['order_id'], 'shipment_id' => (string) $j['shipment_id']];
    }

    public function ndrAction(string $awb, string $action, string $comment): array
    {
        return $this->call('POST', '/ndr/' . rawurlencode($awb) . '/action', ['action' => $action, 'comments' => $comment]);
    }
}
