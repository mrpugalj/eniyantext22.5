<?php use App\Web\Pages as P; use App\View; /** @var array $lines @var array $x @var array $f @var array $errors @var string $key @var array $book @var string $summary */ ?>
<h1>Checkout</h1>
<?php $top = array_filter([$errors['cart'] ?? '', $errors['coupon'] ?? '', $errors['method'] ?? '', $errors['quote'] ?? '']); $fields = array_diff_key($errors, array_flip(['cart', 'coupon', 'method', 'quote'])); ?>
<?php if ($top || ($fields && !empty($f['_posted']))): ?><div class="notice err" role="alert" tabindex="-1" id="errSummary"><?= $e(implode(' ', $top) ?: 'Please fix the highlighted fields.') ?> <?= !empty($errors['cart']) || !empty($errors['coupon']) ? '<a href="cart">Review your bag</a>' : '' ?></div><?php endif; ?>
<div class="flow-grid">
<form method="post" action="checkout" class="panel form-stack" novalidate data-checkout id="co">
  <?= P::csrf() ?><input type="hidden" name="idempotency_key" value="<?= $e($key) ?>"><input type="hidden" name="quote" value="<?= $e($x['token'] ?? '') ?>">
  <?php if ($book): ?><div class="fld"><label for="f-book">Use a saved address</label><select class="field" id="f-book" data-book><option value="">Choose…</option><?php foreach ($book as $b): ?><option value="<?= $e(json_encode(['name' => $b['name'], 'phone' => $b['phone'], 'line1' => $b['line1'], 'line2' => $b['line2'], 'city' => $b['city'], 'pin' => $b['pin'], 'state' => $b['state_code']], JSON_UNESCAPED_UNICODE)) ?>"><?= $e($b['label'] . ' — ' . $b['line1'] . ', ' . $b['pin']) ?></option><?php endforeach; ?></select></div><?php endif; ?>
  <h2>Contact</h2>
  <?= P::field('name', 'Full name', $f['name'] ?? '', $errors, 'autocomplete="name" required maxlength="120"') ?>
  <?= P::field('email', 'Email (for your receipt)', $f['email'] ?? '', $errors, 'autocomplete="email" required', 'email') ?>
  <?= P::field('phone', 'Mobile number', $f['phone'] ?? '', $errors, 'autocomplete="tel" inputmode="tel" required', 'tel') ?>
  <h2>Delivery address</h2>
  <?= P::field('line1', 'House number and street', $f['line1'] ?? '', $errors, 'autocomplete="address-line1" required') ?>
  <?= P::field('line2', 'Area / landmark (optional)', $f['line2'] ?? '', $errors, 'autocomplete="address-line2"') ?>
  <div class="two">
    <?= P::field('city', 'Town / city', $f['city'] ?? '', $errors, 'autocomplete="address-level2" required') ?>
    <?= P::field('pin', 'PIN code', $f['pin'] ?? '', $errors, 'autocomplete="postal-code" inputmode="numeric" maxlength="6" required') ?>
  </div>
  <div class="fld<?= isset($errors['state']) ? ' bad' : '' ?>"><label for="f-state">State</label><select class="field" id="f-state" name="state" autocomplete="address-level1">
    <?php foreach ($states as $code => $name): ?><option value="<?= $code ?>"<?= ($f['state'] ?? '') === (string) $code ? ' selected' : '' ?>><?= $e($name) ?></option><?php endforeach; ?></select>
    <?php if (isset($errors['state'])): ?><small class="err"><?= $e($errors['state']) ?></small><?php endif; ?></div>
  <?= P::field('notes', 'Delivery note (optional)', $f['notes'] ?? '', $errors, 'maxlength="500" rows="2"', 'textarea') ?>
  <h2>Payment</h2>
  <fieldset class="pay-methods">
    <legend class="sr">Payment method</legend>
    <label class="opt"><input type="radio" name="method" value="prepaid"<?= ($f['method'] ?? 'prepaid') !== 'cod' ? ' checked' : '' ?><?= $payOn ? '' : ' disabled' ?>> UPI, card or netbanking (Razorpay)<?= $payOn ? '' : ' — not switched on yet' ?></label>
    <?php if ($codEnabled): ?><label class="opt"><input type="radio" name="method" value="cod"<?= ($f['method'] ?? '') === 'cod' ? ' checked' : '' ?>> Cash on delivery (a fee of <?= $money(App\Settings::int('cod_fee_paise')) ?> is added)</label><?php endif; ?>
  </fieldset>
  <label class="check<?= isset($errors['terms']) ? ' bad' : '' ?>"><input type="checkbox" name="terms" value="1"<?= ($f['terms'] ?? '') === '1' ? ' checked' : '' ?>> <span>I accept the <a href="policies/terms" target="_blank">terms</a>, <a href="policies/shipping" target="_blank">shipping</a> and <a href="policies/returns" target="_blank">returns</a> policy.</span></label>
  <?php if (isset($errors['terms'])): ?><small class="err"><?= $e($errors['terms']) ?></small><?php endif; ?>
  <label class="check"><input type="checkbox" name="marketing" value="1"<?= ($f['marketing'] ?? '') === '1' ? ' checked' : '' ?>> Send me new arrivals and offers (optional)</label>
  <?php if (App\CustomerAuth::id()): ?><label class="check"><input type="checkbox" name="save_address" value="1"> Save this address in my account</label><?php endif; ?>
  <div data-summary-m class="only-phone"><?= $summary ?></div>
  <button class="btn btn-primary btn-lg btn-block" type="submit" data-place><?= $x['ok'] ? 'Place order · ' . $money($x['q']['total']) : 'See delivery price and total' ?></button>
  <p class="muted small">The total you confirm here is the total you pay. Your items are held for <?= App\Settings::int('hold_minutes') ?> minutes while you pay online. We never see your card or UPI details.</p>
</form>
<aside class="panel summary">
  <h2>Order summary</h2>
  <ul class="mini"><?php foreach ($lines as $l): ?><li><?= View::pic((string) $l['img'], '', '48px') ?><span><?= $e($l['name']) ?><?= $l['variant'] ? ' (' . $e($l['variant']) . ')' : '' ?> × <?= $l['qty'] ?><?= $l['issue'] ? ' <b class="err">' . $e($l['issue']) . '</b>' : '' ?></span><b><?= $money($l['unit_paise'] * $l['qty']) ?></b></li><?php endforeach; ?></ul>
  <div data-summary aria-live="polite"><?= $summary ?></div>
</aside>
</div>
