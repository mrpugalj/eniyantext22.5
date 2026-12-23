<?php use App\Orders; use App\Returns; use App\Web\Pages as P; /** @var array $o @var array $items @var array $events @var array $ships @var array $refunds @var bool $confirming @var array $reviews @var ?array $orderReview @var array $tracking @var ?array $invoice @var array $returns @var array $el */ ?>
<h1>Order #<?= (int) $o['number'] ?></h1>
<p class="status-pill s-<?= $e($o['status']) ?>"><?= $e(Orders::LABELS[$o['status']] ?? $o['status']) ?></p>
<?php if ($confirming): ?><div class="notice" data-poll="order/<?= $e($o['public_id']) ?>/status" role="status">Your payment is being confirmed with the bank. Please do not pay again. This page updates by itself.</div><?php endif; ?>
<?php if ($o['cod_check'] === 'to_verify' && $o['status'] === 'confirmed'): ?><div class="notice">We will call you to confirm this cash-on-delivery order before we send it.</div><?php endif; ?>
<?php if ($o['hold_reason'] === 'out_of_stock'): ?><div class="notice err">Your payment arrived after the items were released and the stock is gone. We will contact you with a refund or a new date.</div><?php endif; ?>
<div class="flow-grid">
<div class="panel">
  <table class="lines"><thead><tr><th>Item</th><th>Qty</th><th>Total</th></tr></thead><tbody>
  <?php foreach ($items as $i): $s = json_decode($i['snapshot'], true); ?>
    <tr><td><?= $e($i['name']) ?><small><?= $e($s['code'] ?? $i['sku']) ?><?= !empty($s['variant']) ? ' · ' . $e($s['variant']) : '' ?><?= $i['cancelled_qty'] ? ' · ' . (int) $i['cancelled_qty'] . ' cancelled' : '' ?><?= $i['returned_qty'] ? ' · ' . (int) $i['returned_qty'] . ' returned' : '' ?></small></td><td><?= (int) $i['qty'] ?></td><td><?= $money((int) $i['line_total_paise']) ?></td></tr>
  <?php endforeach; ?></tbody></table>
  <dl><dt>Items</dt><dd><?= $money((int) $o['subtotal_paise']) ?></dd>
  <?php if ($o['discount_paise']): ?><dt>Discount</dt><dd>−<?= $money((int) $o['discount_paise']) ?></dd><?php endif; ?>
  <dt>Delivery</dt><dd><?= $o['shipping_paise'] ? $money((int) $o['shipping_paise']) : 'Free' ?></dd>
  <?php if ($o['cod_fee_paise']): ?><dt>COD fee</dt><dd><?= $money((int) $o['cod_fee_paise']) ?></dd><?php endif; ?>
  <dt class="total">Total</dt><dd class="total"><?= $money((int) $o['total_paise']) ?></dd>
  <?php if ($o['refunded_paise']): ?><dt>Refunded</dt><dd>−<?= $money((int) $o['refunded_paise']) ?></dd><?php endif; ?></dl>
  <p class="row">
    <?php if ($o['status'] === 'pending_payment'): ?><a class="btn btn-primary" href="pay/<?= $e($o['public_id']) ?>">Complete payment</a><?php endif; ?>
    <?php if ($invoice): ?><a class="btn btn-outline" href="order/<?= $e($o['public_id']) ?>/invoice">Invoice <?= $e($invoice['number']) ?></a><?php endif; ?>
    <?php if ($el['ok']): ?><a class="btn btn-outline" href="order/<?= $e($o['public_id']) ?>/return">Return items (until <?= $e($el['until']) ?>)</a><?php endif; ?>
  </p>
  <?php if ($refunds): ?><h2>Refunds</h2><ul><?php foreach ($refunds as $rf): ?><li><?= $money((int) $rf['amount_paise']) ?> — <?= ['pending' => 'on its way', 'processed' => 'done', 'failed' => 'did not go through; we are working on it'][$rf['status']] ?></li><?php endforeach; ?></ul><?php endif; ?>
  <?php if (in_array($o['status'], ['delivered', 'closed', 'expired', 'cancelled'], true) && $o['kind'] === 'sale'): ?><form method="post" action="order/<?= $e($o['public_id']) ?>/again"><?= P::csrf() ?><button class="btn btn-outline btn-sm">Buy again at today’s price</button></form><?php endif; ?>
  <?php if (in_array($o['status'], ['pending_payment', 'confirmed'], true)): ?>
    <form method="post" action="order/<?= $e($o['public_id']) ?>/cancel"><?= P::csrf() ?><button class="link">Cancel order</button></form>
  <?php endif; ?>
</div>
<aside class="panel">
  <h2>Delivery</h2>
  <p><?= $e($o['name']) ?><br><?= $e($o['ship_line1']) ?><?= $o['ship_line2'] ? '<br>' . $e($o['ship_line2']) : '' ?><br><?= $e($o['ship_city']) ?>, <?= $e($o['ship_state']) ?> <?= $e($o['ship_pin']) ?></p>
  <?php foreach ($ships as $sh): if (!$sh['awb']) continue; ?>
    <p><?= count($ships) > 1 ? 'Parcel ' . (int) $sh['parcel_no'] . ': ' : '' ?><b><?= $e($sh['courier']) ?></b> · AWB <?= $e($sh['awb']) ?> · <?= $e(ucfirst(str_replace('_', ' ', $sh['status']))) ?></p>
  <?php endforeach; ?>
  <?php if ($tracking): ?><ol class="track"><?php foreach ($tracking as $t): ?><li><b><?= $e($t['status'] === 'unknown' ? $t['note'] : ucwords(str_replace('_', ' ', $t['status']))) ?></b> <small><?= count($ships) > 1 ? 'Parcel ' . (int) $t['parcel_no'] . ' · ' : '' ?><?= $e($t['location']) ?> · <?= $e(gmdate('j M, H:i', strtotime($t['at'] . ' UTC') + 19800)) ?> IST</small></li><?php endforeach; ?></ol>
  <?php elseif (in_array($o['status'], ['paid', 'confirmed', 'packing'], true)): ?><p class="muted">We are packing your order. Tracking appears here once the courier collects it.</p><?php endif; ?>
  <?php if ($returns): ?><h2>Returns</h2><ul><?php foreach ($returns as $r): ?><li><?= $e($r['public_id']) ?> — <?= $e(ucwords(str_replace('_', ' ', $r['status']))) ?></li><?php endforeach; ?></ul><?php endif; ?>
  <h2>Timeline</h2>
  <ol class="track"><?php foreach (array_reverse($events) as $ev): if (!$ev['to_status'] && !in_array($ev['kind'], ['return_requested', 'refunded', 'awb', 'items_cancelled'], true)) continue; ?>
    <li><?= $e($ev['to_status'] ? (Orders::LABELS[$ev['to_status']] ?? $ev['to_status']) : ucwords(str_replace('_', ' ', $ev['kind']))) ?> <small><?= $e(gmdate('j M, H:i', strtotime($ev['created_at'] . ' UTC') + 19800)) ?></small></li>
  <?php endforeach; ?></ol>
</aside>
</div>
<?php if ($reviews): ?><section class="panel" id="reviews" style="margin-top:18px"><h2>Review your purchase</h2>
  <?php $form = function (?array $i, ?array $r, string $label) use ($o, $e) { ?><form method="post" action="order/<?= $e($o['public_id']) ?>/review" class="rvform"><?= P::csrf() ?><input type="hidden" name="item" value="<?= (int) ($i['id'] ?? 0) ?>">
    <b><?= $e($label) ?></b><?php if ($r): ?> <small><?= ['pending' => 'Being checked', 'approved' => 'Published', 'rejected' => 'Not published: '][$r['s']] . ($r['s'] === 'rejected' ? $e($r['why']) : '') ?></small><?php endif; ?>
    <div class="row wrap"><label>Stars <select class="field" name="rating" required><option value="">–</option><?php for ($n = 5; $n >= 1; $n--): ?><option<?= (int) ($r['rating'] ?? 0) === $n ? ' selected' : '' ?>><?= $n ?></option><?php endfor; ?></select></label>
    <label>Name shown <input class="field" name="name" maxlength="60" value="<?= $e(explode(' ', $o['name'])[0]) ?>"></label><label class="grow">Your review <textarea class="field" name="body" rows="2" maxlength="2000"><?= $e($r['body'] ?? '') ?></textarea></label><button class="btn btn-outline btn-sm"><?= $r ? 'Update' : 'Send' ?></button></div></form><?php };
  foreach ($reviews as $i) $form($i, $i['review_id'] ? ['s' => $i['review_status'], 'why' => $i['moderation_reason'], 'rating' => $i['rating'], 'body' => $i['body']] : null, $i['name']);
  $form(null, $orderReview ? ['s' => $orderReview['status'], 'why' => $orderReview['moderation_reason'], 'rating' => $orderReview['rating'], 'body' => $orderReview['body']] : null, 'The order as a whole (packing, delivery, service)'); ?></section><?php endif; ?>
<section class="panel" style="margin-top:18px"><h2>Need help with this order?</h2><form method="post" action="order/<?= $e($o['public_id']) ?>/help" class="form-stack"><?= P::csrf() ?><label for="hm">Your message</label><textarea class="field" id="hm" name="message" rows="3" maxlength="2000" required></textarea><button class="btn btn-outline btn-sm">Send to support</button></form></section>
