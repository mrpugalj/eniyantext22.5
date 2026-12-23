<?php
declare(strict_types=1);
namespace App;

/* GST tax invoices and credit notes with gap-free numbering per financial year (April–March). */
final class Invoices
{
    public static function fy(?int $t = null): string
    {
        $t ??= time(); $y = (int) gmdate('Y', $t + 19800); if ((int) gmdate('n', $t + 19800) < 4) $y--;
        return $y . '-' . substr((string) ($y + 1), 2);
    }

    /** Issue once per order (idempotent). */
    public static function issue(int $orderId): array
    {
        return Db::tx(function () use ($orderId) {
            if ($inv = Db::one('SELECT * FROM invoices WHERE order_id=?', [$orderId])) return $inv;
            $o = Db::one('SELECT * FROM orders WHERE id=? FOR UPDATE', [$orderId]);
            if (!in_array($o['payment_status'], ['paid', 'cod_pending', 'cod_collected', 'partially_refunded', 'refunded', 'void'], true)) throw new \DomainException('Invoices are issued for paid or confirmed orders only');
            if (in_array($o['status'], ['cancelled', 'expired'], true)) return []; // cancelled before the invoice job ran: nothing to invoice
            $fy = self::fy();
            $n = Db::nextSeq('invoice:' . $fy);
            $number = Settings::get('invoice_prefix') . $fy . '/' . str_pad((string) $n, 5, '0', STR_PAD_LEFT);
            $split = Tax::split((int) $o['tax_paise'], $o['ship_state_code'], Settings::get('seller_state_code'));
            $id = Db::insert('invoices', ['order_id' => $orderId, 'number' => $number, 'totals' => json_encode(['taxable' => (int) $o['total_paise'] - (int) $o['tax_paise'], 'tax' => (int) $o['tax_paise']] + $split + ['total' => (int) $o['total_paise'],
                'seller' => Settings::get('seller_legal_name') ?: Settings::get('store_name'), 'gstin' => Settings::get('seller_gstin'), 'address' => Settings::get('seller_address'), 'state' => Settings::get('seller_state_code'), 'sac' => Settings::get('shipping_sac')], JSON_UNESCAPED_UNICODE)]);
            Orders::event($orderId, 'invoice', "Invoice $number issued");
            return Db::one('SELECT * FROM invoices WHERE id=?', [$id]);
        });
    }

    public static function creditNote(int $refundId): void
    {
        if (Db::val('SELECT 1 FROM credit_notes WHERE refund_id=?', [$refundId])) return;
        $r = Db::one('SELECT * FROM refunds WHERE id=?', [$refundId]);
        $fy = self::fy();
        $number = 'CN/' . $fy . '/' . str_pad((string) Db::nextSeq('credit:' . $fy), 5, '0', STR_PAD_LEFT);
        Db::insert('credit_notes', ['order_id' => $r['order_id'], 'refund_id' => $refundId, 'number' => $number, 'amount_paise' => $r['amount_paise']]);
        Orders::event((int) $r['order_id'], 'credit_note', "Credit note $number for " . Money::format((int) $r['amount_paise']));
    }

    /** Credit note without a gateway refund: a COD order that was invoiced but never paid for. One per $key. */
    public static function creditAmount(int $orderId, int $amount, string $reason, string $key): void
    {
        if ($amount <= 0 || !Db::val('SELECT 1 FROM invoices WHERE order_id=?', [$orderId]) || Db::val('SELECT 1 FROM credit_notes WHERE op_key=?', [$key])) return;
        $fy = self::fy(); $number = 'CN/' . $fy . '/' . str_pad((string) Db::nextSeq('credit:' . $fy), 5, '0', STR_PAD_LEFT);
        Db::insert('credit_notes', ['order_id' => $orderId, 'refund_id' => null, 'number' => $number, 'amount_paise' => $amount, 'reason' => mb_substr($reason, 0, 190), 'op_key' => $key]);
        Orders::event($orderId, 'credit_note', "Credit note $number for " . Money::format($amount));
    }

    public static function creditForCancelled(int $orderId, string $reason): void
    {
        $left = (int) Db::val('SELECT total_paise FROM orders WHERE id=?', [$orderId]) - (int) Db::val('SELECT COALESCE(SUM(amount_paise),0) FROM credit_notes WHERE order_id=?', [$orderId]);
        self::creditAmount($orderId, $left, $reason, 'cancel:' . $orderId);
    }

    /** Printable HTML invoice (browser "Save as PDF"). */
    public static function html(array $o, array $inv): string
    {
        $items = Orders::items((int) $o['id']);
        $t = json_decode($inv['totals'], true);
        // the seller details printed are the ones in force when the invoice was issued; older invoices fall back to Settings
        $seller = $t['seller'] ?? (Settings::get('seller_legal_name') ?: Storefront::NAME);
        $gstin = $t['gstin'] ?? Settings::get('seller_gstin');
        $t += ['address' => Settings::get('seller_address'), 'state' => Settings::get('seller_state_code'), 'sac' => ''];
        return View::render('invoice', compact('o', 'inv', 'items', 't', 'seller', 'gstin') + ['credits' => Db::all('SELECT * FROM credit_notes WHERE order_id=? ORDER BY id', [$o['id']])]);
    }
}
