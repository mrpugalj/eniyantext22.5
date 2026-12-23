<?php use App\Web\Pages as P; /** @var array $o @var array $pay @var array $cfg @var bool $sim */ ?>
<h1>Pay for order #<?= (int) $o['number'] ?></h1>
<div class="panel pay-box">
  <p>Amount: <b class="big"><?= $money((int) $o['total_paise']) ?></b></p>
  <p class="muted">Your items are held until <?= $e(gmdate('H:i', strtotime($o['hold_expires_at'] . ' UTC') + 19800)) ?> IST.</p>
  <?php if ($sim): ?>
    <div class="notice">Staging: payments are simulated. No money moves.</div>
    <form method="post" action="pay/<?= $e($o['public_id']) ?>/simulate" class="row"><?= P::csrf() ?>
      <button class="btn btn-primary" name="outcome" value="success">Simulate successful payment</button>
      <button class="btn btn-outline" name="outcome" value="fail">Simulate failed payment</button>
      <label class="check small"><input type="checkbox" name="webhook_first" value="1" checked> Deliver the webhook before the browser callback</label>
    </form>
  <?php else: ?>
    <form method="post" action="pay/<?= $e($o['public_id']) ?>/verify" id="payForm"
      data-key="<?= $e($cfg['key']) ?>" data-order="<?= $e($pay['provider_order_id']) ?>" data-amount="<?= (int) $o['total_paise'] ?>"
      data-name="<?= $e($o['name']) ?>" data-email="<?= $e($o['email']) ?>" data-phone="<?= $e($o['phone']) ?>" data-number="<?= (int) $o['number'] ?>">
      <?= P::csrf() ?>
      <input type="hidden" name="razorpay_order_id"><input type="hidden" name="razorpay_payment_id"><input type="hidden" name="razorpay_signature">
      <button class="btn btn-primary btn-lg" type="button" id="payBtn">Pay <?= $money((int) $o['total_paise']) ?></button>
    </form>
    <noscript><p class="err">Payment needs JavaScript. Please enable it, or order on WhatsApp.</p></noscript>
  <?php endif; ?>
  <form method="post" action="order/<?= $e($o['public_id']) ?>/cancel" style="margin-top:18px"><?= P::csrf() ?><button class="link">Cancel this order</button></form>
</div>
