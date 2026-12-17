<?php
declare(strict_types=1);

namespace NeoShield\Core;

final class Http
{
    public static array $query = [];
    public static array $body = [];
    public static array $params = [];
    public static ?array $user = null;
    public static ?string $ip = null;

    public static function json(mixed $data, int $status = 200): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public static function error(string $message, int $status = 400, array $extra = []): void
    {
        self::json(['error' => $message] + $extra, $status);
    }

    public static function text(string $content, string $contentType = 'text/plain; charset=utf-8', ?string $filename = null): void
    {
        header('Content-Type: ' . $contentType);
        if ($filename !== null) {
            header('Content-Disposition: attachment; filename="' . $filename . '"');
        }
        echo $content;
    }

    public static function bearer(): ?string
    {
        $header = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
        if (preg_match('/^Bearer\s+(.+)$/i', trim($header), $m)) {
            return $m[1];
        }
        return null;
    }

    public static function input(string $key, mixed $default = null): mixed
    {
        return self::$body[$key] ?? self::$query[$key] ?? $default;
    }

    public static function intInput(string $key, int $default = 0): int
    {
        $value = self::input($key);
        return is_numeric($value) ? (int) $value : $default;
    }
}
