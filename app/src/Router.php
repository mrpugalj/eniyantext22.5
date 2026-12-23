<?php
declare(strict_types=1);
namespace App;

/* Minimal router: "/product/{slug}" patterns, one handler per method+path. */
final class Router
{
    private array $routes = [];

    public function get(string $p, callable $h): void { $this->add('GET', $p, $h); }
    public function post(string $p, callable $h): void { $this->add('POST', $p, $h); }

    public function add(string $method, string $pattern, callable $h): void
    {
        $parts = preg_split('#(\{\w+\})#', $pattern, -1, PREG_SPLIT_DELIM_CAPTURE);
        $re = '#^' . implode('', array_map(fn ($p) => preg_match('#^\{(\w+)\}$#', $p, $m) ? '(?P<' . $m[1] . '>[A-Za-z0-9._-]+)' : preg_quote($p, '#'), $parts)) . '$#';
        $this->routes[] = [$method, $re, $h, str_contains($pattern, '{')];
    }

    public function dispatch(Request $r): Response
    {
        $allowed = false;
        // fixed paths win over patterns ("/admin/products/import" before "/admin/products/{id}")
        $ordered = array_merge(array_filter($this->routes, fn ($x) => !$x[3]), array_filter($this->routes, fn ($x) => $x[3]));
        foreach ($ordered as [$m, $re, $h]) {
            if (!preg_match($re, $r->path, $mm)) continue;
            if ($m !== $r->method && !($m === 'GET' && $r->method === 'HEAD')) { $allowed = true; continue; }
            $params = array_filter($mm, 'is_string', ARRAY_FILTER_USE_KEY);
            $res = $h($r, $params);
            return $res instanceof Response ? $res : Response::html((string) $res);
        }
        throw $allowed ? new HttpException(405, 'Method not allowed') : HttpException::notFound();
    }
}
