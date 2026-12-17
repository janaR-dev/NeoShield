<?php
declare(strict_types=1);

namespace NeoShield\Controllers;

use NeoShield\Core\Database;
use NeoShield\Core\Http;

final class NotificationController
{
    public function index(): void
    {
        $userId = (int) Http::$user['id'];
        Http::json([
            'data' => Database::all(
                'SELECT * FROM notifications WHERE user_id = ? ORDER BY id DESC LIMIT 50',
                [$userId]
            ),
            'unread' => (int) Database::scalar('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0', [$userId]),
        ]);
    }

    public function markRead(string $id): void
    {
        Database::query('UPDATE notifications SET is_read = 1 WHERE id = ? AND user_id = ?', [(int) $id, (int) Http::$user['id']]);
        Http::json(['message' => 'Notification marked as read.']);
    }

    public function markAllRead(): void
    {
        Database::query('UPDATE notifications SET is_read = 1 WHERE user_id = ?', [(int) Http::$user['id']]);
        Http::json(['message' => 'All notifications marked as read.']);
    }

    public function units(): void
    {
        $facilityId = \NeoShield\Core\Scope::facilityId();
        Http::json(['data' => Database::all(
            'SELECT n.id, n.name, n.code, n.facility_id, f.name AS facility_name
             FROM nicu_units n JOIN facilities f ON f.id = n.facility_id
             WHERE (? IS NULL OR n.facility_id = ?) ORDER BY f.name, n.name',
            [$facilityId, $facilityId]
        )]);
    }

    public function admissionsLookup(): void
    {
        $search = trim((string) Http::input('search', ''));
        $rows = Database::all(
            "SELECT a.id, a.admission_code, p.patient_code, a.nicu_id, a.status
             FROM admissions a JOIN patients p ON p.id = a.patient_id
             WHERE a.status = 'active' AND (p.patient_code LIKE ? OR a.admission_code LIKE ?)
             ORDER BY a.admitted_at DESC LIMIT 20",
            ['%' . $search . '%', '%' . $search . '%']
        );
        Http::json(['data' => $rows]);
    }
}
