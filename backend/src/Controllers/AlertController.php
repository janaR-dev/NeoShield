<?php
declare(strict_types=1);

namespace NeoShield\Controllers;

use NeoShield\Core\AuditLogger;
use NeoShield\Core\Database;
use NeoShield\Core\Http;
use NeoShield\Core\Scope;

final class AlertController
{
    public function index(): void
    {
        $status = (string) Http::input('status', '');
        $category = (string) Http::input('category', '');
        $priority = Http::intInput('priority');
        $search = trim((string) Http::input('search', ''));
        $page = max(1, Http::intInput('page', 1));
        $perPage = min(100, max(5, Http::intInput('per_page', 20)));
        [$scopeSql, $scopeParams] = Scope::nicuSql('n');

        $where = [$scopeSql];
        $params = $scopeParams;
        if ($status === 'pending') {
            $where[] = "al.status IN ('new','assigned','under_review')";
        } elseif ($status !== '') {
            $where[] = 'al.status = ?';
            $params[] = $status;
        }
        if ($category !== '') {
            $where[] = 'al.category = ?';
            $params[] = $category;
        }
        if ($priority > 0) {
            $where[] = 'al.priority = ?';
            $params[] = $priority;
        }
        $from = (string) Http::input('from', '');
        $to = (string) Http::input('to', '');
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) === 1) {
            $where[] = 'date(al.created_at) >= ?';
            $params[] = $from;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) === 1) {
            $where[] = 'date(al.created_at) <= ?';
            $params[] = $to;
        }
        if ($search !== '') {
            $where[] = '(al.alert_code LIKE ? OR al.explanation LIKE ? OR p.patient_code LIKE ?)';
            $params[] = '%' . $search . '%';
            $params[] = '%' . $search . '%';
            $params[] = '%' . $search . '%';
        }
        $whereSql = implode(' AND ', $where);

        $total = (int) Database::scalar(
            "SELECT COUNT(*) FROM alerts al
             JOIN nicu_units n ON n.id = al.nicu_id
             LEFT JOIN admissions a ON a.id = al.admission_id
             LEFT JOIN patients p ON p.id = a.patient_id
             WHERE $whereSql",
            $params
        );
        $rows = Database::all(
            "SELECT al.id, al.alert_code, al.category, al.source, al.severity, al.priority, al.status,
                    al.explanation, al.created_at, al.sla_due_at, p.patient_code, n.name AS unit_name,
                    a.id AS admission_id, u.full_name AS assigned_to_name,
                    ROUND((julianday('now') - julianday(al.created_at)) * 24, 1) AS age_hours
             FROM alerts al
             JOIN nicu_units n ON n.id = al.nicu_id
             LEFT JOIN admissions a ON a.id = al.admission_id
             LEFT JOIN patients p ON p.id = a.patient_id
             LEFT JOIN users u ON u.id = al.assigned_to
             WHERE $whereSql
             ORDER BY al.priority ASC, al.created_at DESC LIMIT ? OFFSET ?",
            array_merge($params, [$perPage, ($page - 1) * $perPage])
        );
        Http::json([
            'data' => $rows,
            'meta' => ['page' => $page, 'per_page' => $perPage, 'total' => $total, 'pages' => (int) ceil($total / $perPage)],
        ]);
    }

    public function show(string $id): void
    {
        $alert = Database::one(
            "SELECT al.*, n.name AS unit_name, f.name AS facility_name, p.patient_code, a.admission_code,
                    u.full_name AS assigned_to_name
             FROM alerts al
             JOIN nicu_units n ON n.id = al.nicu_id
             JOIN facilities f ON f.id = n.facility_id
             LEFT JOIN admissions a ON a.id = al.admission_id
             LEFT JOIN patients p ON p.id = a.patient_id
             LEFT JOIN users u ON u.id = al.assigned_to
             WHERE al.id = ?",
            [(int) $id]
        );
        if ($alert === null) {
            Http::error('Alert not found.', 404);
            return;
        }
        $event = $alert['event_id'] !== null
            ? Database::one('SELECT e.*, r.name AS rule_name, r.description AS rule_description FROM surveillance_events e JOIN surveillance_rules r ON r.code = e.rule_code WHERE e.id = ?', [(int) $alert['event_id']])
            : null;
        Http::json([
            'alert' => $alert,
            'event' => $event,
            'basis' => $event !== null ? (json_decode((string) $event['basis_json'], true) ?: []) : [],
            'notes' => Database::all(
                'SELECT an.*, u.full_name AS author_name FROM alert_notes an LEFT JOIN users u ON u.id = an.author_id WHERE an.alert_id = ? ORDER BY an.id',
                [(int) $id]
            ),
            'investigation' => Database::one('SELECT * FROM investigations WHERE alert_id = ? ORDER BY id DESC LIMIT 1', [(int) $id]),
            'reviewers' => Database::all("SELECT id, full_name, role_code FROM users WHERE is_active = 1 AND role_code IN ('ipc','doctor','hospital_admin') ORDER BY full_name"),
        ]);
    }

    public function assign(string $id): void
    {
        $assignee = Database::one('SELECT id FROM users WHERE id = ? AND is_active = 1', [Http::intInput('assigned_to')]);
        if ($assignee === null) {
            Http::error('Choose an active reviewer.', 422);
            return;
        }
        $alert = Database::one('SELECT * FROM alerts WHERE id = ?', [(int) $id]);
        if ($alert === null) {
            Http::error('Alert not found.', 404);
            return;
        }
        Database::query(
            "UPDATE alerts SET assigned_to = ?, status = CASE WHEN status = 'new' THEN 'assigned' ELSE status END, updated_at = ? WHERE id = ?",
            [(int) $assignee['id'], gmdate('Y-m-d H:i:s'), (int) $id]
        );
        Database::insert('INSERT INTO notifications (user_id, title, body, link) VALUES (?,?,?,?)', [
            (int) $assignee['id'],
            'Alert assigned: ' . $alert['alert_code'],
            'You were assigned to review this surveillance alert.',
            '/alerts/' . (int) $id,
        ]);
        AuditLogger::log('alert.assigned', 'alert', (string) $id, ['assignee' => (int) $assignee['id']]);
        Http::json(['message' => 'Alert assigned.']);
    }

    public function review(string $id): void
    {
        $alert = Database::one('SELECT * FROM alerts WHERE id = ?', [(int) $id]);
        if ($alert === null) {
            Http::error('Alert not found.', 404);
            return;
        }
        if (in_array($alert['status'], ['verified', 'dismissed', 'resolved'], true)) {
            Http::error('This alert is already closed.', 409);
            return;
        }
        $decision = (string) Http::input('decision', '');
        $note = trim((string) Http::input('note', ''));
        if (!in_array($decision, ['verify', 'dismiss', 'open_investigation'], true)) {
            Http::error('Decision must be verify, dismiss or open_investigation.', 422);
            return;
        }
        if ($decision !== 'verify' && $note === '') {
            Http::error('A documented reason is required for this decision.', 422);
            return;
        }

        $result = Database::transaction(function () use ($alert, $decision, $note, $id): array {
            $eventStatus = $decision === 'dismiss' ? 'dismissed' : 'verified';
            if ($alert['event_id'] !== null) {
                Database::query(
                    'UPDATE surveillance_events SET status = ?, verified_by = ?, verified_at = ?, notes = ? WHERE id = ?',
                    [$eventStatus, (int) Http::$user['id'], gmdate('Y-m-d H:i:s'), $note, (int) $alert['event_id']]
                );
            }
            $status = match ($decision) {
                'verify' => 'verified',
                'dismiss' => 'dismissed',
                default => 'investigation',
            };
            Database::query(
                'UPDATE alerts SET status = ?, assigned_to = COALESCE(assigned_to, ?), updated_at = ? WHERE id = ?',
                [$status, (int) Http::$user['id'], gmdate('Y-m-d H:i:s'), (int) $id]
            );
            if ($note !== '') {
                Database::insert('INSERT INTO alert_notes (alert_id, author_id, note) VALUES (?,?,?)', [(int) $id, (int) Http::$user['id'], $note]);
            }

            $investigationId = null;
            if ($decision === 'open_investigation') {
                $code = sprintf('INV-%s-%04d', gmdate('ymd'), random_int(1, 9999));
                while (Database::scalar('SELECT 1 FROM investigations WHERE investigation_code = ?', [$code]) !== null) {
                    $code = sprintf('INV-%s-%04d', gmdate('ymd'), random_int(1, 9999));
                }
                $investigationId = Database::insert(
                    'INSERT INTO investigations (investigation_code, alert_id, title, status, lead_id, opened_at)
                     VALUES (?,?,?,?,?,?)',
                    [
                        $code,
                        (int) $id,
                        (string) (Http::input('title') ?: 'Investigation for ' . $alert['alert_code']),
                        'open',
                        Http::intInput('lead_id', (int) Http::$user['id']),
                        gmdate('Y-m-d H:i:s'),
                    ]
                );
                Database::insert(
                    'INSERT INTO investigation_assignments (investigation_id, user_id, team_role) VALUES (?,?,?)',
                    [$investigationId, Http::intInput('lead_id', (int) Http::$user['id']), 'lead']
                );
            }
            return ['status' => $status, 'investigation_id' => $investigationId];
        });

        AuditLogger::log('alert.reviewed', 'alert', (string) $id, ['decision' => $decision, 'investigation_id' => $result['investigation_id']]);
        Http::json([
            'message' => match ($decision) {
                'verify' => 'Surveillance event verified.',
                'dismiss' => 'Alert dismissed with a documented reason.',
                default => 'Investigation opened.',
            },
            'status' => $result['status'],
            'investigation_id' => $result['investigation_id'],
        ]);
    }

    public function addNote(string $id): void
    {
        $note = trim((string) Http::input('note', ''));
        if ($note === '') {
            Http::error('The note is required.', 422);
            return;
        }
        if (Database::scalar('SELECT 1 FROM alerts WHERE id = ?', [(int) $id]) === null) {
            Http::error('Alert not found.', 404);
            return;
        }
        $noteId = Database::insert('INSERT INTO alert_notes (alert_id, author_id, note) VALUES (?,?,?)', [(int) $id, (int) Http::$user['id'], $note]);
        AuditLogger::log('alert.note_added', 'alert', (string) $id, ['note_id' => $noteId]);
        Http::json(['message' => 'Note added.', 'id' => $noteId], 201);
    }

    public function categories(): void
    {
        Http::json(['data' => Database::all('SELECT DISTINCT category FROM alerts ORDER BY category')]);
    }
}
