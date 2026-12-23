<?php /** Delivery choices and totals: used by the checkout page and its live update. @var array $q @var array $est @var ?array $service @var array $lines */ $q ??= []; $free = $est['services'][0]['price'] ?? null; ?>
<?php if (!empty($est['ok'])): ?>
  <?php if (count($est['services']) > 1): ?><fieldset class="pay-methods"><legend><b>Delivery</b></legend><?php foreach ($est['services'] as $s): ?>
    <label class="opt"><input type="radio" name="service" value="<?= $s['key'] ?>" form="co" data-service<?= $service && $service['key'] === $s['key'] ? ' checked' : '' ?>> <span><?= $e($s['label']) ?> · <b><?= $s['price'] ? $money($s['price']) : 'Free' ?></b><small><?= $e($s['eta']) ?></small></span></label><?php endforeach; ?></fieldset>
  <?php else: ?><p class="small"><b><?= $e($est['services'][0]['label']) ?></b><?= $est['services'][0]['courier'] ? ' by ' . $e($est['services'][0]['courier']) : '' ?>. <?= $e($est['services'][0]['eta']) ?></p><?php endif; ?>
  <?php foreach ($est['notes'] as $n): ?><p class="small muted"><?= $e($n) ?></p><?php endforeach; ?>
  <?php if (count($est['parcels']) > 1): ?><p class="small muted">Sent in <?= count($est['parcels']) ?> parcels. One delivery charge covers all of them.</p><?php endif; ?>
<?php elseif (!empty($est['message'])): ?><p class="notice err small"><?= $e($est['message']) ?></p>
<?php else: ?><p class="small muted">Fill in your address to see the delivery price.</p><?php endif; ?>
<dl>
  <?php if ($q['promo'] > 0): ?><dt>Regular price</dt><dd><?= $money($q['list']) ?></dd><dt>Offer</dt><dd>−<?= $money($q['promo']) ?></dd><?php endif; ?>
  <dt>Items</dt><dd><?= $money($q['subtotal']) ?></dd>
  <?php if ($q['discount']): ?><dt>Coupon <?= $e(implode(', ', array_column($q['coupons'], 'code'))) ?></dt><dd>−<?= $money($q['discount']) ?></dd><?php endif; ?>
  <?php if (!empty($service)): ?><dt>Delivery</dt><dd><?= $q['shipping'] ? $money($q['shipping']) : 'Free' ?></dd><?php endif; ?>
  <?php if ($q['cod_fee']): ?><dt>Cash on delivery fee</dt><dd><?= $money($q['cod_fee']) ?></dd><?php endif; ?>
  <dt class="total"><?= empty($service) ? 'Total before delivery' : 'Total' ?></dt><dd class="total"><?= $money($q['total']) ?></dd>
</dl>
<p class="muted small">Includes GST of <?= $money($q['tax']) ?> (<?= $q['tax_split']['igst'] ? 'IGST' : 'CGST ' . $money($q['tax_split']['cgst']) . ' + SGST ' . $money($q['tax_split']['sgst']) ?>).</p>
