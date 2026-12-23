<?php use App\Web\Pages as P; /** @var string $t @var array $errors */ ?>
<form method="post" action="account/reset" class="panel form-stack" style="max-width:480px">
  <?= P::csrf() ?><input type="hidden" name="t" value="<?= $e($t) ?>">
  <h1>Set a new password</h1>
  <?= P::field('password', 'New password (10+ characters)', '', $errors, 'autocomplete="new-password" required minlength="10"', 'password') ?>
  <button class="btn btn-primary">Save password</button>
</form>
