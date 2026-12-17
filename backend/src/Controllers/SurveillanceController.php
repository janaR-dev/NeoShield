<?php
declare(strict_types=1);

namespace NeoShield\Controllers;

use NeoShield\Core\AuditLogger;
use NeoShield\Core\Database;
use NeoShield\Core\Http;
use NeoShield\Core\Scope;
use NeoShield\Services\AnalyticsService;
use NeoShield\Services\SurveillanceEngine;

final class SurveillanceController
{
    public function overview(): void
    {
        $analytics = new AnalyticsService();
        $data = $analytics->indicators();
        [$from, $to] = [$analytics->from(), $analytics->to()];
        $data['events_by_category'] = Database::all(
            "SELECT e.event_type AS label, COUNT(*) AS value
             FROM surveillance_events e JOIN surveillance_rules r ON r.code = e.rule_code
             WHERE date(e.detected_at) BETWEEN ? AND ?
             GROUP BY e.event_type ORDER BY value DESC",
            [$from, $to]
        );
        $data['events_by_status'] = Database::all(
            'SELECT status AS label, COUNT(*) AS value FROM surveillance_events
             WHERE date(detected_at) BETWEEN ? AND ? GROUP BY status',
            [$from, $to]
        );
        $data['weekly_series'] = $analytics->weeklyFeatures(12);
        Http::json($data);
    }

    public function rules(): void
    {
        Http::json(['data' => Database::all('SELECT * FROM surveillance_rules ORDER BY category, name')]);
    }

    public function updateRule(string $id): void
    {
        $rule = Database::one('SELECT * FROM surveillance_rules WHERE id = ?', [(int) $id]);
        if ($rule === null) {
            Http::error('Rule not found.', 404);
            return;
        }
        $config = Http::input('config');
        if ($config !== null) {
            if (!is_array($config)) {
                Http::error('The rule configuration must be an object.', 422);
                return;
            }
            foreach ($config as $key => $value) {
                if (!is_numeric($value) && !is_bool($value) && !is_string($value)) {
                    Http::error('Configuration values must be simple values.', 422);
                    return;
                }
            }
        }
        $active = Http::input('is_active');
        Database::query(
            'UPDATE surveillance_rules SET config_json = ?, severity = ?, is_active = ?, version = version + 1, updated_at = ? WHERE id = ?',
            [
                $config !== null ? json_encode($config, JSON_UNESCAPED_SLASHES) : $rule['config_json'],
                in_array(Http::input('severity'), ['low', 'medium', 'high'], true) ? (string) Http::input('severity') : $rule['severity'],
                $active === null ? (int) $rule['is_active'] : (filter_var($active, FILTER_VALIDATE_BOOL) ? 1 : 0),
                gmdate('Y-m-d H:i:s'),
                (int) $id,
            ]
        );
        AuditLogger::log('surveillance.rule_updated', 'surveillance_rule', (string) $id, ['config' => $config]);
        Http::json(['message' => 'Rule updated.']);
    }

    public function run(): void
    {
        $result = (new SurveillanceEngine())->run(Http::input('nicu_id') !== null ? Http::intInput('nicu_id') : null);
        AuditLogger::log('surveillance.run', 'surveillance_engine', null, [
            'signals_created' => $result['signals_created'],
            'rules_evaluated' => $result['rules_evaluated'],
        ]);
        Http::json($result);
    }

    public function events(): void
    {
        $status = (string) Http::input('status', '');
        $page = max(1, Http::intInput('page', 1));
        $perPage = min(100, max(5, Http::intInput('per_page', 20)));
        [$scopeSql, $scopeParams] = Scope::nicuSql('n');
        $where = [$scopeSql];
        $params = $scopeParams;
        if (in_array($status, ['signal', 'verified', 'dismissed'], true)) {
            $where[] = 'e.status = ?';
            $params[] = $status;
        }
        $whereSql = implode(' AND ', $where);
        $total = (int) Database::scalar(
            "SELECT COUNT(*) FROM surveillance_events e
             LEFT JOIN admissions a ON a.id = e.admission_id
             LEFT JOIN nicu_units n ON n.id = COALESCE(a.nicu_id, (SELECT id FROM nicu_units WHERE id = 0))
             WHERE $whereSql",
            $params
        );
        $rows = Database::all(
            "SELECT e.*, r.name AS rule_name, r.category, p.patient_code, n.name AS unit_name,
                    u.full_name AS verified_by_name
             FROM surveillance_events e
             JOIN surveillance_rules r ON r.code = e.rule_code
             LEFT JOIN admissions a ON a.id = e.admission_id
             LEFT JOIN patients p ON p.id = a.patient_id
             LEFT JOIN nicu_units n ON n.id = COALESCE(a.nicu_id, (SELECT id FROM nicu_units WHERE id = 0))
             LEFT JOIN users u ON u.id = e.verified_by
             WHERE $whereSql ORDER BY e.detected_at DESC LIMIT ? OFFSET ?",
            array_merge($params, [$perPage, ($page - 1) * $perPage])
        );
        Http::json(['data' => $rows, 'meta' => ['page' => $page, 'per_page' => $perPage, 'total' => $total, 'pages' => (int) ceil($total / $perPage)]]);
    }

    public function reviewEvent(string $id): void
    {
        $event = Database::one('SELECT * FROM surveillance_events WHERE id = ?', [(int) $id]);
        if ($event === null) {
            Http::error('Surveillance event not found.', 404);
            return;
        }
        $decision = (string) Http::input('decision', '');
        if (!in_array($decision, ['verify', 'dismiss'], true)) {
            Http::error('Decision must be verify or dismiss.', 422);
            return;
        }
        $note = trim((string) Http::input('notes', ''));
        if ($decision === 'dismiss' && $note === '') {
            Http::error('A reason is required to dismiss a signal.', 422);
            return;
        }
        Database::query(
            'UPDATE surveillance_events SET status = ?, verified_by = ?, verified_at = ?, notes = ? WHERE id = ?',
            [$decision === 'verify' ? 'verified' : 'dismissed', (int) Http::$user['id'], gmdate('Y-m-d H:i:s'), $note, (int) $id]
        );
        AuditLogger::log('surveillance.event_reviewed', 'surveillance_event', (string) $id, ['decision' => $decision]);
        Http::json(['message' => 'Surveillance signal updated.']);
    }
}
