<?php
declare(strict_types=1);

namespace NeoShield\Controllers;

use NeoShield\Core\AuditLogger;
use NeoShield\Core\Auth;
use NeoShield\Core\Database;
use NeoShield\Core\Http;

final class AuthController
{
    public function login(): void
    {
        $email = trim((string) Http::input('email', ''));
        $password = (string) Http::input('password', '');
        if ($email === '' || $password === '') {
            Http::error('Email and password are required.', 422);
            return;
        }
        $result = Auth::login($email, $password, $_SERVER['HTTP_USER_AGENT'] ?? '');
        if (!$result['ok']) {
            Http::error($result['message'], $result['status']);
            return;
        }
        Http::json($result);
    }

    public function logout(): void
    {
        Auth::logout();
        Http::json(['message' => 'Signed out.']);
    }

    public function me(): void
    {
        Http::json([
            'user' => Auth::publicProfile(Http::$user),
            'permissions' => Http::$user['permissions'],
        ]);
    }

    public function loginHistory(): void
    {
        $rows = Database::all(
            'SELECT created_at, success, ip, user_agent FROM login_history WHERE user_id = ? ORDER BY id DESC LIMIT 25',
            [(int) Http::$user['id']]
        );
        Http::json(['history' => $rows]);
    }

    public function changePassword(): void
    {
        $current = (string) Http::input('current_password', '');
        $next = (string) Http::input('new_password', '');
        if (strlen($next) < 8) {
            Http::error('The new password must have at least 8 characters.', 422);
            return;
        }
        $hash = (string) Database::scalar('SELECT password_hash FROM users WHERE id = ?', [(int) Http::$user['id']]);
        if (!password_verify($current, $hash)) {
            Http::error('The current password is not correct.', 422);
            return;
        }
        Database::query('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($next, PASSWORD_DEFAULT), (int) Http::$user['id']]);
        Database::query('UPDATE auth_tokens SET revoked_at = ? WHERE user_id = ? AND id != ?', [
            gmdate('Y-m-d H:i:s'), (int) Http::$user['id'], (int) Http::$user['token_id'],
        ]);
        AuditLogger::log('auth.password_changed', 'user', (string) Http::$user['id']);
        Http::json(['message' => 'Password changed. Other sessions are signed out.']);
    }

    /** Creates a one-time reset token. In this demo it is returned, not emailed. */
    public function forgotPassword(): void
    {
        $email = trim((string) Http::input('email', ''));
        $user = Database::one('SELECT id FROM users WHERE lower(email) = lower(?) AND is_active = 1', [$email]);
        $message = 'If the account exists, a reset link has been created. Ask a system administrator if you do not receive it.';
        if ($user === null) {
            Http::json(['message' => $message]);
            return;
        }
        $token = bin2hex(random_bytes(24));
        Database::insert(
            'INSERT INTO password_resets (user_id, token_hash, expires_at) VALUES (?,?,?)',
            [(int) $user['id'], hash('sha256', $token), gmdate('Y-m-d H:i:s', time() + 3600)]
        );
        AuditLogger::log('auth.reset_requested', 'user', (string) $user['id']);
        Http::json([
            'message' => $message,
            'demo_reset_token' => $token,
            'note' => 'Email delivery is not configured in the demo environment, so the token is shown here once.',
        ]);
    }

    public function resetPassword(): void
    {
        $token = (string) Http::input('token', '');
        $password = (string) Http::input('new_password', '');
        if (strlen($password) < 8) {
            Http::error('The password must have at least 8 characters.', 422);
            return;
        }
        $row = Database::one(
            'SELECT * FROM password_resets WHERE token_hash = ? AND used_at IS NULL AND expires_at > ?',
            [hash('sha256', $token), gmdate('Y-m-d H:i:s')]
        );
        if ($row === null) {
            Http::error('This reset token is not valid or has expired.', 422);
            return;
        }
        Database::query('UPDATE users SET password_hash = ?, failed_attempts = 0, locked_until = NULL WHERE id = ?', [
            password_hash($password, PASSWORD_DEFAULT), (int) $row['user_id'],
        ]);
        Database::query('UPDATE password_resets SET used_at = ? WHERE id = ?', [gmdate('Y-m-d H:i:s'), (int) $row['id']]);
        Database::query('UPDATE auth_tokens SET revoked_at = ? WHERE user_id = ?', [gmdate('Y-m-d H:i:s'), (int) $row['user_id']]);
        AuditLogger::log('auth.password_reset', 'user', (string) $row['user_id']);
        Http::json(['message' => 'Password reset. You can sign in now.']);
    }
}
