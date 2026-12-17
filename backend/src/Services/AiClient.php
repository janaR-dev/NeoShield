<?php
declare(strict_types=1);

namespace NeoShield\Services;

use NeoShield\Core\Config;

/**
 * Client for the Python AI service. The backend stays fully functional when the
 * AI service is down: every caller must handle a null answer.
 */
final class AiClient
{
    public static function isEnabled(): bool
    {
        return (string) Config::get('ai_url') !== '';
    }

    public static function call(string $path, array $payload, string $method = 'POST'): ?array
    {
        if (!self::isEnabled() || !function_exists('curl_init')) {
            return null;
        }
        $url = rtrim((string) Config::get('ai_url'), '/') . $path;
        $ch = curl_init($url);
        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_TIMEOUT => 5,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'X-Internal-Token: ' . (string) Config::get('ai_token'),
                'Accept: application/json',
            ],
        ];
        if ($method === 'GET') {
            $options[CURLOPT_HTTPGET] = true;
        } else {
            $options[CURLOPT_POST] = true;
            $options[CURLOPT_POSTFIELDS] = json_encode($payload, JSON_UNESCAPED_SLASHES);
        }
        curl_setopt_array($ch, $options);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);
        if ($body === false || $status < 200 || $status >= 300) {
            return null;
        }
        $decoded = json_decode((string) $body, true);
        return is_array($decoded) ? $decoded : null;
    }

    public static function health(): array
    {
        $response = self::call('/health', [], 'GET');
        return [
            'available' => $response !== null,
            'detail' => $response,
        ];
    }
}
