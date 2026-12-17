<?php
declare(strict_types=1);

namespace NeoShield\Controllers;

use NeoShield\Core\AuditLogger;
use NeoShield\Core\Database;
use NeoShield\Core\Http;
use NeoShield\Core\Scope;

final class LabController
{
    public function index(): void
    {
        $status = (string) Http::input('status', '');
        $search = trim((string) Http::input('search', ''));
        $page = max(1, Http::intInput('page', 1));
        $perPage = min(100, max(5, Http::intInput('per_page', 20)));
        [$scopeSql, $scopeParams] = Scope::nicuSql('n');

        $where = [$scopeSql];
        $params = $scopeParams;
        if (in_array($status, ['pending', 'resulted', 'verified', 'rejected'], true)) {
            $where[] = 't.status = ?';
            $params[] = $status;
        }
        if ($search !== '') {
            $where[] = '(p.patient_code LIKE ? OR t.specimen_type LIKE ? OR t.test_type LIKE ?)';
            $params[] = '%' . $search . '%';
            $params[] = '%' . $search . '%';
            $params[] = '%' . $search . '%';
        }
        $whereSql = implode(' AND ', $where);

        $total = (int) Database::scalar(
            "SELECT COUNT(*) FROM laboratory_tests t
             JOIN admissions a ON a.id = t.admission_id
             JOIN patients p ON p.id = a.patient_id
             JOIN nicu_units n ON n.id = a.nicu_id
             WHERE $whereSql",
            $params
        );
        $rows = Database::all(
            "SELECT t.id, t.specimen_type, t.test_type, t.collected_at, t.resulted_at, t.status, t.notes,
                    a.id AS admission_id, a.admission_code, p.patient_code, n.name AS unit_name,
                    (SELECT COUNT(*) FROM culture_isolates c WHERE c.test_id = t.id AND c.is_positive = 1) AS positive_isolates,
                    (SELECT o.name FROM culture_isolates c LEFT JOIN organisms o ON o.id = c.organism_id
                     WHERE c.test_id = t.id AND c.is_positive = 1 LIMIT 1) AS organism
             FROM laboratory_tests t
             JOIN admissions a ON a.id = t.admission_id
             JOIN patients p ON p.id = a.patient_id
             JOIN nicu_units n ON n.id = a.nicu_id
             WHERE $whereSql
             ORDER BY t.collected_at DESC LIMIT ? OFFSET ?",
            array_merge($params, [$perPage, ($page - 1) * $perPage])
        );
        Http::json([
            'data' => $rows,
            'meta' => ['page' => $page, 'per_page' => $perPage, 'total' => $total, 'pages' => (int) ceil($total / $perPage)],
        ]);
    }

    public function show(string $id): void
    {
        $test = Database::one(
            'SELECT t.*, a.admission_code, p.patient_code, n.name AS unit_name
             FROM laboratory_tests t
             JOIN admissions a ON a.id = t.admission_id
             JOIN patients p ON p.id = a.patient_id
             JOIN nicu_units n ON n.id = a.nicu_id
             WHERE t.id = ?',
            [(int) $id]
        );
        if ($test === null) {
            Http::error('Laboratory record not found.', 404);
            return;
        }
        Http::json([
            'test' => $test,
            'results' => Database::all('SELECT * FROM laboratory_results WHERE test_id = ? ORDER BY id', [(int) $id]),
            'isolates' => Database::all(
                'SELECT c.*, o.name AS organism FROM culture_isolates c
                 LEFT JOIN organisms o ON o.id = c.organism_id WHERE c.test_id = ?',
                [(int) $id]
            ),
        ]);
    }

    public function store(): void
    {
        $admissionId = Http::intInput('admission_id');
        $admission = Database::one('SELECT id FROM admissions WHERE id = ?', [$admissionId]);
        if ($admission === null) {
            Http::error('The admission does not exist.', 422);
            return;
        }
        $specimen = trim((string) Http::input('specimen_type', ''));
        $testType = trim((string) Http::input('test_type', ''));
        if ($specimen === '' || $testType === '') {
            Http::error('Specimen type and test type are required.', 422);
            return;
        }
        $collectedAt = (string) (Http::input('collected_at') ?: gmdate('Y-m-d H:i:s'));
        $status = (string) Http::input('status', 'resulted');
        if (!in_array($status, ['pending', 'resulted'], true)) {
            Http::error('A new record can be pending or resulted.', 422);
            return;
        }
        $organism = trim((string) Http::input('organism', ''));
        $positive = filter_var(Http::input('is_positive', false), FILTER_VALIDATE_BOOL);
        $results = Http::input('results', []);
        if (!is_array($results)) {
            $results = [];
        }

        $testId = Database::transaction(function () use ($admissionId, $specimen, $testType, $collectedAt, $status, $organism, $positive, $results): int {
            $testId = Database::insert(
                'INSERT INTO laboratory_tests (admission_id, specimen_type, test_type, collected_at, resulted_at, status, entered_by, notes)
                 VALUES (?,?,?,?,?,?,?,?)',
                [
                    $admissionId,
                    $specimen,
                    $testType,
                    $collectedAt,
                    $status === 'resulted' ? gmdate('Y-m-d H:i:s') : null,
                    $status,
                    (int) Http::$user['id'],
                    (string) Http::input('notes', ''),
                ]
            );
            foreach ($results as $result) {
                if (!is_array($result) || trim((string) ($result['analyte'] ?? '')) === '') {
                    continue;
                }
                Database::insert(
                    'INSERT INTO laboratory_results (test_id, analyte, value, unit, flag) VALUES (?,?,?,?,?)',
                    [$testId, (string) $result['analyte'], (string) ($result['value'] ?? ''), (string) ($result['unit'] ?? ''), (string) ($result['flag'] ?? '')]
                );
            }
            if ($organism !== '' || $positive) {
                $organismId = null;
                if ($organism !== '') {
                    $existing = Database::one('SELECT id FROM organisms WHERE lower(name) = lower(?)', [$organism]);
                    $organismId = $existing !== null
                        ? (int) $existing['id']
                        : Database::insert('INSERT INTO organisms (name) VALUES (?)', [$organism]);
                }
                Database::insert(
                    'INSERT INTO culture_isolates (test_id, organism_id, is_positive) VALUES (?,?,?)',
                    [$testId, $organismId, $positive ? 1 : 0]
                );
            }
            return $testId;
        });

        AuditLogger::log('lab.created', 'laboratory_test', (string) $testId, ['specimen' => $specimen, 'positive' => $positive]);
        Http::json(['message' => 'Laboratory record saved.', 'id' => $testId], 201);
    }

    public function updateStatus(string $id): void
    {
        $test = Database::one('SELECT * FROM laboratory_tests WHERE id = ?', [(int) $id]);
        if ($test === null) {
            Http::error('Laboratory record not found.', 404);
            return;
        }
        $status = (string) Http::input('status', '');
        if (!in_array($status, ['resulted', 'verified', 'rejected'], true)) {
            Http::error('Invalid laboratory status.', 422);
            return;
        }
        if ($status === 'verified' && $test['status'] === 'pending') {
            Http::error('A pending record needs results before verification.', 422);
            return;
        }
        Database::query(
            'UPDATE laboratory_tests SET status = ?, verified_by = ?, resulted_at = COALESCE(resulted_at, ?) WHERE id = ?',
            [$status, $status === 'verified' ? (int) Http::$user['id'] : $test['verified_by'], gmdate('Y-m-d H:i:s'), (int) $id]
        );
        AuditLogger::log('lab.status_changed', 'laboratory_test', (string) $id, ['status' => $status]);
        Http::json(['message' => 'Laboratory record updated.']);
    }

    /**
     * CSV import. Expected header:
     * admission_code,specimen_type,test_type,collected_at,analyte,value,unit,organism,positive
     */
    public function import(): void
    {
        $csv = (string) Http::input('csv', '');
        if (trim($csv) === '') {
            Http::error('The CSV content is empty.', 422);
            return;
        }
        $lines = preg_split('/\r\n|\r|\n/', trim($csv));
        $header = str_getcsv(array_shift($lines));
        $header = array_map(static fn ($h) => strtolower(trim((string) $h)), $header);
        $required = ['admission_code', 'specimen_type', 'test_type', 'collected_at'];
        foreach ($required as $column) {
            if (!in_array($column, $header, true)) {
                Http::error('The CSV header must include: ' . implode(', ', $required), 422);
                return;
            }
        }
        $imported = 0;
        $errors = [];
        foreach ($lines as $index => $line) {
            if (trim($line) === '') {
                continue;
            }
            $values = array_map('trim', str_getcsv($line));
            $row = [];
            foreach ($header as $position => $column) {
                $row[$column] = $values[$position] ?? '';
            }
            $admission = Database::one('SELECT id FROM admissions WHERE admission_code = ?', [$row['admission_code']]);
            if ($admission === null) {
                $errors[] = 'Row ' . ($index + 2) . ': admission ' . $row['admission_code'] . ' not found.';
                continue;
            }
            $testId = Database::insert(
                'INSERT INTO laboratory_tests (admission_id, specimen_type, test_type, collected_at, resulted_at, status, entered_by)
                 VALUES (?,?,?,?,?,?,?)',
                [(int) $admission['id'], $row['specimen_type'], $row['test_type'], $row['collected_at'], gmdate('Y-m-d H:i:s'), 'resulted', (int) Http::$user['id']]
            );
            if (($row['analyte'] ?? '') !== '') {
                Database::insert(
                    'INSERT INTO laboratory_results (test_id, analyte, value, unit) VALUES (?,?,?,?)',
                    [$testId, $row['analyte'], $row['value'] ?? '', $row['unit'] ?? '']
                );
            }
            $positive = in_array(strtolower($row['positive'] ?? ''), ['1', 'yes', 'true', 'positive'], true);
            if ($positive || ($row['organism'] ?? '') !== '') {
                $organism = $row['organism'] ?? '';
                $organismId = null;
                if ($organism !== '') {
                    $existing = Database::one('SELECT id FROM organisms WHERE lower(name) = lower(?)', [$organism]);
                    $organismId = $existing !== null ? (int) $existing['id'] : Database::insert('INSERT INTO organisms (name) VALUES (?)', [$organism]);
                }
                Database::insert('INSERT INTO culture_isolates (test_id, organism_id, is_positive) VALUES (?,?,?)', [$testId, $organismId, $positive ? 1 : 0]);
            }
            $imported++;
        }
        AuditLogger::log('lab.imported', 'laboratory_test', null, ['rows' => $imported, 'errors' => count($errors)]);
        Http::json(['message' => $imported . ' laboratory records imported.', 'imported' => $imported, 'errors' => $errors]);
    }
}
