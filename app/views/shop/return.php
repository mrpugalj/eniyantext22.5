<?php use App\Returns; use App\Web\Pages as P; /** @var array $o @var array $el @var array $errors @var array $swap */ ?>
<h1>Return items from order #<?= (int) $o['number'] ?></h1>
<?php if (!$el['ok']): ?><div class="panel"><p><?= $e($el['why']) ?></p><p><a href="order/<?= $e($o['public_id']) ?>">Back to the order</a></p></div><?php else: ?>
<?php foreach ($errors as $m): ?><div class="notice err" role="alert"><?= $e($m) ?></div><?php endforeach; ?>
<form method="post" action="order/<?= $e($o['public_id']) ?>/return" enctype="multipart/form-data" class="panel form-stack">
  <?= P::csrf() ?>
  <p class="muted">Return window ends <?= $e($el['until']) ?>. Items must be unused with tags.</p>
  <table class="lines"><thead><tr><th>Item</th><th>Can return</th><th>Return</th></tr></thead><tbody>
  <?php foreach ($el['items'] as $i): ?><tr><td><?= $e($i['name']) ?></td><td><?= (int) $i['returnable'] ?></td>
    <td><label class="sr" for="rq<?= (int) $i['id'] ?>">Quantity to return</label><input class="field qty" type="number" min="0" max="<?= (int) $i['returnable'] ?>" id="rq<?= (int) $i['id'] ?>" name="qty[<?= (int) $i['id'] ?>]" value="0"></td></tr><?php endforeach; ?>
  </tbody></table>
  <?php if (count($swap) > 0): ?><div class="fld"><label for="wants">What would you like?</label><select class="field" id="wants" name="wants"><option value="refund">My money back</option><option value="exchange">A different size or colour of the same design</option></select></div>
  <div class="fld"><label for="xv">If exchanging: send me</label><select class="field" id="xv" name="exchange_variant"><option value="0">Choose…</option><?php foreach ($swap as $v): ?><option value="<?= (int) $v['id'] ?>"><?= $e($v['name'] . ' — ' . (App\Cart::variantLabel($v) ?: 'same piece')) ?></option><?php endforeach; ?></select></div><?php endif; ?>
  <div class="fld"><label for="reason">Reason</label><select class="field" id="reason" name="reason" required><option value="">Choose…</option>
    <?php foreach (Returns::REASONS as $k => $v): ?><option value="<?= $k ?>"><?= $e($v) ?></option><?php endforeach; ?></select></div>
  <?= P::field('note', 'Tell us more (optional)', '', $errors, 'rows="3" maxlength="1000"', 'textarea') ?>
  <div class="fld"><label for="ev">Photos (needed for damaged or wrong items; JPG/PNG/WebP, up to 4, 5 MB each)</label><input id="ev" type="file" name="evidence[]" accept="image/jpeg,image/png,image/webp" multiple></div>
  <button class="btn btn-primary" type="submit">Request return</button>
</form>
<?php endif; ?>
