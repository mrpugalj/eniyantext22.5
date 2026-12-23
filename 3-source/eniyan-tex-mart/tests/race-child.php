<?php
declare(strict_types=1);
/* One competitor in the reservation race: php tests/race-child.php <order_id> <variant_id> <start_at_unix_ms> */
require __DIR__ . '/../app/bootstrap.php';
[$_, $order, $vid, $start] = $argv;
while ((int) (microtime(true) * 1000) < (int) $start) usleep(200); // both processes start the same instant
try { App\Inventory::reserve((int) $order, [(int) $vid => 1], 15); echo "reserved"; }
catch (App\OutOfStock $e) { echo "out"; }
