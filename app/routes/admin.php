<?php
declare(strict_types=1);
/* Admin console (Layer 8). Every handler checks sign-in, MFA and the role permission on the server. */

foreach (['auth', 'overview', 'orders', 'finance', 'fulfilment', 'catalog', 'people', 'marketing', 'content', 'reports', 'system'] as $f) require __DIR__ . "/admin/$f.php";
