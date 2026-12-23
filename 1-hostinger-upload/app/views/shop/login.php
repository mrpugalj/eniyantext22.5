<?php use App\Web\Pages as P; /** @var array $errors @var array $f */ $reg = !empty($register); ?>
<div class="flow-grid">
  <form method="post" action="account/login" class="panel form-stack">
    <?= P::csrf() ?><h1>Sign in</h1>
    <?= !$reg ? P::field('email', 'Email', $f['email'] ?? '', $errors, 'autocomplete="email" required', 'email') : P::field('email', 'Email', '', [], 'autocomplete="email" required', 'email') ?>
    <?= P::field('password', 'Password', '', [], 'autocomplete="current-password" required', 'password') ?>
    <button class="btn btn-primary">Sign in</button>
    <p class="muted small">Ordered as a guest? Use the link in your order email, or create an account with the same email and confirm it to see all your orders.</p>
  </form>
  <form method="post" action="account/register" class="panel form-stack">
    <?= P::csrf() ?><h2>Create an account</h2>
    <?= P::field('name', 'Name', $reg ? ($f['name'] ?? '') : '', $reg ? $errors : [], 'autocomplete="name" required') ?>
    <?= P::field('email', 'Email', $reg ? ($f['email'] ?? '') : '', $reg ? $errors : [], 'autocomplete="email" required', 'email') ?>
    <?= P::field('phone', 'Mobile (optional)', $reg ? ($f['phone'] ?? '') : '', [], 'autocomplete="tel"', 'tel') ?>
    <?= P::field('password', 'Password (10+ characters)', '', $reg ? $errors : [], 'autocomplete="new-password" required minlength="10"', 'password') ?>
    <label class="check"><input type="checkbox" name="marketing" value="1"> Send me new arrivals and offers</label>
    <button class="btn btn-outline">Create account</button>
  </form>
  <form method="post" action="account/forgot" class="panel form-stack">
    <?= P::csrf() ?><h2>Forgot password</h2>
    <?= P::field('email', 'Email', '', [], 'autocomplete="email" required', 'email') ?>
    <button class="btn btn-outline btn-sm">Send reset link</button>
  </form>
</div>
