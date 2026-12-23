<?php
declare(strict_types=1);
namespace App;

/* Immutable view of the current HTTP request. */
final class Request
{
    public readonly string $id;

    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $query,
        public readonly array $post,
        public readonly array $headers,
        public readonly string $ip,
        public readonly string $rawBody,
        public readonly array $files = [],
        public readonly array $cookies = [],
    ) {
        $this->id = bin2hex(random_bytes(8));
    }

    public static function fromGlobals(): self
    {
        $headers = [];
        foreach ($_SERVER as $k => $v) {
            if (str_starts_with($k, 'HTTP_')) $headers[strtolower(str_replace('_', '-', substr($k, 5)))] = (string) $v;
        }
        if (isset($_SERVER['CONTENT_TYPE'])) $headers['content-type'] = (string) $_SERVER['CONTENT_TYPE'];
        $path = '/' . ltrim((string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH), '/');
        $raw = (string) file_get_contents('php://input');
        $post = $_POST;
        if ($post === [] && str_contains($headers['content-type'] ?? '', 'application/json')) $post = json_decode($raw, true) ?: [];
        return new self(strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')), rawurldecode($path), $_GET, $post, $headers,
            (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'), $raw, $_FILES, $_COOKIE);
    }

    public function q(string $k, string $d = ''): string { $v = $this->query[$k] ?? $d; return is_string($v) ? trim($v) : $d; }
    public function p(string $k, string $d = ''): string { $v = $this->post[$k] ?? $d; return is_scalar($v) ? trim((string) $v) : $d; }
    public function arr(string $k): array { $v = $this->post[$k] ?? []; return is_array($v) ? $v : []; }
    public function int(string $k, int $d = 0): int { $v = $this->post[$k] ?? $this->query[$k] ?? null; return is_numeric($v) ? (int) $v : $d; }
    public function header(string $k): string { return $this->headers[strtolower($k)] ?? ''; }
    public function isPost(): bool { return $this->method === 'POST'; }
    public function wantsJson(): bool { return str_contains($this->header('accept'), 'application/json') || str_starts_with($this->path, '/api/'); }
}
