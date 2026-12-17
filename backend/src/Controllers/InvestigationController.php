<?php
declare(strict_types=1);

namespace NeoShield\Controllers;

use NeoShield\Core\AuditLogger;
use NeoShield\Core\Database;
use NeoShield\Core\Http;
use NeoShield\Core\Scope;

final class InvestigationController
{
    public function index(): void
    {
        $status = (string) Http::input('status', '');
        [$scopeSql, $scopeParams] = Scope::nicuSql('n');
        $where = [$scopeSql === '1=1' ? '1=1' : $scopeSql];
        $params = $scopeParams;
        if (in_array($status, ['open', 'in_progress', 'pending_review', 'closed'], true)) {
            $where[] = 'i.status = ?';
            $params[] = $status;
        }
        $rows = Database::all(
            'SELECT i.*, al.alert_code, al.nicu_id, n.name AS unit_name, p.patient_code, u.full_name AS lead_name,
                    (SELECT COUNT(*) FROM corrective_actions ca WHERE ca.investigation_id = i.id) AS action_total,
                    (SELECT COUNT(*) FROM corrective_actions ca WHERE ca.investigation_id = i.id AND ca.status = \'completed\') AS action_completed
             FROM investigations i
             LEFT JOIN alerts al ON al.id = i.alert_id
             LEFT JOIN nicu_units n ON n.id = al.nicu_id
             LEFT JOIN admissions a ON a.id = al.admission_id
             LEFT JOIN patients p ON p.id = a.patient_id
             LEFT JOIN users u ON u.id = i.lead_id
             WHERE ' . implode(' AND ', $where) . '
             ORDER BY i.opened_at DESC LIMIT 100',
            $params
        );
        Http::json(['data' => $rows]);
    }

    public function show(string $id): void
    {
        $investigation = Database::one(
            'SELECT i.*, u.full_name AS lead_name, al.alert_code, al.status AS alert_status, al.nicu_id,
                    n.name AS unit_name, p.patient_code, al.id AS alert_id, al.explanation
             FROM investigations i
             LEFT JOIN users u ON u.id = i.lead_id
             LEFT JOIN alerts al ON al.id = i.alert_id
             LEFT JOIN nicu_units n ON n.id = al.nicu_id
             LEFT JOIN admissions a ON a.id = al.admission_id
             LEFT JOIN patients p ON p.id = a.patient_id
             WHERE i.id = ?',
            [(int) $id]
        );
        if ($investigation === null) {
            Http::error('Investigation not found.', 404);
            return;
        }
        Http::json([
            'investigation' => $investigation,
            'assignments' => Database::all(
                'SELECT ia.*, u.full_name, u.role_code FROM investigation_assignments ia JOIN users u ON u.id = ia.user_id WHERE ia.investigation_id = ?',
                [(int) $id]
            ),
            'actions' => Database::all(
                'SELECT ca.*, u.full_name AS owner_name FROM corrective_actions ca LEFT JOIN users u ON u.id = ca.owner_id WHERE ca.investigation_id = ? ORDER BY ca.due_date',
                [(int) $id]
            ),
            'staff' => Database::all("SELECT id, full_name, role_code FROM users WHERE is_active = 1 AND role_code IN ('ipc','doctor','nurse','hospital_admin') ORDER BY full_name"),
        ]);
    }

    public function store(): void
    {
        $alertId = Http::intInput('alert_id');
        $alert = Database::one('SELECT * FROM alerts WHERE id = ?', [$alertId]);
        if ($alert === null) {
            Http::error('The alert does not exist.', 422);
            return;
        }
        if (Database::scalar('SELECT 1 FROM investigations WHERE alert_id = ? AND status != ?', [$alertId, 'closed']) !== null) {
            Http::error('This alert already has an open investigation.', 409);
            return;
        }
        $title = trim((string) Http::input('title', ''));
        if ($title === '') {
            Http::error('The investigation title is required.', 422);
            return;
        }
        $code = sprintf('INV-%s-%04d', gmdate('ymd'), random_int(1, 9999));
        $id = Database::transaction(function () use ($code, $alertId, $title): int {
            $id = Database::insert(
                'INSERT INTO investigations (investigation_code, alert_id, title, status, lead_id, opened_at, findings)
                 VALUES (?,?,?,?,?,?,?)',
                [$code, $alertId, $title, 'open', Http::intInput('lead_id', (int) Http::$user['id']), gmdate('Y-m-d H:i:s'), (string) Http::input('findings', '')]
            );
            Database::insert('INSERT INTO investigation_assignments (investigation_id, user_id, team_role) VALUES (?,?,?)', [
                $id, Http::intInput('lead_id', (int) Http::$user['id']), 'lead',
            ]);
            Database::query('UPDATE alerts SET status = ?, updated_at = ? WHERE id = ?', ['investigation', gmdate('Y-m-d H:i:s'), $alertId]);
            if ($alertId > 0) {
                $eventId = Database::scalar('SELECT event_id FROM alerts WHERE id = ?', [$alertId]);
                if ($eventId !== null) {
                    Database::query('UPDATE surveillance_events SET status = ?, verified_by = ?, verified_at = ? WHERE id = ? AND status = ?', [
                        'verified', (int) Http::$user['id'], gmdate('Y-m-d H:i:s'), (int) $eventId, 'signal',
                    ]);
                }
            }
            return $id;
        });
        AuditLogger::log('investigation.created', 'investigation', (string) $id);
        Http::json(['message' => 'Investigation opened.', 'id' => $id, 'code' => $code], 201);
    }

    public function update(string $id): void
    {
        $investigation = Database::one('SELECT * FROM investigations WHERE id = ?', [(int) $id]);
        if ($investigation === null) {
            Http::error('Investigation not found.', 404);
            return;
        }
        $status = (string) Http::input('status', $investigation['status']);
        if (!in_array($status, ['open', 'in_progress', 'pending_review', 'closed'], true)) {
            Http::error('Invalid investigation status.', 422);
            return;
        }
        $findings = (string) Http::input('findings', $investigation['findings'] ?? '');
        $closure = (string) Http::input('closure_notes', $investigation['closure_notes'] ?? '');
        $rootCauseJson = $investigation['root_cause_json'] ?? null;
        $rootCause = Http::input('root_cause');
        if (is_array($rootCause)) {
            $factors = [];
            foreach ((array) ($rootCause['factors'] ?? []) as $factor) {
                if (is_string($factor) && trim($factor) !== '') {
                    $factors[] = mb_substr(trim($factor), 0, 60);
                }
            }
            $rootCauseJson = json_encode([
                'factors' => array_values(array_unique($factors)),
                'note' => mb_substr(trim((string) ($rootCause['note'] ?? '')), 0, 2000),
            ], JSON_UNESCAPED_SLASHES);
        }
        if ($status === 'closed') {
            if (trim($findings) === '' || trim($closure) === '') {
                Http::error('Findings and closure notes are required to close an investigation.', 422);
                return;
            }
            $decodedRootCause = json_decode((string) $rootCauseJson, true) ?: [];
            if (empty($decodedRootCause['factors']) && trim((string) ($decodedRootCause['note'] ?? '')) === '') {
                Http::error('Record the root cause review before you close the investigation.', 422);
                return;
            }
            $openActions = (int) Database::scalar(
                "SELECT COUNT(*) FROM corrective_actions WHERE investigation_id = ? AND status NOT IN ('completed','cancelled')",
                [(int) $id]
            );
            if ($openActions > 0) {
                Http::error('Close or cancel the ' . $openActions . ' open corrective action(s) first.', 409);
                return;
            }
        }
        Database::query(
            'UPDATE investigations SET status = ?, findings = ?, closure_notes = ?, root_cause_json = ?, lead_id = ?, closed_at = ? WHERE id = ?',
            [
                $status,
                $findings,
                $closure,
                $rootCauseJson,
                Http::intInput('lead_id', (int) $investigation['lead_id']),
                $status === 'closed' ? gmdate('Y-m-d H:i:s') : null,
                (int) $id,
            ]
        );
        if ($investigation['alert_id'] !== null) {
            Database::query('UPDATE alerts SET status = ?, updated_at = ? WHERE id = ?', [
                $status === 'closed' ? 'resolved' : 'investigation',
                gmdate('Y-m-d H:i:s'),
                (int) $investigation['alert_id'],
            ]);
        }
        AuditLogger::log('investigation.updated', 'investigation', (string) $id, ['status' => $status]);
        Http::json(['message' => 'Investigation updated.']);
    }

    public function assign(string $id): void
    {
        $userId = Http::intInput('user_id');
        if (Database::scalar('SELECT 1 FROM users WHERE id = ? AND is_active = 1', [$userId]) === null) {
            Http::error('Choose an active staff member.', 422);
            return;
        }
        if (Database::scalar('SELECT 1 FROM investigations WHERE id = ?', [(int) $id]) === null) {
            Http::error('Investigation not found.', 404);
            return;
        }
        $exists = Database::scalar('SELECT 1 FROM investigation_assignments WHERE investigation_id = ? AND user_id = ?', [(int) $id, $userId]);
        if ($exists === null) {
            Database::insert('INSERT INTO investigation_assignments (investigation_id, user_id, team_role) VALUES (?,?,?)', [
                (int) $id, $userId, (string) Http::input('team_role', 'member'),
            ]);
            Database::insert('INSERT INTO notifications (user_id, title, body, link) VALUES (?,?,?,?)', [
                $userId, 'Investigation team assignment', 'You were added to an investigation team.', '/investigations/' . (int) $id,
            ]);
        }
        AuditLogger::log('investigation.assigned', 'investigation', (string) $id, ['user_id' => $userId]);
        Http::json(['message' => 'Team member assigned.']);
    }

    public function addAction(string $id): void
    {
        if (Database::scalar('SELECT 1 FROM investigations WHERE id = ?', [(int) $id]) === null) {
            Http::error('Investigation not found.', 404);
            return;
        }
        $description = trim((string) Http::input('description', ''));
        if ($description === '') {
            Http::error('The corrective action description is required.', 422);
            return;
        }
        $dueDate = (string) Http::input('due_date', '');
        if ($dueDate !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dueDate) !== 1) {
            Http::error('The due date must use the format YYYY-MM-DD.', 422);
            return;
        }
        $actionId = Database::insert(
            'INSERT INTO corrective_actions (investigation_id, description, owner_id, due_date, status, progress, notes)
             VALUES (?,?,?,?,?,?,?)',
            [
                (int) $id,
                $description,
                Http::intInput('owner_id') ?: null,
                $dueDate !== '' ? $dueDate : null,
                'pending',
                0,
                (string) Http::input('notes', ''),
            ]
        );
        AuditLogger::log('corrective_action.created', 'corrective_action', (string) $actionId);
        Http::json(['message' => 'Corrective action created.', 'id' => $actionId], 201);
    }

    public function updateAction(string $id, string $actionId): void
    {
        $action = Database::one('SELECT * FROM corrective_actions WHERE id = ? AND investigation_id = ?', [(int) $actionId, (int) $id]);
        if ($action === null) {
            Http::error('Corrective action not found.', 404);
            return;
        }
        $status = (string) Http::input('status', $action['status']);
        if (!in_array($status, ['pending', 'in_progress', 'completed', 'overdue', 'cancelled'], true)) {
            Http::error('Invalid corrective action status.', 422);
            return;
        }
        $progress = Http::input('progress', $action['progress']);
        $progress = is_numeric($progress) ? max(0, min(100, (int) $progress)) : (int) $action['progress'];
        if ($status === 'completed') {
            $progress = 100;
        }
        Database::query(
            'UPDATE corrective_actions SET status = ?, progress = ?, notes = ?, completed_at = ? WHERE id = ?',
            [
                $status,
                $progress,
                (string) Http::input('notes', $action['notes'] ?? ''),
                $status === 'completed' ? gmdate('Y-m-d H:i:s') : null,
                (int) $actionId,
            ]
        );
        AuditLogger::log('corrective_action.updated', 'corrective_action', (string) $actionId, ['status' => $status, 'progress' => $progress]);
        Http::json(['message' => 'Corrective action updated.']);
    }
}
