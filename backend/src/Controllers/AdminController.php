<?php
declare(strict_types=1);

namespace NeoShield\Controllers;

use NeoShield\Core\AuditLogger;
use NeoShield\Core\Auth;
use NeoShield\Core\Database;
use NeoShield\Core\Http;

final class AdminController
{
    public function users(): void
    {
        $rows = Database::all(
            'SELECT u.id, u.full_name, u.email, u.role_code, r.name AS role_name, u.facility_id, u.nicu_id,
                    u.is_active, u.last_login_at, u.created_at, f.name AS facility_name, n.name AS unit_name
             FROM users u
             JOIN roles r ON r.code = u.role_code
             LEFT JOIN facilities f ON f.id = u.facility_id
             LEFT JOIN nicu_units n ON n.id = u.nicu_id
             ORDER BY u.full_name'
        );
        Http::json([
            'data' => $rows,
            'roles' => Database::all('SELECT code, name FROM roles ORDER BY name'),
            'facilities' => Database::all('SELECT id, name FROM facilities ORDER BY name'),
            'units' => Database::all('SELECT id, name, facility_id FROM nicu_units ORDER BY name'),
        ]);
    }

    public function storeUser(): void
    {
        $name = trim((string) Http::input('full_name', ''));
        $email = trim((string) Http::input('email', ''));
        $role = (string) Http::input('role_code', '');
        $password = (string) Http::input('password', '');
        if ($name === '' || $email === '' || $role === '' || $password === '') {
            Http::error('Full name, email, role and password are required.', 422);
            return;
        }
        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            Http::error('The email address is not valid.', 422);
            return;
        }
        if (strlen($password) < 8) {
            Http::error('The password must have at least 8 characters.', 422);
            return;
        }
        if (Database::scalar('SELECT 1 FROM users WHERE lower(email) = lower(?)', [$email]) !== null) {
            Http::error('This email address is already registered.', 409);
            return;
        }
        if (Database::scalar('SELECT 1 FROM roles WHERE code = ?', [$role]) === null) {
            Http::error('The role does not exist.', 422);
            return;
        }
        $id = Database::transaction(function () use ($name, $email, $role, $password): int {
            $id = Database::insert(
                'INSERT INTO users (full_name, email, password_hash, role_code, facility_id, nicu_id) VALUES (?,?,?,?,?,?)',
                [
                    $name,
                    $email,
                    password_hash($password, PASSWORD_DEFAULT),
                    $role,
                    Http::intInput('facility_id') ?: null,
                    Http::intInput('nicu_id') ?: null,
                ]
            );
            Database::insert('INSERT INTO staff_profiles (user_id, job_title, registration_no, nicu_id) VALUES (?,?,?,?)', [
                $id,
                (string) Http::input('job_title', ''),
                (string) Http::input('registration_no', ''),
                Http::intInput('nicu_id') ?: null,
            ]);
            return $id;
        });
        AuditLogger::log('user.created', 'user', (string) $id, ['role' => $role]);
        Http::json(['message' => 'User created.', 'id' => $id], 201);
    }

    public function updateUser(string $id): void
    {
        $user = Database::one('SELECT * FROM users WHERE id = ?', [(int) $id]);
        if ($user === null) {
            Http::error('User not found.', 404);
            return;
        }
        $role = (string) Http::input('role_code', $user['role_code']);
        if (Database::scalar('SELECT 1 FROM roles WHERE code = ?', [$role]) === null) {
            Http::error('The role does not exist.', 422);
            return;
        }
        $active = Http::input('is_active');
        $isActive = $active === null ? (int) $user['is_active'] : (filter_var($active, FILTER_VALIDATE_BOOL) ? 1 : 0);
        if ((int) $user['id'] === (int) Http::$user['id'] && $isActive === 0) {
            Http::error('You cannot deactivate your own account.', 409);
            return;
        }
        $password = (string) Http::input('password', '');
        Database::query(
            'UPDATE users SET full_name = ?, role_code = ?, facility_id = ?, nicu_id = ?, is_active = ?, password_hash = ?, failed_attempts = 0, locked_until = NULL WHERE id = ?',
            [
                (string) Http::input('full_name', $user['full_name']),
                $role,
                Http::intInput('facility_id', (int) $user['facility_id']) ?: null,
                Http::intInput('nicu_id', (int) $user['nicu_id']) ?: null,
                $isActive,
                $password !== '' ? password_hash($password, PASSWORD_DEFAULT) : $user['password_hash'],
                (int) $id,
            ]
        );
        if ($isActive === 0) {
            Database::query('UPDATE auth_tokens SET revoked_at = ? WHERE user_id = ?', [gmdate('Y-m-d H:i:s'), (int) $id]);
        }
        AuditLogger::log('user.updated', 'user', (string) $id, ['active' => $isActive, 'role' => $role, 'password_reset' => $password !== '']);
        Http::json(['message' => 'User updated.']);
    }

    public function facilities(): void
    {
        Http::json([
            'data' => Database::all(
                'SELECT f.*, (SELECT COUNT(*) FROM nicu_units n WHERE n.facility_id = f.id) AS unit_count,
                        (SELECT COUNT(*) FROM patients p WHERE p.facility_id = f.id) AS patient_count
                 FROM facilities f ORDER BY f.name'
            ),
            'units' => Database::all(
                'SELECT n.*, f.name AS facility_name,
                        (SELECT COUNT(*) FROM admissions a WHERE a.nicu_id = n.id AND a.status = ?) AS active_admissions
                 FROM nicu_units n JOIN facilities f ON f.id = n.facility_id ORDER BY f.name, n.name',
                ['active']
            ),
        ]);
    }

    public function storeFacility(): void
    {
        $name = trim((string) Http::input('name', ''));
        $code = strtoupper(trim((string) Http::input('code', '')));
        if ($name === '' || $code === '') {
            Http::error('Facility name and code are required.', 422);
            return;
        }
        if (Database::scalar('SELECT 1 FROM facilities WHERE code = ?', [$code]) !== null) {
            Http::error('This facility code already exists.', 409);
            return;
        }
        $id = Database::insert('INSERT INTO facilities (code, name, city, country) VALUES (?,?,?,?)', [
            $code, $name, (string) Http::input('city', ''), (string) Http::input('country', ''),
        ]);
        AuditLogger::log('facility.created', 'facility', (string) $id);
        Http::json(['message' => 'Facility created.', 'id' => $id], 201);
    }

    public function storeUnit(): void
    {
        $facilityId = Http::intInput('facility_id');
        if (Database::scalar('SELECT 1 FROM facilities WHERE id = ?', [$facilityId]) === null) {
            Http::error('The facility does not exist.', 422);
            return;
        }
        $name = trim((string) Http::input('name', ''));
        $code = strtoupper(trim((string) Http::input('code', '')));
        $beds = Http::intInput('beds');
        if ($name === '' || $code === '') {
            Http::error('Unit name and code are required.', 422);
            return;
        }
        if ($beds < 1 || $beds > 200) {
            Http::error('Beds must be between 1 and 200.', 422);
            return;
        }
        if (Database::scalar('SELECT 1 FROM nicu_units WHERE facility_id = ? AND code = ?', [$facilityId, $code]) !== null) {
            Http::error('This unit code already exists in the facility.', 409);
            return;
        }
        $id = Database::insert('INSERT INTO nicu_units (facility_id, code, name, beds) VALUES (?,?,?,?)', [$facilityId, $code, $name, $beds]);
        AuditLogger::log('unit.created', 'nicu_unit', (string) $id);
        Http::json(['message' => 'NICU unit created.', 'id' => $id], 201);
    }

    public function settings(): void
    {
        $rows = Database::all('SELECT key, value, updated_at FROM settings ORDER BY key');
        $settings = [];
        foreach ($rows as $row) {
            $settings[$row['key']] = $row['value'];
        }
        Http::json([
            'data' => $settings,
            'ai' => (new \NeoShield\Services\AiClient())->health(),
            'environment' => [
                'app_env' => \NeoShield\Core\Config::get('app_env'),
                'database' => 'SQLite (PDO)',
                'ai_url' => \NeoShield\Core\Config::get('ai_url'),
                'token_ttl_hours' => \NeoShield\Core\Config::get('token_ttl_hours'),
            ],
        ]);
    }

    public function updateSettings(): void
    {
        $input = Http::input('settings', []);
        if (!is_array($input)) {
            Http::error('Settings must be an object of key/value pairs.', 422);
            return;
        }
        $allowed = ['alert_sla_hours_critical', 'alert_sla_hours_standard', 'notification_email_enabled', 'surveillance_review_days'];
        foreach ($input as $key => $value) {
            if (!in_array($key, $allowed, true)) {
                continue;
            }
            Database::query(
                'INSERT INTO settings (key, value, updated_at) VALUES (?,?,?)
                 ON CONFLICT(key) DO UPDATE SET value = excluded.value, updated_at = excluded.updated_at',
                [$key, (string) $value, gmdate('Y-m-d H:i:s')]
            );
        }
        AuditLogger::log('settings.updated', 'settings', null, ['keys' => array_keys($input)]);
        Http::json(['message' => 'Settings saved.']);
    }

    public function auditLogs(): void
    {
        $rows = Database::all(
            'SELECT a.id, a.action, a.entity, a.entity_id, a.ip, a.details, a.created_at, u.full_name
             FROM audit_logs a LEFT JOIN users u ON u.id = a.user_id
             ORDER BY a.id DESC LIMIT 200'
        );
        Http::json(['data' => $rows]);
    }

    public function platform(): void
    {
        Http::json([
            'counts' => [
                'users' => (int) Database::scalar('SELECT COUNT(*) FROM users'),
                'active_users' => (int) Database::scalar('SELECT COUNT(*) FROM users WHERE is_active = 1'),
                'facilities' => (int) Database::scalar('SELECT COUNT(*) FROM facilities'),
                'units' => (int) Database::scalar('SELECT COUNT(*) FROM nicu_units'),
                'patients' => (int) Database::scalar('SELECT COUNT(*) FROM patients'),
                'admissions' => (int) Database::scalar('SELECT COUNT(*) FROM admissions'),
                'laboratory_tests' => (int) Database::scalar('SELECT COUNT(*) FROM laboratory_tests'),
                'alerts' => (int) Database::scalar('SELECT COUNT(*) FROM alerts'),
                'audit_events' => (int) Database::scalar('SELECT COUNT(*) FROM audit_logs'),
            ],
            'logins' => Database::all(
                'SELECT lh.email, lh.success, lh.ip, lh.created_at FROM login_history lh ORDER BY lh.id DESC LIMIT 15'
            ),
            'roles' => Database::all(
                'SELECT r.code, r.name, COUNT(u.id) AS users FROM roles r LEFT JOIN users u ON u.role_code = r.code GROUP BY r.code ORDER BY users DESC'
            ),
        ]);
    }
}
