<?php
declare(strict_types=1);

namespace NeoShield\Controllers;

use NeoShield\Core\Database;
use NeoShield\Core\Http;

/**
 * Aggregate feed for wall displays (Arduino + LCD).
 *
 * The device sends a read-only device key in the X-Device-Key header. The
 * response holds counts only: no patient ids, no names, no alert text.
 */
final class DeviceController
{
    private const AWAITING = "('new','assigned','under_review')";

    public function summary(): void
    {
        $key = trim((string) ($_SERVER['HTTP_X_DEVICE_KEY'] ?? ''));
        if ($key === '') {
            Http::error('Device key required.', 401);
            return;
        }

        $device = Database::one(
            'SELECT id, facility_id FROM device_tokens WHERE token_hash = ? AND is_active = 1',
            [hash('sha256', $key)]
        );
        if ($device === null) {
            Http::error('Device key is not valid.', 403);
            return;
        }

        Database::query(
            'UPDATE device_tokens SET last_seen_at = ? WHERE id = ?',
            [gmdate('Y-m-d H:i:s'), (int) $device['id']]
        );

        $facility = $device['facility_id'] !== null ? (int) $device['facility_id'] : null;
        $scope = '(? IS NULL OR n.facility_id = ?)';
        $params = [$facility, $facility];

        $p1 = (int) Database::scalar(
            "SELECT COUNT(*) FROM alerts a JOIN nicu_units n ON n.id = a.nicu_id
             WHERE a.status IN " . self::AWAITING . " AND a.priority = 1 AND " . $scope,
            $params
        );
        $awaiting = (int) Database::scalar(
            "SELECT COUNT(*) FROM alerts a JOIN nicu_units n ON n.id = a.nicu_id
             WHERE a.status IN " . self::AWAITING . " AND " . $scope,
            $params
        );
        $overdue = (int) Database::scalar(
            "SELECT COUNT(*) FROM corrective_actions ca
             JOIN investigations i ON i.id = ca.investigation_id
             LEFT JOIN alerts al ON al.id = i.alert_id
             LEFT JOIN nicu_units n ON n.id = al.nicu_id
             WHERE (ca.status = 'overdue'
                    OR (ca.status IN ('pending','in_progress')
                        AND ca.due_date IS NOT NULL AND date(ca.due_date) < date('now')))
               AND " . $scope,
            $params
        );

        Http::json([
            'p1_alerts' => $p1,
            'alerts_awaiting' => $awaiting,
            'overdue_actions' => $overdue,
            'as_of' => gmdate('c'),
            'scope' => $facility === null ? 'all_facilities' : 'facility_' . $facility,
        ]);
    }
}
