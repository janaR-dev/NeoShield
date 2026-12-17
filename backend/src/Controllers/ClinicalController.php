<?php
declare(strict_types=1);

namespace NeoShield\Controllers;

use NeoShield\Core\AuditLogger;
use NeoShield\Core\Database;
use NeoShield\Core\Http;
use NeoShield\Core\Scope;

final class ClinicalController
{
    public function observations(): void
    {
        $admissionId = Http::intInput('admission_id');
        $rows = $admissionId > 0
            ? Database::all('SELECT * FROM clinical_observations WHERE admission_id = ? ORDER BY recorded_at DESC LIMIT 50', [$admissionId])
            : Database::all('SELECT * FROM clinical_observations ORDER BY recorded_at DESC LIMIT 50');
        Http::json(['data' => $rows]);
    }

    public function storeObservation(): void
    {
        $admissionId = Http::intInput('admission_id');
        if (Database::scalar('SELECT 1 FROM admissions WHERE id = ?', [$admissionId]) === null) {
            Http::error('The admission does not exist.', 422);
            return;
        }
        $temp = Http::input('temperature_c');
        if ($temp !== null && $temp !== '' && (!is_numeric($temp) || (float) $temp < 30 || (float) $temp > 45)) {
            Http::error('Temperature must be between 30 and 45 C.', 422);
            return;
        }
        $fio2 = Http::input('fio2');
        if ($fio2 !== null && $fio2 !== '' && (!is_numeric($fio2) || (float) $fio2 < 21 || (float) $fio2 > 100)) {
            Http::error('Inspired oxygen must be between 21 and 100 percent.', 422);
            return;
        }
        $map = Http::input('map_cmh2');
        if ($map !== null && $map !== '' && (!is_numeric($map) || (float) $map < 0 || (float) $map > 40)) {
            Http::error('Mean airway pressure must be between 0 and 40 cmH2O.', 422);
            return;
        }
        $id = Database::insert(
            'INSERT INTO clinical_observations (admission_id, recorded_at, temperature_c, heart_rate, resp_rate, weight_g, oxygen_support, fio2, map_cmh2, notes, recorded_by)
             VALUES (?,?,?,?,?,?,?,?,?,?,?)',
            [
                $admissionId,
                (string) (Http::input('recorded_at') ?: gmdate('Y-m-d H:i:s')),
                $temp === '' ? null : $temp,
                Http::input('heart_rate') ?: null,
                Http::input('resp_rate') ?: null,
                Http::input('weight_g') ?: null,
                (string) Http::input('oxygen_support', ''),
                $fio2 === '' ? null : $fio2,
                $map === '' ? null : $map,
                (string) Http::input('notes', ''),
                (int) Http::$user['id'],
            ]
        );
        AuditLogger::log('observation.created', 'clinical_observation', (string) $id);
        Http::json(['message' => 'Observation recorded.', 'id' => $id], 201);
    }

    public function nursing(): void
    {
        [$scopeSql, $scopeParams] = Scope::nicuSql('n');
        $rows = Database::all(
            "SELECT nr.*, p.patient_code, n.name AS unit_name, u.full_name AS recorded_by_name
             FROM nursing_records nr
             JOIN admissions a ON a.id = nr.admission_id
             JOIN patients p ON p.id = a.patient_id
             JOIN nicu_units n ON n.id = a.nicu_id
             LEFT JOIN users u ON u.id = nr.recorded_by
             WHERE $scopeSql ORDER BY nr.recorded_at DESC LIMIT 50",
            $scopeParams
        );
        Http::json(['data' => $rows]);
    }

    public function storeNursing(): void
    {
        $admissionId = Http::intInput('admission_id');
        if (Database::scalar('SELECT 1 FROM admissions WHERE id = ?', [$admissionId]) === null) {
            Http::error('The admission does not exist.', 422);
            return;
        }
        $shift = (string) Http::input('shift', 'day');
        if (!in_array($shift, ['day', 'evening', 'night'], true)) {
            Http::error('Shift must be day, evening or night.', 422);
            return;
        }
        $status = (string) Http::input('document_status', 'complete');
        if (!in_array($status, ['complete', 'pending_review', 'incomplete'], true)) {
            Http::error('Invalid documentation status.', 422);
            return;
        }
        $id = Database::insert(
            'INSERT INTO nursing_records (admission_id, shift, care_notes, device_present, device_type, document_status, recorded_by, recorded_at)
             VALUES (?,?,?,?,?,?,?,?)',
            [
                $admissionId,
                $shift,
                (string) Http::input('care_notes', ''),
                filter_var(Http::input('device_present', false), FILTER_VALIDATE_BOOL) ? 1 : 0,
                (string) Http::input('device_type', ''),
                $status,
                (int) Http::$user['id'],
                (string) (Http::input('recorded_at') ?: gmdate('Y-m-d H:i:s')),
            ]
        );
        if (filter_var(Http::input('device_present', false), FILTER_VALIDATE_BOOL)) {
            $deviceType = (string) Http::input('device_type', '');
            if (in_array($deviceType, ['central_line', 'peripheral_line', 'ventilator', 'urinary_catheter'], true)) {
                Database::insert(
                    'INSERT INTO device_records (admission_id, device_type, started_at) VALUES (?,?,?)',
                    [$admissionId, $deviceType, gmdate('Y-m-d H:i:s')]
                );
            }
        }
        AuditLogger::log('nursing.created', 'nursing_record', (string) $id);
        Http::json(['message' => 'Nursing record saved.', 'id' => $id], 201);
    }

    public function incidents(): void
    {
        [$scopeSql, $scopeParams] = Scope::nicuSql('n');
        $rows = Database::all(
            "SELECT i.*, n.name AS unit_name, p.patient_code
             FROM incident_reports i
             JOIN nicu_units n ON n.id = i.nicu_id
             LEFT JOIN admissions a ON a.id = i.admission_id
             LEFT JOIN patients p ON p.id = a.patient_id
             WHERE $scopeSql ORDER BY i.reported_at DESC LIMIT 50",
            $scopeParams
        );
        Http::json(['data' => $rows]);
    }

    public function storeIncident(): void
    {
        $nicuId = Http::intInput('nicu_id');
        $unit = Database::one('SELECT id FROM nicu_units WHERE id = ?', [$nicuId]);
        if ($unit === null) {
            Http::error('The NICU unit does not exist.', 422);
            return;
        }
        $category = trim((string) Http::input('category', ''));
        $description = trim((string) Http::input('description', ''));
        if ($category === '' || $description === '') {
            Http::error('Category and description are required.', 422);
            return;
        }
        $severity = (string) Http::input('severity', 'moderate');
        if (!in_array($severity, ['low', 'moderate', 'high'], true)) {
            Http::error('Severity must be low, moderate or high.', 422);
            return;
        }
        $admissionId = Http::intInput('admission_id');
        $id = Database::insert(
            'INSERT INTO incident_reports (nicu_id, admission_id, category, description, severity, reported_by, reported_at)
             VALUES (?,?,?,?,?,?,?)',
            [$nicuId, $admissionId > 0 ? $admissionId : null, $category, $description, $severity, (int) Http::$user['id'], gmdate('Y-m-d H:i:s')]
        );
        AuditLogger::log('incident.created', 'incident_report', (string) $id);
        Http::json(['message' => 'Incident report submitted.', 'id' => $id], 201);
    }

    public function handovers(): void
    {
        [$scopeSql, $scopeParams] = Scope::nicuSql('n');
        $rows = Database::all(
            "SELECT h.*, n.name AS unit_name FROM handover_records h
             JOIN nicu_units n ON n.id = h.nicu_id
             WHERE $scopeSql ORDER BY h.shift_date DESC LIMIT 30",
            $scopeParams
        );
        Http::json(['data' => $rows]);
    }

    public function storeHandover(): void
    {
        $nicuId = Http::intInput('nicu_id');
        if (Database::scalar('SELECT 1 FROM nicu_units WHERE id = ?', [$nicuId]) === null) {
            Http::error('The NICU unit does not exist.', 422);
            return;
        }
        $summary = trim((string) Http::input('summary', ''));
        if ($summary === '') {
            Http::error('The handover summary is required.', 422);
            return;
        }
        $admissionId = Http::intInput('admission_id');
        $id = Database::insert(
            'INSERT INTO handover_records (nicu_id, admission_id, from_staff, to_staff, shift_date, summary, tasks_pending)
             VALUES (?,?,?,?,?,?,?)',
            [
                $nicuId,
                $admissionId > 0 ? $admissionId : null,
                (int) Http::$user['id'],
                null,
                (string) (Http::input('shift_date') ?: gmdate('Y-m-d')),
                $summary,
                (string) Http::input('tasks_pending', ''),
            ]
        );
        AuditLogger::log('handover.created', 'handover_record', (string) $id);
        Http::json(['message' => 'Handover recorded.', 'id' => $id], 201);
    }
}
