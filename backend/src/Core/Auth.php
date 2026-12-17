<?php
declare(strict_types=1);

namespace NeoShield\Core;

final class Auth
{
    public const MAX_FAILED = 5;
    public const LOCK_MINUTES = 15;

    public static function login(string $email, string $password, string $userAgent): array
    {
        $user = Database::one('SELECT * FROM users WHERE lower(email) = lower(?)', [$email]);
        if ($user === null) {
            self::recordLogin(null, $email, false);
            return ['ok' => false, 'status' => 401, 'message' => 'Email or password is not correct.'];
        }
        if ((int) $user['is_active'] !== 1) {
            self::recordLogin((int) $user['id'], $email, false);
            return ['ok' => false, 'status' => 403, 'message' => 'This account is deactivated. Contact an administrator.'];
        }
        if ($user['locked_until'] !== null && strtotime($user['locked_until']) > time()) {
            return ['ok' => false, 'status' => 423, 'message' => 'Too many failed attempts. The account is locked until ' . $user['locked_until'] . ' UTC.'];
        }
        if (!password_verify($password, $user['password_hash'])) {
            $attempts = (int) $user['failed_attempts'] + 1;
            $lock = $attempts >= self::MAX_FAILED ? gmdate('Y-m-d H:i:s', time() + self::LOCK_MINUTES * 60) : null;
            Database::query('UPDATE users SET failed_attempts = ?, locked_until = ? WHERE id = ?', [$attempts, $lock, (int) $user['id']]);
            self::recordLogin((int) $user['id'], $email, false);
            return ['ok' => false, 'status' => 401, 'message' => 'Email or password is not correct.'];
        }
        Database::query('UPDATE users SET failed_attempts = 0, locked_until = NULL, last_login_at = ? WHERE id = ?', [gmdate('Y-m-d H:i:s'), (int) $user['id']]);
        $token = self::issueToken((int) $user['id']);
        self::recordLogin((int) $user['id'], $email, true);
        Http::$user = self::profile((int) $user['id']);
        AuditLogger::log('auth.login', 'user', (string) $user['id']);
        return ['ok' => true, 'token' => $token, 'user' => self::publicProfile(Http::$user), 'permissions' => Http::$user['permissions']];
    }

    public static function issueToken(int $userId): string
    {
        $token = bin2hex(random_bytes(32));
        $ttl = (int) Config::get('token_ttl_hours', 12);
        Database::insert(
            'INSERT INTO auth_tokens (user_id, token_hash, expires_at) VALUES (?,?,?)',
            [$userId, hash('sha256', $token), gmdate('Y-m-d H:i:s', time() + $ttl * 3600)]
        );
        return $token;
    }

    public static function authenticate(?string $token): bool
    {
        if ($token === null || $token === '') {
            return false;
        }
        $row = Database::one(
            'SELECT t.id AS token_id, t.user_id, t.expires_at, t.revoked_at, u.is_active
             FROM auth_tokens t JOIN users u ON u.id = t.user_id
             WHERE t.token_hash = ?',
            [hash('sha256', $token)]
        );
        if ($row === null || $row['revoked_at'] !== null || strtotime($row['expires_at']) < time() || (int) $row['is_active'] !== 1) {
            return false;
        }
        $profile = self::profile((int) $row['user_id']);
        if ($profile === null) {
            return false;
        }
        Http::$user = $profile;
        Http::$user['token_id'] = (int) $row['token_id'];
        return true;
    }

    public static function logout(): void
    {
        if (Http::$user !== null && isset(Http::$user['token_id'])) {
            Database::query('UPDATE auth_tokens SET revoked_at = ? WHERE id = ?', [gmdate('Y-m-d H:i:s'), Http::$user['token_id']]);
            AuditLogger::log('auth.logout', 'user', (string) Http::$user['id']);
        }
    }

    public static function hasPermission(string $permission): bool
    {
        if (Http::$user === null) {
            return false;
        }
        return in_array($permission, Http::$user['permissions'], true) || in_array('*', Http::$user['permissions'], true);
    }

    public static function requirePermission(string $permission): void
    {
        if (Http::$user === null) {
            Http::error('Authentication required.', 401);
            exit;
        }
        if (!self::hasPermission($permission)) {
            Http::error('Your role does not allow this action.', 403);
            exit;
        }
    }

    public static function profile(int $userId): ?array
    {
        $user = Database::one(
            'SELECT u.*, r.name AS role_name, f.name AS facility_name, n.name AS nicu_name
             FROM users u
             JOIN roles r ON r.code = u.role_code
             LEFT JOIN facilities f ON f.id = u.facility_id
             LEFT JOIN nicu_units n ON n.id = u.nicu_id
             WHERE u.id = ?',
            [$userId]
        );
        if ($user === null) {
            return null;
        }
        $permissions = array_column(
            Database::all(
                'SELECT p.code FROM permissions p
                 JOIN role_permissions rp ON rp.permission_code = p.code
                 WHERE rp.role_code = ?',
                [$user['role_code']]
            ),
            'code'
        );
        $user['permissions'] = $permissions;
        unset($user['password_hash'], $user['failed_attempts'], $user['locked_until']);
        return $user;
    }

    public static function publicProfile(array $user): array
    {
        return [
            'id' => (int) $user['id'],
            'full_name' => $user['full_name'],
            'email' => $user['email'],
            'role_code' => $user['role_code'],
            'role_name' => $user['role_name'],
            'facility_id' => isset($user['facility_id']) ? (int) $user['facility_id'] : null,
            'facility_name' => $user['facility_name'] ?? null,
            'nicu_id' => isset($user['nicu_id']) ? (int) $user['nicu_id'] : null,
            'nicu_name' => $user['nicu_name'] ?? null,
        ];
    }

    private static function recordLogin(?int $userId, string $email, bool $success): void
    {
        Database::insert(
            'INSERT INTO login_history (user_id, email, success, ip, user_agent) VALUES (?,?,?,?,?)',
            [$userId, $email, $success ? 1 : 0, Http::$ip, substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 200)]
        );
    }
}
