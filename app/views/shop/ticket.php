<?php use App\Web\Pages as P; /** @var array $e2 @var array $msgs */ $t = $vars['e']; ?>
<h1><?= $e($t['subject'] ?: 'Your question') ?></h1><p class="muted">Reference <?= $e($t['public_id']) ?> · <?= $e(str_replace('_', ' ', $t['status'])) ?></p>
<div class="panel"><?php foreach ($msgs as $m): ?><div class="msg <?= $m['direction'] ?>"><small><?= $m['direction'] === 'in' ? 'You' : $e(App\Storefront::NAME) ?> · <?= gmdate('j M, H:i', strtotime($m['created_at'] . ' UTC') + 19800) ?></small><p><?= nl2br($e($m['body'])) ?></p></div><?php endforeach; ?>
<form method="post" action="account/ticket" class="form-stack"><?= P::csrf() ?><input type="hidden" name="ticket" value="<?= $e($t['public_id']) ?>"><?= P::field('message', 'Add a message', '', [], 'rows="3" maxlength="4000" required', 'textarea') ?><button class="btn btn-outline btn-sm">Send</button></form></div>
<p><a href="account#help">Back to my account</a></p>
