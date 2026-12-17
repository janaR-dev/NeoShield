<?php
declare(strict_types=1);

namespace NeoShield\Core;

final class Config
{
    private static array $values = [];

    public static function load(string $root): void
    {
        self::$values = [
            'db_path' => getenv('NEOSHIELD_DB') ?: $root . '/database/neoshield.sqlite3',
            'ai_url' => getenv('NEOSHIELD_AI_URL') ?: 'http://127.0.0.1:8001',
            'ai_token' => getenv('NEOSHIELD_AI_TOKEN') ?: 'neoshield-internal-dev-token',
            'token_ttl_hours' => (int) (getenv('NEOSHIELD_TOKEN_TTL') ?: 12),
            'app_env' => getenv('NEOSHIELD_ENV') ?: 'development',
            'cors_origin' => getenv('NEOSHIELD_CORS_ORIGIN') ?: '*',
        ];
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        return self::$values[$key] ?? $default;
    }
}
