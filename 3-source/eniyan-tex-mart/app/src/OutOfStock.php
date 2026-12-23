<?php
declare(strict_types=1);
namespace App;

/* Not enough free stock for a hold or sale. The message is safe to show to customers. */
final class OutOfStock extends \DomainException {}

