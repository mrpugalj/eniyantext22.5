<?php
declare(strict_types=1);
namespace App;

final class Response
{
    public function __construct(public int $status = 200, public string $body = '', public array $headers = []) {}

    public static function html(string $body, int $status = 200, array $h = []): self
    {
        return new self($status, $body, $h + ['Content-Type' => 'text/html; charset=utf-8']);
    }

    public static function json(mixed $data, int $status = 200): self
    {
        return new self($status, (string) json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), ['Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'no-store']);
    }

    public static function redirect(string $to, int $status = 303): self { return new self($status, '', ['Location' => $to]); }

    public static function text(string $body, string $type = 'text/plain; charset=utf-8', int $status = 200, array $h = []): self
    {
        return new self($status, $body, $h + ['Content-Type' => $type]);
    }

    public function send(): void
    {
        http_response_code($this->status);
        foreach (Security::headers() + $this->headers as $k => $v) header("$k: $v");
        echo $this->body;
    }
}
