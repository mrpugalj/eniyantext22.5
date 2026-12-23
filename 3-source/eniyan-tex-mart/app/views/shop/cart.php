<?php use App\Web\Pages as P; use App\View; /** @var array $lines @var array $q @var ?array $cart @var ?array $est @var ?int $need */ $svc = $est['services'][0] ?? null; ?>
<h1>Your bag</h1>
<?php if (!$lines): ?>
  <div class="panel"><p>Your online bag is empty.</p><p class="muted">Pieces marked "Price on enquiry" are ordered through WhatsApp — use the enquiry bag (the bag icon at the top) for those.</p>
  <p><a class="btn btn-primary" href="products.html">Browse the shop</a></p></div>
<?php else: ?>
<div class="flow-grid">
  <form method="post" action="cart/update" class="panel">
    <?= P::csrf() ?>
    <table class="lines"><thead><tr><th>Item</th><th>Price</th><th>Qty</th><th>Total</th><th><span class="sr">Remove</span></th></tr></thead><tbody>
    <?php foreach ($lines as $l): ?>
      <tr<?= $l['issue'] ? ' class="issue"' : '' ?>>
        <td class="it"><?= View::pic((string) $l['img'], '', '64px') ?><span><a href="product/<?= $e($l['slug']) ?>"><?= $e($l['name']) ?></a><small><?= $e($l['code']) ?><?= $l['variant'] ? ' · ' . $e($l['variant']) : '' ?></small>
          <?php if ($l['issue']): ?><small class="err"><?= $e($l['issue']) ?></small><?php endif; ?></span></td>
        <td data-l="Price"><?= $money($l['unit_paise']) ?><?php if ($l['promo_label']): ?><small class="offer"><?= $e($l['promo_label']) ?></small><?php endif; ?><?php if ($l['free'] && !$l['issue']): ?><small>Free delivery item</small><?php endif; ?></td>
 <td data-l="Quantity"><label class="sr" for="q<?= $l['variant_id'] ?>">Quantity</label><input class="field qty" id="q<?= $l['variant_id'] ?>" type="number" min="0" max="20" name="qty[<?= $l['variant_id'] ?>]" value="<?= $l['qty'] ?>"></td>
        <td data-l="Total"><?= $money($l['unit_paise'] * $l['qty']) ?></td>
        <td><button class="link" name="remove" value="<?= $l['variant_id'] ?>">Remove</button></td>
      </tr>
    <?php endforeach; ?>
    </tbody></table>
    <div class="row wrap"><button class="btn btn-outline btn-sm" type="submit">Update bag</button>
      <label class="pinline">Delivery PIN <input class="field" name="pin" inputmode="numeric" maxlength="6" pattern="[1-9][0-9]{5}" value="<?= $e($cart['pin'] ?? '') ?>" placeholder="6 digits"></label><button class="btn btn-outline btn-sm" type="submit">Check delivery</button></div>
  </form>
  <aside class="panel summary">
    <h2>Summary</h2>
    <dl><dt>Items</dt><dd><?= $money($q['subtotal']) ?></dd>
    <?php if ($q['discount']): ?><dt>Discount (<?= $e(implode(', ', array_column($q['coupons'], 'code'))) ?>)</dt><dd>−<?= $money($q['discount']) ?></dd><?php endif; ?>
    <?php if ($svc): ?><dt>Delivery to <?= $e($cart['pin']) ?></dt><dd><?= $svc['price'] ? $money($svc['price']) : 'Free' ?></dd><?php endif; ?>
    <dt class="total"><?= $svc ? 'Total' : 'Total before delivery' ?></dt><dd class="total"><?= $money($q['total']) ?></dd></dl>
    <?php if ($est && !$est['ok']): ?><p class="notice err small"><?= $e($est['message']) ?></p><?php endif; ?>
    <?php foreach ($est['notes'] ?? [] as $n): ?><p class="small muted"><?= $e($n) ?></p><?php endforeach; ?>
    <?php if ($need): ?><p class="notice small">Add <?= $money($need) ?> more for free standard delivery.</p><?php endif; ?>
    <p class="muted small">Prices include GST (<?= $money($q['tax']) ?>). <?= $svc ? 'You confirm the final delivery price at checkout.' : 'Enter your PIN code to see the delivery price.' ?></p>
    <form method="post" action="cart/coupon" class="coupon"><?= P::csrf() ?>
      <?php if ($cart['coupon_code'] ?? null): ?><p>Coupon <b><?= $e($cart['coupon_code']) ?></b> <button class="link" name="remove" value="1">Remove</button></p>
      <?php else: ?><label for="cc">Coupon code</label><div class="row"><input class="field" id="cc" name="code" maxlength="40" autocomplete="off"><button class="btn btn-outline btn-sm">Apply</button></div><?php endif; ?>
    </form>
    <a class="btn btn-primary btn-lg btn-block" href="checkout">Checkout securely</a>
    <p class="muted small"><?= App\Env::paymentsMode() !== 'off' ? 'Pay by UPI, card or netbanking through Razorpay.' : '' ?><?= App\Settings::bool('cod_enabled') ? ' Cash on delivery where available.' : '' ?></p>
  </aside>
</div>
<?php endif; ?>
