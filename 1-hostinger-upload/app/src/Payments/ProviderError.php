<?php
declare(strict_types=1);
namespace App\Payments;

/* A gateway call failed (network, 4xx, 5xx). Safe to retry when $code >= 500 or 0. */
final class ProviderError extends \RuntimeException {}
