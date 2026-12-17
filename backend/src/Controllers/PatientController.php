<?php
declare(strict_types=1);

namespace NeoShield\Controllers;

use NeoShield\Core\AuditLogger;
use NeoShield\Core\Database;
use NeoShield\Core\Http;
use NeoShield\Core\Scope;

final class PatientController
{
    public function index(): void
    {
        $search = trim((string) Http::input('search', ''));
        $status = (string) Http::input('status', '');
        $page = max(1, Http::intInput('page', 1));
        $perPage = min(100, max(5, Http::intInput('per_page', 20)));
        [$scopeSql, $scopeParams] = Scope::nicuSql('n');

        $where = [$scopeSql];
        $params = $scopeParams;
        if ($search !== '') {
            $where[] = '(p.patient_code LIKE ? OR a.admission_code LIKE ?)';
            $params[] = '%' . $search . '%';
            $params[] = '%' . $search . '%';
        }
        if (in_array($status, ['active', 'discharged', 'transferred'], true)) {
            $where[] = 'a.status = ?';
            $params[] = $status;
        }
        $whereSql = implode(' AND ', $where);

        $total = (int) Database::scalar(
            "SELECT COUNT(*) FROM admissions a JOIN patients p ON p.id = a.patient_id JOIN nicu_units n ON n.id = a.nicu_id WHERE $whereSql",
            $params
        );
        $rows = Database::all(
            "SELECT a.id AS admission_id, a.admission_code, a.admitted_at, a.discharged_at, a.status,
                    p.id AS patient_id, p.patient_code, p.sex, p.gestational_age_weeks, p.birth_weight_g,
                    n.name AS unit_name, f.name AS facility_name
             FROM admissions a
             JOIN patients p ON p.id = a.patient_id
             JOIN nicu_units n ON n.id = a.nicu_id
             JOIN facilities f ON f.id = n.facility_id
             WHERE $whereSql
             ORDER BY a.admitted_at DESC LIMIT ? OFFSET ?",
            array_merge($params, [$perPage, ($page - 1) * $perPage])
        );
        Http::json([
            'data' => $rows,
            'meta' => ['page' => $page, 'per_page' => $perPage, 'total' => $total, 'pages' => (int) ceil($total / $perPage)],
        ]);
    }

    public function show(string $id): void
    {
        $admission = $this->loadAdmission((int) $id);
        if ($admission === null) {
            Http::error('Admission not found.', 404);
            return;
        }
        $admissionId = (int) $admission['admission_id'];
        Http::json([
            'admission' => $admission,
            'labs' => Database::all(
                'SELECT id, specimen_type, test_type, collected_at, resulted_at, status, notes
                 FROM laboratory_tests WHERE admission_id = ? ORDER BY collected_at DESC',
                [$admissionId]
            ),
            'observations' => Database::all(
                'SELECT o.*, u.full_name AS recorded_by_name FROM clinical_observations o
                 LEFT JOIN users u ON u.id = o.recorded_by
                 WHERE o.admission_id = ? ORDER BY o.recorded_at DESC LIMIT 30',
                [$admissionId]
            ),
            'devices' => Database::all(
                'SELECT * FROM device_records WHERE admission_id = ? ORDER BY started_at DESC',
                [$admissionId]
            ),
            'events' => Database::all(
                'SELECT e.*, r.name AS rule_name FROM surveillance_events e
                 JOIN surveillance_rules r ON r.code = e.rule_code
                 WHERE e.admission_id = ? ORDER BY e.detected_at DESC',
                [$admissionId]
            ),
            'alerts' => Database::all(
                'SELECT id, alert_code, category, severity, status, explanation, created_at
                 FROM alerts WHERE admission_id = ? ORDER BY created_at DESC',
                [$admissionId]
            ),
            'nursing' => Database::all(
                'SELECT nr.*, u.full_name AS recorded_by_name FROM nursing_records nr
                 LEFT JOIN users u ON u.id = nr.recorded_by
                 WHERE nr.admission_id = ? ORDER BY nr.recorded_at DESC LIMIT 20',
                [$admissionId]
            ),
        ]);
    }

    public function store(): void
    {
        $required = ['sex', 'gestational_age_weeks', 'birth_weight_g', 'nicu_id'];
        foreach ($required as $field) {
            if (Http::input($field) === null || Http::input($field) === '') {
                Http::error('The field "' . $field . '" is required.', 422);
                return;
            }
        }
        $sex = (string) Http::input('sex');
        if (!in_array($sex, ['male', 'female', 'unknown'], true)) {
            Http::error('Sex must be male, female or unknown.', 422);
            return;
        }
        $unit = Database::one('SELECT * FROM nicu_units WHERE id = ?', [Http::intInput('nicu_id')]);
        if ($unit === null) {
            Http::error('The NICU unit does not exist.', 422);
            return;
        }
        $ga = (float) Http::input('gestational_age_weeks');
        $weight = Http::intInput('birth_weight_g');
        if ($ga < 20 || $ga > 45) {
            Http::error('Gestational age must be between 20 and 45 weeks.', 422);
            return;
        }
        if ($weight < 300 || $weight > 7000) {
            Http::error('Birth weight must be between 300 and 7000 g.', 422);
            return;
        }
        $admittedAt = (string) (Http::input('admitted_at') ?: gmdate('Y-m-d H:i:s'));
        $birthDate = (string) (Http::input('birth_date') ?: substr($admittedAt, 0, 10));

        $result = Database::transaction(function () use ($unit, $sex, $ga, $weight, $birthDate, $admittedAt): array {
            $seq = (int) Database::scalar('SELECT COUNT(*) FROM patients') + 1;
            $patientCode = sprintf('NS-P%05d', $seq);
            while (Database::scalar('SELECT 1 FROM patients WHERE patient_code = ?', [$patientCode]) !== null) {
                $seq++;
                $patientCode = sprintf('NS-P%05d', $seq);
            }
            $patientId = Database::insert(
                'INSERT INTO patients (patient_code, facility_id, nicu_id, sex, gestational_age_weeks, birth_weight_g, birth_date)
                 VALUES (?,?,?,?,?,?,?)',
                [$patientCode, (int) $unit['facility_id'], (int) $unit['id'], $sex, $ga, $weight, $birthDate]
            );
            $admissionCode = sprintf('ADM-%s-%04d', gmdate('Ymd'), random_int(1, 9999));
            while (Database::scalar('SELECT 1 FROM admissions WHERE admission_code = ?', [$admissionCode]) !== null) {
                $admissionCode = sprintf('ADM-%s-%04d', gmdate('Ymd'), random_int(1, 9999));
            }
            $admissionId = Database::insert(
                'INSERT INTO admissions (admission_code, patient_id, nicu_id, admitted_at, status, reason)
                 VALUES (?,?,?,?,?,?)',
                [$admissionCode, $patientId, (int) $unit['id'], $admittedAt, 'active', (string) Http::input('reason', '')]
            );
            return ['admission_id' => $admissionId, 'patient_id' => $patientId, 'patient_code' => $patientCode, 'admission_code' => $admissionCode];
        });

        AuditLogger::log('patient.created', 'admission', (string) $result['admission_id'], ['patient_code' => $result['patient_code']]);
        Http::json(['message' => 'Admission created.', 'data' => $result], 201);
    }

    public function update(string $id): void
    {
        $admission = $this->loadAdmission((int) $id);
        if ($admission === null) {
            Http::error('Admission not found.', 404);
            return;
        }
        $status = (string) Http::input('status', $admission['status']);
        if (!in_array($status, ['active', 'discharged', 'transferred'], true)) {
            Http::error('Invalid admission status.', 422);
            return;
        }
        $dischargedAt = $status === 'active' ? null : (string) (Http::input('discharged_at') ?: gmdate('Y-m-d H:i:s'));
        Database::query(
            'UPDATE admissions SET status = ?, discharged_at = ?, reason = ? WHERE id = ?',
            [$status, $dischargedAt, (string) Http::input('reason', $admission['reason'] ?? ''), (int) $id]
        );
        if ($status !== 'active') {
            Database::query('UPDATE device_records SET ended_at = COALESCE(ended_at, ?) WHERE admission_id = ?', [gmdate('Y-m-d H:i:s'), (int) $id]);
        }
        AuditLogger::log('patient.updated', 'admission', (string) $id, ['status' => $status]);
        Http::json(['message' => 'Admission updated.']);
    }

    public function timeline(string $id): void
    {
        $admission = $this->loadAdmission((int) $id);
        if ($admission === null) {
            Http::error('Admission not found.', 404);
            return;
        }
        $timeline = [];
        foreach (Database::all('SELECT id, collected_at, specimen_type, test_type, status FROM laboratory_tests WHERE admission_id = ?', [(int) $id]) as $row) {
            $timeline[] = [
                'type' => 'laboratory',
                'at' => $row['collected_at'],
                'title' => $row['test_type'],
                'detail' => 'Specimen: ' . ucfirst(str_replace('_', ' ', (string) $row['specimen_type'])) . ' · Status: ' . $row['status'],
            ];
        }
        foreach (Database::all('SELECT recorded_at, temperature_c, notes FROM clinical_observations WHERE admission_id = ?', [(int) $id]) as $row) {
            $timeline[] = ['type' => 'observation', 'at' => $row['recorded_at'], 'title' => 'Clinical observation', 'detail' => trim(($row['temperature_c'] !== null ? 'Temp ' . $row['temperature_c'] . ' C. ' : '') . (string) $row['notes'])];
        }
        foreach (Database::all('SELECT detected_at, event_type, status FROM surveillance_events WHERE admission_id = ?', [(int) $id]) as $row) {
            $timeline[] = ['type' => 'surveillance', 'at' => $row['detected_at'], 'title' => ucfirst(str_replace('_', ' ', (string) $row['event_type'])), 'detail' => 'Status: ' . $row['status']];
        }
        foreach (Database::all('SELECT reported_at, category, description FROM incident_reports WHERE admission_id = ?', [(int) $id]) as $row) {
            $timeline[] = ['type' => 'incident', 'at' => $row['reported_at'], 'title' => 'Incident: ' . ucfirst(str_replace('_', ' ', (string) $row['category'])), 'detail' => $row['description']];
        }
        usort($timeline, static fn ($a, $b) => strcmp((string) $b['at'], (string) $a['at']));
        Http::json(['timeline' => $timeline]);
    }

    private function loadAdmission(int $id): ?array
    {
        [$scopeSql, $scopeParams] = Scope::nicuSql('n');
        return Database::one(
            "SELECT a.id AS admission_id, a.admission_code, a.admitted_at, a.discharged_at, a.status, a.reason,
                    p.id AS patient_id, p.patient_code, p.sex, p.gestational_age_weeks, p.birth_weight_g, p.birth_date,
                    n.name AS unit_name, n.id AS nicu_id, f.name AS facility_name
             FROM admissions a
             JOIN patients p ON p.id = a.patient_id
             JOIN nicu_units n ON n.id = a.nicu_id
             JOIN facilities f ON f.id = n.facility_id
             WHERE a.id = ? AND $scopeSql",
            array_merge([$id], $scopeParams)
        );
    }
}
