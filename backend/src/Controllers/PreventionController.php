<?php
declare(strict_types=1);

namespace NeoShield\Controllers;

use NeoShield\Core\AuditLogger;
use NeoShield\Core\Database;
use NeoShield\Core\Http;
use NeoShield\Core\Scope;
use NeoShield\Services\AnalyticsService;

/**
 * Prevention and quality records: hand hygiene audits, care bundle checks,
 * line necessity reviews, environmental cleaning, exposure events and
 * antimicrobial use. The module records prevention work and feeds the rule
 * engine. It never decides for a clinician.
 */
final class PreventionController
{
    public function summary(): void
    {
        $analytics = new AnalyticsService();
        $from = $analytics->from();
        $to = $analytics->to();
        $nicuId = Http::intInput('nicu_id') > 0 ? Http::intInput('nicu_id') : null;
        [$scopeSql, $scopeParams] = Scope::nicuSql('n');

        $units = $analytics->preventionIndicators($from, $to, $nicuId);

        $audits = Database::all(
            "SELECT h.*, n.name AS unit_name, u.full_name AS auditor_name
             FROM hand_hygiene_audits h
             JOIN nicu_units n ON n.id = h.nicu_id
             LEFT JOIN users u ON u.id = h.auditor_id
             WHERE $scopeSql AND h.audit_date BETWEEN ? AND ?
             ORDER BY h.audit_date DESC LIMIT 30",
            array_merge($scopeParams, [$from, $to])
        );
        $bundles = Database::all(
            "SELECT b.*, n.name AS unit_name, p.patient_code
             FROM bundle_checks b
             JOIN nicu_units n ON n.id = b.nicu_id
             LEFT JOIN admissions a ON a.id = b.admission_id
             LEFT JOIN patients p ON p.id = a.patient_id
             WHERE $scopeSql AND b.checked_on BETWEEN ? AND ?
             ORDER BY b.checked_on DESC LIMIT 30",
            array_merge($scopeParams, [$from, $to])
        );
        $exposures = Database::all(
            "SELECT e.*, n.name AS unit_name, p.patient_code
             FROM exposure_events e
             JOIN nicu_units n ON n.id = e.nicu_id
             LEFT JOIN admissions a ON a.id = e.admission_id
             LEFT JOIN patients p ON p.id = a.patient_id
             WHERE $scopeSql AND date(e.exposed_on) BETWEEN ? AND ?
             ORDER BY e.exposed_on DESC LIMIT 30",
            array_merge($scopeParams, [$from, $to])
        );
        $cleaning = Database::all(
            "SELECT c.*, n.name AS unit_name FROM cleaning_audits c
             JOIN nicu_units n ON n.id = c.nicu_id
             WHERE $scopeSql AND c.audit_date BETWEEN ? AND ?
             ORDER BY c.audit_date DESC LIMIT 30",
            array_merge($scopeParams, [$from, $to])
        );
        $antimicrobials = Database::all(
            "SELECT au.*, p.patient_code FROM antimicrobial_use au
             JOIN admissions a ON a.id = au.admission_id
             JOIN patients p ON p.id = a.patient_id
             JOIN nicu_units n ON n.id = a.nicu_id
             WHERE $scopeSql AND date(au.started_on) <= ?
             ORDER BY au.started_on DESC LIMIT 30",
            array_merge($scopeParams, [$to])
        );
        $lines = Database::all(
            "SELECT d.id, d.admission_id, d.device_type, d.started_at, d.necessity_reviewed_at,
                    a.nicu_id, n.name AS unit_name, p.patient_code,
                    (SELECT MAX(b.checked_on) FROM bundle_checks b
                      WHERE b.admission_id = d.admission_id AND b.bundle_type = 'central_line_maintenance') AS last_bundle
             FROM device_records d
             JOIN admissions a ON a.id = d.admission_id
             JOIN nicu_units n ON n.id = a.nicu_id
             JOIN patients p ON p.id = a.patient_id
             WHERE $scopeSql AND d.ended_at IS NULL AND a.status = 'active'
               AND d.device_type IN ('central_line','ventilator')
             ORDER BY d.started_at ASC LIMIT 40",
            $scopeParams
        );

        $totalObserved = array_sum(array_column($units, 'hand_hygiene_observed'));
        $totalBundles = array_sum(array_column($units, 'bundle_checks'));
        $clabsiVerified = array_sum(array_column($units, 'clabsi_verified'));
        $lineDays = array_sum(array_column($units, 'central_line_days'));
        $mdro = array_sum(array_column($units, 'mdro_isolates'));
        $openExposures = array_sum(array_column($units, 'exposure_without_isolation'));

        $weighted = static function (array $rows, string $field) : ?float {
            $values = array_filter(array_column($rows, $field), static fn ($v) => $v !== null);
            return $values === [] ? null : round(array_sum($values) / count($values), 1);
        };

        Http::json([
            'range' => ['from' => $from, 'to' => $to],
            'kpis' => [
                'hand_hygiene_compliance_pct' => $weighted($units, 'hand_hygiene_compliance_pct'),
                'hand_hygiene_observed' => $totalObserved,
                'bundle_compliance_pct' => $weighted($units, 'bundle_compliance_pct'),
                'bundle_checks' => $totalBundles,
                'central_line_days' => round($lineDays, 2),
                'clabsi_verified' => $clabsiVerified,
                'clabsi_rate_per_1000_line_days' => $lineDays > 0 ? round($clabsiVerified / $lineDays * 1000, 2) : null,
                'mdro_isolates' => $mdro,
                'exposure_without_isolation' => $openExposures,
                'cleaning_pass_pct' => $weighted($units, 'cleaning_pass_pct'),
                'antimicrobial_days_per_1000_patient_days' => $weighted($units, 'antimicrobial_days_per_1000_patient_days'),
                'vae_signals' => array_sum(array_column($units, 'vae_signals')),
            ],
            'units' => $units,
            'hand_hygiene' => $audits,
            'bundles' => $bundles,
            'exposures' => $exposures,
            'cleaning' => $cleaning,
            'antimicrobials' => $antimicrobials,
            'lines' => $lines,
            'methodology' => [
                'Line infection rate: verified line-associated bloodstream infection signals divided by central line-days, split by birth weight band (under 1000 g, 1000-1500 g, over 1500 g).',
                'Hand hygiene: compliant moments divided by observed moments from direct observation audits.',
                'Bundle compliance: checklist items passed divided by items checked.',
                'Antimicrobial days: therapy days per 1000 patient-days.',
                'Ventilator event signals: screen from inspired oxygen and mean airway pressure per 1000 ventilator-days. A person decides what the change means.',
                'A signal is not an infection. Every signal is reviewed by a person before it becomes a verified event.',
            ],
        ]);
    }

    public function storeHandHygiene(): void
    {
        $nicuId = Http::intInput('nicu_id');
        $this->requireUnit($nicuId);
        $auditDate = (string) Http::input('audit_date', '');
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $auditDate) !== 1) {
            Http::error('The audit date must use the format YYYY-MM-DD.', 422);
            return;
        }
        $observed = Http::intInput('moments_observed');
        $compliant = Http::intInput('moments_compliant');
        if ($observed < 1 || $observed > 500) {
            Http::error('Observed moments must be between 1 and 500.', 422);
            return;
        }
        if ($compliant < 0 || $compliant > $observed) {
            Http::error('Compliant moments must be between 0 and the observed moments.', 422);
            return;
        }
        $shift = (string) Http::input('shift', 'day');
        if (!in_array($shift, ['day', 'evening', 'night'], true)) {
            Http::error('Shift must be day, evening or night.', 422);
            return;
        }
        $id = Database::insert(
            'INSERT INTO hand_hygiene_audits (nicu_id, audit_date, shift, staff_role, moments_observed, moments_compliant, auditor_id, notes)
             VALUES (?,?,?,?,?,?,?,?)',
            [
                $nicuId, $auditDate, $shift, (string) Http::input('staff_role', 'nurse'),
                $observed, $compliant, (int) Http::$user['id'], (string) Http::input('notes', ''),
            ]
        );
        AuditLogger::log('prevention.hand_hygiene_created', 'hand_hygiene_audit', (string) $id);
        Http::json(['message' => 'Hand hygiene audit saved.', 'id' => $id], 201);
    }

    public function storeBundle(): void
    {
        $admissionId = Http::intInput('admission_id');
        $admission = Database::one('SELECT id, nicu_id FROM admissions WHERE id = ?', [$admissionId]);
        if ($admission === null) {
            Http::error('The admission does not exist.', 422);
            return;
        }
        $type = (string) Http::input('bundle_type', '');
        if (!in_array($type, ['central_line_insertion', 'central_line_maintenance', 'ventilator'], true)) {
            Http::error('Choose a valid bundle type.', 422);
            return;
        }
        $checkedOn = (string) Http::input('checked_on', '');
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $checkedOn) !== 1) {
            Http::error('The check date must use the format YYYY-MM-DD.', 422);
            return;
        }
        $items = Http::input('items');
        if (!is_array($items) || $items === []) {
            Http::error('Choose at least one checklist item.', 422);
            return;
        }
        $checklist = [];
        foreach ($items as $key => $value) {
            $checklist[(string) $key] = (bool) $value;
        }
        $total = count($checklist);
        $passed = count(array_filter($checklist));
        $id = Database::insert(
            'INSERT INTO bundle_checks (nicu_id, admission_id, bundle_type, checked_on, checklist_json, items_total, items_passed, passed, checked_by, notes)
             VALUES (?,?,?,?,?,?,?,?,?,?)',
            [
                (int) $admission['nicu_id'], $admissionId, $type, $checkedOn,
                json_encode($checklist, JSON_UNESCAPED_SLASHES), $total, $passed,
                $passed === $total ? 1 : 0, (int) Http::$user['id'], (string) Http::input('notes', ''),
            ]
        );
        AuditLogger::log('prevention.bundle_check_created', 'bundle_check', (string) $id, ['passed' => $passed, 'total' => $total]);
        Http::json(['message' => 'Care bundle check saved.', 'id' => $id, 'items_passed' => $passed, 'items_total' => $total], 201);
    }

    public function storeCleaning(): void
    {
        $nicuId = Http::intInput('nicu_id');
        $this->requireUnit($nicuId);
        $auditDate = (string) Http::input('audit_date', '');
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $auditDate) !== 1) {
            Http::error('The audit date must use the format YYYY-MM-DD.', 422);
            return;
        }
        $checked = Http::intInput('items_checked');
        $passed = Http::intInput('items_passed');
        if ($checked < 1 || $checked > 200) {
            Http::error('Items checked must be between 1 and 200.', 422);
            return;
        }
        if ($passed < 0 || $passed > $checked) {
            Http::error('Items passed must be between 0 and the items checked.', 422);
            return;
        }
        $area = trim((string) Http::input('area', ''));
        if ($area === '') {
            Http::error('The area is required.', 422);
            return;
        }
        $id = Database::insert(
            'INSERT INTO cleaning_audits (nicu_id, area, audit_date, items_checked, items_passed, issues, auditor_id)
             VALUES (?,?,?,?,?,?,?)',
            [$nicuId, $area, $auditDate, $checked, $passed, (string) Http::input('issues', ''), (int) Http::$user['id']]
        );
        AuditLogger::log('prevention.cleaning_audit_created', 'cleaning_audit', (string) $id);
        Http::json(['message' => 'Cleaning audit saved.', 'id' => $id], 201);
    }

    public function storeExposure(): void
    {
        $nicuId = Http::intInput('nicu_id');
        $this->requireUnit($nicuId);
        $pathogen = trim((string) Http::input('pathogen', ''));
        if ($pathogen === '') {
            Http::error('The pathogen is required.', 422);
            return;
        }
        $type = (string) Http::input('exposure_type', 'patient');
        if (!in_array($type, ['patient', 'staff', 'visitor'], true)) {
            Http::error('Exposure type must be patient, staff or visitor.', 422);
            return;
        }
        $exposedOn = (string) Http::input('exposed_on', '');
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $exposedOn) !== 1) {
            Http::error('The exposure date must use the format YYYY-MM-DD.', 422);
            return;
        }
        $admissionId = Http::intInput('admission_id') ?: null;
        if ($admissionId !== null && Database::scalar('SELECT 1 FROM admissions WHERE id = ?', [$admissionId]) === null) {
            Http::error('The admission does not exist.', 422);
            return;
        }
        $isolation = filter_var(Http::input('isolation_started', false), FILTER_VALIDATE_BOOL);
        $id = Database::insert(
            'INSERT INTO exposure_events (nicu_id, admission_id, pathogen, exposure_type, exposed_on, isolation_started, isolation_type, notes, reported_by)
             VALUES (?,?,?,?,?,?,?,?,?)',
            [
                $nicuId, $admissionId, $pathogen, $type, $exposedOn . ' 00:00:00', $isolation ? 1 : 0,
                $isolation ? (string) Http::input('isolation_type', 'contact') : null,
                (string) Http::input('notes', ''), (int) Http::$user['id'],
            ]
        );
        AuditLogger::log('prevention.exposure_created', 'exposure_event', (string) $id, ['pathogen' => $pathogen]);
        Http::json(['message' => 'Exposure recorded.', 'id' => $id], 201);
    }

    public function updateExposureIsolation(string $id): void
    {
        $exposure = Database::one('SELECT * FROM exposure_events WHERE id = ?', [(int) $id]);
        if ($exposure === null) {
            Http::error('Exposure not found.', 404);
            return;
        }
        $isolation = filter_var(Http::input('isolation_started', true), FILTER_VALIDATE_BOOL);
        $type = (string) Http::input('isolation_type', $exposure['isolation_type'] ?? 'contact');
        if (!in_array($type, ['contact', 'droplet', 'airborne'], true)) {
            Http::error('Isolation type must be contact, droplet or airborne.', 422);
            return;
        }
        Database::query(
            'UPDATE exposure_events SET isolation_started = ?, isolation_type = ? WHERE id = ?',
            [$isolation ? 1 : 0, $isolation ? $type : null, (int) $id]
        );
        AuditLogger::log('prevention.exposure_isolation_updated', 'exposure_event', (string) $id, ['isolation' => $isolation]);
        Http::json(['message' => 'Isolation status updated.']);
    }

    public function storeAntimicrobial(): void
    {
        $admissionId = Http::intInput('admission_id');
        if (Database::scalar('SELECT 1 FROM admissions WHERE id = ?', [$admissionId]) === null) {
            Http::error('The admission does not exist.', 422);
            return;
        }
        $drug = trim((string) Http::input('drug_name', ''));
        if ($drug === '') {
            Http::error('The drug name is required.', 422);
            return;
        }
        $startedOn = (string) Http::input('started_on', '');
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $startedOn) !== 1) {
            Http::error('The start date must use the format YYYY-MM-DD.', 422);
            return;
        }
        $endedOn = (string) Http::input('ended_on', '');
        if ($endedOn !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $endedOn) !== 1) {
            Http::error('The end date must use the format YYYY-MM-DD.', 422);
            return;
        }
        if ($endedOn !== '' && $endedOn < $startedOn) {
            Http::error('The end date cannot be before the start date.', 422);
            return;
        }
        $id = Database::insert(
            'INSERT INTO antimicrobial_use (admission_id, drug_name, started_on, ended_on, indication, created_by)
             VALUES (?,?,?,?,?,?)',
            [$admissionId, $drug, $startedOn, $endedOn !== '' ? $endedOn : null, (string) Http::input('indication', ''), (int) Http::$user['id']]
        );
        AuditLogger::log('prevention.antimicrobial_created', 'antimicrobial_use', (string) $id);
        Http::json(['message' => 'Antimicrobial course saved.', 'id' => $id], 201);
    }

    public function reviewLine(string $id): void
    {
        $line = Database::one('SELECT * FROM device_records WHERE id = ?', [(int) $id]);
        if ($line === null) {
            Http::error('Device not found.', 404);
            return;
        }
        Database::query('UPDATE device_records SET necessity_reviewed_at = ? WHERE id = ?', [gmdate('Y-m-d H:i:s'), (int) $id]);
        AuditLogger::log('prevention.line_reviewed', 'device_record', (string) $id);
        Http::json(['message' => 'Line need reviewed.']);
    }

    private function requireUnit(int $nicuId): void
    {
        if (Database::scalar('SELECT 1 FROM nicu_units WHERE id = ?', [$nicuId]) === null) {
            Http::error('The NICU unit does not exist.', 422);
        }
    }
}
