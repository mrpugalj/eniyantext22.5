<?php
declare(strict_types=1);
namespace App;

/* Thrown to stop a request with a status (404, 403, 422 …) or a redirect. */
final class HttpException extends \RuntimeException
{
    public function __construct(public readonly int $status, string $message = '', public readonly ?string $location = null, public readonly array $errors = [])
    {
        parent::__construct($message ?: (string) $status);
    }

    public static function redirect(string $to, int $status = 303): self { return new self($status, 'redirect', $to); }
    public static function notFound(string $m = 'Not found'): self { return new self(404, $m); }
    public static function forbidden(string $m = 'Not allowed'): self { return new self(403, $m); }
    public static function invalid(array $errors, string $m = 'Please check the form'): self { return new self(422, $m, null, $errors); }
}
