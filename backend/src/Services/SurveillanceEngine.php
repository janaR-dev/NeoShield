<?php
declare(strict_types=1);

namespace NeoShield\Services;

use NeoShield\Core\Database;
use NeoShield\Core\Http;

/**
 * Rule-based surveillance engine.
 *
 * It turns raw data (labs, observations, devices, incidents, managed actions)
 * into surveillance SIGNALS and reviewable ALERTS. It never verifies an event
 * and never diagnoses a patient. Rules are loaded from the surveillance_rules
 * table so authorised staff can change thresholds without a code change.
 */
final class SurveillanceEngine
{
    public function run(?int $nicuId = null): array
    {
        $rules = Database::all('SELECT * FROM surveillance_rules WHERE is_active = 1 ORDER BY id');
        $created = [];
        $skipped = 0;

        foreach ($rules as $rule) {
            $config = json_decode((string) $rule['config_json'], true) ?: [];
            $events = match ($rule['code']) {
                'POS_CULTURE' => $this->positiveCulture($rule, $config, $nicuId),
                'CRP_RISE' => $this->crpRise($rule, $config, $nicuId),
                'FEVER_CLUSTER' => $this->feverCluster($rule, $config, $nicuId),
                'MISSING_LAB' => $this->missingLab($rule, $config, $nicuId),
                'CENTRAL_LINE' => $this->prolongedDevice($rule, $config, $nicuId),
                'INCIDENT_OPEN' => $this->openIncident($rule, $config, $nicuId),
                'UNIT_CULTURE_RATE' => $this->unitCultureRate($rule, $config, $nicuId),
                'OVERDUE_ACTION' => $this->overdueAction($rule, $config, $nicuId),
                'CLABSI' => $this->clabsi($rule, $config, $nicuId),
                'OUTBREAK_CLUSTER' => $this->outbreakCluster($rule, $config, $nicuId),
                'NEW_ORGANISM' => $this->newOrganism($rule, $config, $nicuId),
                'MDRO_NEW' => $this->newResistantOrganism($rule, $config, $nicuId),
                'HH_LOW' => $this->handHygieneLow($rule, $config, $nicuId),
                'LINE_NO_REVIEW' => $this->lineNecessityReview($rule, $config, $nicuId),
                'VAE_SCREEN' => $this->ventilatorEvent($rule, $config, $nicuId),
                'BUNDLE_GAP' => $this->bundleGap($rule, $config, $nicuId),
                'EXPOSURE_NO_ISOLATION' => $this->exposureWithoutIsolation($rule, $config, $nicuId),
                'CLEANING_GAP' => $this->cleaningGap($rule, $config, $nicuId),
                'ANTIBIOTIC_USE' => $this->antimicrobialUse($rule, $config, $nicuId),
                default => [],
            };
            foreach ($events as $event) {
                $result = $this->persist($rule, $event);
                if ($result === null) {
                    $skipped++;
                } else {
                    $created[] = $result;
                }
            }
        }

        return [
            'rules_evaluated' => count($rules),
            'signals_created' => count($created),
            'duplicates_skipped' => $skipped,
            'alerts' => $created,
        ];
    }

    /** Positive culture needing human review (only a signal, never a diagnosis). */
    private function positiveCulture(array $rule, array $config, ?int $nicuId): array
    {
        $days = (int) ($config['lookback_days'] ?? 14);
        $excludeOrganisms = array_map('strtolower', (array) ($config['exclude_organisms'] ?? []));
        $excludeReasons = array_map('strtolower', (array) ($config['exclude_reasons'] ?? []));
        $rows = Database::all(
            "SELECT t.id AS test_id, t.admission_id, t.specimen_type, t.test_type, t.collected_at,
                    o.name AS organism, a.nicu_id, a.reason
             FROM laboratory_tests t
             JOIN culture_isolates c ON c.test_id = t.id AND c.is_positive = 1
             LEFT JOIN organisms o ON o.id = c.organism_id
             JOIN admissions a ON a.id = t.admission_id
             WHERE t.status IN ('resulted','verified')
               AND t.collected_at >= datetime('now', ?)
               AND (? IS NULL OR a.nicu_id = ?)
             ORDER BY t.collected_at DESC",
            ['-' . $days . ' days', $nicuId, $nicuId]
        );

        $events = [];
        foreach ($rows as $row) {
            $organismKey = strtolower((string) ($row['organism'] ?? ''));
            $reasonKey = strtolower((string) ($row['reason'] ?? ''));
            if ($organismKey !== '' && in_array($organismKey, $excludeOrganisms, true)) {
                continue;
            }
            if ($reasonKey !== '' && in_array($reasonKey, $excludeReasons, true)) {
                continue;
            }
            $critical = in_array($row['specimen_type'], ['blood', 'csf'], true);
            $events[] = [
                'admission_id' => (int) $row['admission_id'],
                'nicu_id' => (int) $row['nicu_id'],
                'event_type' => 'positive_culture_review',
                'category' => 'laboratory',
                'severity' => $critical ? 'high' : 'medium',
                'priority' => $critical ? 1 : 2,
                'window_key' => substr((string) $row['collected_at'], 0, 10),
                'basis' => [
                    'test_id' => (int) $row['test_id'],
                    'specimen_type' => $row['specimen_type'],
                    'test_type' => $row['test_type'],
                    'organism' => $row['organism'],
                    'collected_at' => $row['collected_at'],
                ],
                'explanation' => sprintf(
                    'A positive %s culture (%s) was recorded on %s. This is a laboratory finding that needs human review. It is not a confirmed healthcare-associated infection.',
                    $row['specimen_type'],
                    $row['organism'] ?? 'organism not identified',
                    substr((string) $row['collected_at'], 0, 10)
                ),
            ];
        }
        return $events;
    }

    /** CRP rise against the previous result. */
    private function crpRise(array $rule, array $config, ?int $nicuId): array
    {
        $analyte = (string) ($config['analyte'] ?? 'CRP');
        $threshold = (float) ($config['threshold'] ?? 20);
        $ratio = (float) ($config['ratio'] ?? 2);
        $days = (int) ($config['window_days'] ?? 7);

        $rows = Database::all(
            "SELECT r.value, r.test_id, t.admission_id, t.collected_at, a.nicu_id
             FROM laboratory_results r
             JOIN laboratory_tests t ON t.id = r.test_id
             JOIN admissions a ON a.id = t.admission_id
             WHERE upper(r.analyte) = upper(?)
               AND t.collected_at >= datetime('now', ?)
               AND (? IS NULL OR a.nicu_id = ?)
             ORDER BY t.admission_id, t.collected_at DESC",
            [$analyte, '-' . $days . ' days', $nicuId, $nicuId]
        );

        $byAdmission = [];
        foreach ($rows as $row) {
            if (!is_numeric($row['value'])) {
                continue;
            }
            $byAdmission[(int) $row['admission_id']][] = $row;
        }

        $events = [];
        foreach ($byAdmission as $admissionId => $list) {
            if (count($list) < 2) {
                continue;
            }
            $latest = (float) $list[0]['value'];
            $previous = (float) $list[1]['value'];
            if ($latest < $threshold || $previous <= 0 || ($latest / $previous) < $ratio) {
                continue;
            }
            $events[] = [
                'admission_id' => $admissionId,
                'nicu_id' => (int) $list[0]['nicu_id'],
                'event_type' => 'inflammatory_marker_rise',
                'category' => 'laboratory',
                'severity' => 'medium',
                'priority' => 2,
                'window_key' => substr((string) $list[0]['collected_at'], 0, 10),
                'basis' => [
                    'analyte' => $analyte,
                    'latest_value' => $latest,
                    'previous_value' => $previous,
                    'ratio' => round($latest / $previous, 2),
                    'latest_at' => $list[0]['collected_at'],
                ],
                'explanation' => sprintf(
                    '%s rose from %s to %s (%sx) by %s. A rise can have several causes and needs clinical review.',
                    $analyte,
                    rtrim(rtrim(number_format($previous, 2), '0'), '.'),
                    rtrim(rtrim(number_format($latest, 2), '0'), '.'),
                    number_format($latest / $previous, 1),
                    substr((string) $list[0]['collected_at'], 0, 10)
                ),
            ];
        }
        return $events;
    }

    /** Two or more high temperature readings inside the configured window. */
    private function feverCluster(array $rule, array $config, ?int $nicuId): array
    {
        $temp = (float) ($config['threshold_temp'] ?? 38.0);
        $hours = (int) ($config['hours'] ?? 24);
        $minCount = (int) ($config['min_count'] ?? 2);

        $rows = Database::all(
            "SELECT o.admission_id, o.temperature_c, o.recorded_at, a.nicu_id
             FROM clinical_observations o
             JOIN admissions a ON a.id = o.admission_id
             WHERE o.temperature_c >= ?
               AND o.recorded_at >= datetime('now', ?)
               AND (? IS NULL OR a.nicu_id = ?)
             ORDER BY o.recorded_at DESC",
            [$temp, '-' . $hours . ' hours', $nicuId, $nicuId]
        );

        $byAdmission = [];
        foreach ($rows as $row) {
            $byAdmission[(int) $row['admission_id']][] = $row;
        }
        $events = [];
        foreach ($byAdmission as $admissionId => $list) {
            if (count($list) < $minCount) {
                continue;
            }
            $events[] = [
                'admission_id' => $admissionId,
                'nicu_id' => (int) $list[0]['nicu_id'],
                'event_type' => 'temperature_signal',
                'category' => 'clinical',
                'severity' => 'medium',
                'priority' => 2,
                'window_key' => substr((string) $list[0]['recorded_at'], 0, 10),
                'basis' => [
                    'readings' => count($list),
                    'threshold_c' => $temp,
                    'window_hours' => $hours,
                    'latest_at' => $list[0]['recorded_at'],
                ],
                'explanation' => sprintf(
                    '%d temperature readings at or above %s C were recorded in the last %d hours. This supports review of the clinical picture; it is not a diagnosis.',
                    count($list),
                    rtrim(rtrim(number_format($temp, 1), '0'), '.'),
                    $hours
                ),
            ];
        }
        return $events;
    }

    /** Active admission with no laboratory result for the configured period. */
    private function missingLab(array $rule, array $config, ?int $nicuId): array
    {
        $days = (int) ($config['days'] ?? 2);
        $rows = Database::all(
            "SELECT a.id AS admission_id, a.nicu_id, a.admitted_at, p.patient_code
             FROM admissions a
             JOIN patients p ON p.id = a.patient_id
             WHERE a.status = 'active'
               AND a.admitted_at <= datetime('now', ?)
               AND (? IS NULL OR a.nicu_id = ?)
               AND NOT EXISTS (
                   SELECT 1 FROM laboratory_tests t
                   WHERE t.admission_id = a.id AND t.collected_at >= datetime('now', ?)
               )",
            ['-' . $days . ' days', $nicuId, $nicuId, '-' . $days . ' days']
        );
        $events = [];
        foreach ($rows as $row) {
            $events[] = [
                'admission_id' => (int) $row['admission_id'],
                'nicu_id' => (int) $row['nicu_id'],
                'event_type' => 'missing_laboratory_data',
                'category' => 'data_quality',
                'severity' => 'low',
                'priority' => 3,
                'window_key' => gmdate('Y-m-d'),
                'basis' => ['days_without_lab' => $days, 'patient_code' => $row['patient_code']],
                'explanation' => sprintf(
                    '%s has no laboratory record in the last %d days. The surveillance record is incomplete, so indicators for this admission cannot be calculated.',
                    $row['patient_code'],
                    $days
                ),
            ];
        }
        return $events;
    }

    /** Device in place longer than the configured period without a surveillance event. */
    private function prolongedDevice(array $rule, array $config, ?int $nicuId): array
    {
        $device = (string) ($config['device'] ?? 'central_line');
        $maxDays = (int) ($config['max_days'] ?? 7);
        $rows = Database::all(
            "SELECT d.id AS device_id, d.admission_id, d.started_at, a.nicu_id, p.patient_code
             FROM device_records d
             JOIN admissions a ON a.id = d.admission_id
             JOIN patients p ON p.id = a.patient_id
             WHERE d.device_type = ?
               AND d.ended_at IS NULL
               AND d.started_at <= datetime('now', ?)
               AND (? IS NULL OR a.nicu_id = ?)",
            [$device, '-' . $maxDays . ' days', $nicuId, $nicuId]
        );
        $events = [];
        foreach ($rows as $row) {
            $days = (int) floor((time() - strtotime((string) $row['started_at'])) / 86400);
            $events[] = [
                'admission_id' => (int) $row['admission_id'],
                'nicu_id' => (int) $row['nicu_id'],
                'event_type' => 'device_days_review',
                'category' => 'device',
                'severity' => $days >= $maxDays * 2 ? 'high' : 'medium',
                'priority' => 2,
                'window_key' => substr((string) $row['started_at'], 0, 10),
                'basis' => ['device' => $device, 'device_days' => $days, 'started_at' => $row['started_at']],
                'explanation' => sprintf(
                    '%s has had a %s for %d days. Review the need for the device and the device-day surveillance record.',
                    $row['patient_code'],
                    str_replace('_', ' ', $device),
                    $days
                ),
            ];
        }
        return $events;
    }

    /** Open incident report older than the configured period. */
    private function openIncident(array $rule, array $config, ?int $nicuId): array
    {
        $hours = (int) ($config['hours'] ?? 72);
        $rows = Database::all(
            "SELECT i.id, i.admission_id, i.nicu_id, i.category, i.reported_at, i.severity
             FROM incident_reports i
             WHERE i.status = 'open'
               AND i.reported_at <= datetime('now', ?)
               AND (? IS NULL OR i.nicu_id = ?)",
            ['-' . $hours . ' hours', $nicuId, $nicuId]
        );
        $events = [];
        foreach ($rows as $row) {
            $events[] = [
                'admission_id' => $row['admission_id'] !== null ? (int) $row['admission_id'] : null,
                'nicu_id' => (int) $row['nicu_id'],
                'event_type' => 'incident_without_investigation',
                'category' => 'incident',
                'severity' => $row['severity'] === 'high' ? 'high' : 'medium',
                'priority' => 2,
                'window_key' => substr((string) $row['reported_at'], 0, 10),
                'basis' => ['incident_id' => (int) $row['id'], 'reported_at' => $row['reported_at']],
                'explanation' => sprintf(
                    'Incident report #%d (%s) reported on %s is still open. Open the investigation and document the finding.',
                    (int) $row['id'],
                    $row['category'],
                    substr((string) $row['reported_at'], 0, 10)
                ),
            ];
        }
        return $events;
    }

    /** Unit-level positive culture rate per 1000 patient-days. */
    private function unitCultureRate(array $rule, array $config, ?int $nicuId): array
    {
        $days = (int) ($config['days'] ?? 14);
        $threshold = (float) ($config['threshold_per_1000_patient_days'] ?? 6);
        $minDenominator = (float) ($config['min_patient_days'] ?? 10);

        $units = Database::all('SELECT id, code, name FROM nicu_units WHERE (? IS NULL OR id = ?)', [$nicuId, $nicuId]);
        $events = [];
        foreach ($units as $unit) {
            $numerators = Database::one(
                "SELECT COUNT(DISTINCT t.admission_id) AS n
                 FROM laboratory_tests t
                 JOIN culture_isolates c ON c.test_id = t.id AND c.is_positive = 1
                 JOIN admissions a ON a.id = t.admission_id
                 WHERE a.nicu_id = ? AND t.collected_at >= datetime('now', ?)",
                [(int) $unit['id'], '-' . $days . ' days']
            );
            $numerator = (int) ($numerators['n'] ?? 0);
            if ($numerator === 0) {
                continue;
            }
            $patientDays = $this->patientDays((int) $unit['id'], $days);
            if ($patientDays <= 0) {
                continue;
            }
            $rate = round(($numerator / $patientDays) * 1000, 2);
            if ($patientDays < $minDenominator || $rate <= $threshold) {
                continue;
            }
            $events[] = [
                'admission_id' => null,
                'nicu_id' => (int) $unit['id'],
                'event_type' => 'unit_culture_rate_above_threshold',
                'category' => 'aggregate',
                'severity' => 'high',
                'priority' => 1,
                'window_key' => gmdate('Y-m-d'),
                'basis' => [
                    'window_days' => $days,
                    'positive_admissions' => $numerator,
                    'patient_days' => $patientDays,
                    'rate_per_1000_patient_days' => $rate,
                    'threshold' => $threshold,
                ],
                'explanation' => sprintf(
                    '%s: %d admissions with a positive culture in %d days against %.1f patient-days gives %s per 1000 patient-days (threshold %s). Review unit-level data completeness and IPC practice.',
                    $unit['name'],
                    $numerator,
                    $days,
                    $patientDays,
                    number_format($rate, 2),
                    number_format($threshold, 1)
                ),
            ];
        }
        return $events;
    }

    /** Corrective action past its due date. */
    private function overdueAction(array $rule, array $config, ?int $nicuId): array
    {
        $graceDays = (int) ($config['grace_days'] ?? 0);
        $rows = Database::all(
            "SELECT ca.id, ca.description, ca.due_date, ca.investigation_id, i.title, a.id AS nicu_id
             FROM corrective_actions ca
             JOIN investigations i ON i.id = ca.investigation_id
             LEFT JOIN alerts al ON al.id = i.alert_id
             LEFT JOIN nicu_units a ON a.id = al.nicu_id
             WHERE ca.status IN ('pending','in_progress')
               AND ca.due_date IS NOT NULL
               AND ca.due_date < datetime('now', ?)
               AND (? IS NULL OR a.id = ?)",
            ['-' . $graceDays . ' days', $nicuId, $nicuId]
        );
        $events = [];
        foreach ($rows as $row) {
            if ($row['nicu_id'] === null) {
                continue;
            }
            $events[] = [
                'admission_id' => null,
                'nicu_id' => (int) $row['nicu_id'],
                'event_type' => 'corrective_action_overdue',
                'category' => 'corrective_action',
                'severity' => 'medium',
                'priority' => 2,
                'window_key' => (string) $row['due_date'],
                'basis' => ['action_id' => (int) $row['id'], 'due_date' => $row['due_date'], 'investigation_id' => (int) $row['investigation_id']],
                'explanation' => sprintf(
                    'Corrective action #%d "%s" was due on %s and is not complete. Review the progress with the owner.',
                    (int) $row['id'],
                    $row['description'],
                    $row['due_date']
                ),
            ];
        }
        return $events;
    }

    /** CLABSI: a positive blood culture while a central line was in place. */
    private function clabsi(array $rule, array $config, ?int $nicuId): array
    {
        $days = (int) ($config['lookback_days'] ?? 14);
        $minLineDays = (float) ($config['min_line_days'] ?? 2);
        $rows = Database::all(
            "SELECT t.id AS test_id, t.admission_id, t.collected_at, o.name AS organism, a.nicu_id,
                    p.patient_code, p.birth_weight_g, MIN(d.started_at) AS line_started
             FROM laboratory_tests t
             JOIN culture_isolates c ON c.test_id = t.id AND c.is_positive = 1
             JOIN admissions a ON a.id = t.admission_id
             JOIN patients p ON p.id = a.patient_id
             JOIN device_records d ON d.admission_id = t.admission_id AND d.device_type = 'central_line'
                  AND d.started_at <= t.collected_at
                  AND (d.ended_at IS NULL OR d.ended_at >= t.collected_at)
             LEFT JOIN organisms o ON o.id = c.organism_id
             WHERE t.specimen_type = 'blood' AND t.status IN ('resulted','verified')
               AND t.collected_at >= datetime('now', ?)
               AND (? IS NULL OR a.nicu_id = ?)
             GROUP BY t.id
             ORDER BY t.collected_at DESC",
            ['-' . $days . ' days', $nicuId, $nicuId]
        );
        $events = [];
        foreach ($rows as $row) {
            $lineDays = round((strtotime((string) $row['collected_at']) - strtotime((string) $row['line_started'])) / 86400, 1);
            if ($lineDays < $minLineDays) {
                continue;
            }
            $weight = $row['birth_weight_g'] !== null ? (int) $row['birth_weight_g'] : null;
            $band = $weight === null ? 'unknown' : ($weight < 1000 ? 'under_1000g' : ($weight <= 1500 ? '1000_1500g' : 'over_1500g'));
            $events[] = [
                'admission_id' => (int) $row['admission_id'],
                'nicu_id' => (int) $row['nicu_id'],
                'event_type' => 'central_line_infection_review',
                'category' => 'device',
                'severity' => 'high',
                'priority' => 1,
                'window_key' => substr((string) $row['collected_at'], 0, 10),
                'basis' => [
                    'test_id' => (int) $row['test_id'],
                    'organism' => $row['organism'],
                    'collected_at' => $row['collected_at'],
                    'line_started_at' => $row['line_started'],
                    'line_days' => $lineDays,
                    'birth_weight_g' => $weight,
                    'birth_weight_band' => $band,
                ],
                'explanation' => sprintf(
                    'A positive blood culture (%s) was recorded on %s for %s, with a central line in place for %s days. This meets the line-infection definition for review. It is not a confirmed infection until a person reviews it.',
                    $row['organism'] ?? 'organism not identified',
                    substr((string) $row['collected_at'], 0, 10),
                    $row['patient_code'],
                    rtrim(rtrim(number_format($lineDays, 1), '0'), '.')
                ),
            ];
        }
        return $events;
    }

    /** Same organism in several infants in one unit inside the window. */
    private function outbreakCluster(array $rule, array $config, ?int $nicuId): array
    {
        $days = (int) ($config['days'] ?? 14);
        $minPatients = (int) ($config['min_patients'] ?? 2);
        $ignore = array_map('strtolower', (array) ($config['ignore_organisms'] ?? []));
        $rows = Database::all(
            "SELECT a.nicu_id, o.name AS organism, COUNT(DISTINCT a.id) AS patients,
                    MIN(t.collected_at) AS first_at, MAX(t.collected_at) AS last_at,
                    GROUP_CONCAT(DISTINCT p.patient_code) AS patient_codes
             FROM laboratory_tests t
             JOIN culture_isolates c ON c.test_id = t.id AND c.is_positive = 1
             JOIN organisms o ON o.id = c.organism_id
             JOIN admissions a ON a.id = t.admission_id
             JOIN patients p ON p.id = a.patient_id
             WHERE t.status IN ('resulted','verified')
               AND t.collected_at >= datetime('now', ?)
               AND (? IS NULL OR a.nicu_id = ?)
             GROUP BY a.nicu_id, o.name
             ORDER BY patients DESC",
            ['-' . $days . ' days', $nicuId, $nicuId]
        );
        $unitNames = $this->unitNames();
        $events = [];
        foreach ($rows as $row) {
            if ((int) $row['patients'] < $minPatients) {
                continue;
            }
            if (in_array(strtolower((string) $row['organism']), $ignore, true)) {
                continue;
            }
            $events[] = [
                'admission_id' => null,
                'nicu_id' => (int) $row['nicu_id'],
                'event_type' => 'organism_cluster',
                'category' => 'aggregate',
                'severity' => 'high',
                'priority' => 1,
                'window_key' => 'cluster:' . gmdate('o-\\WW', strtotime((string) $row['last_at'])),
                'basis' => [
                    'organism' => $row['organism'],
                    'patients' => (int) $row['patients'],
                    'patient_codes' => $row['patient_codes'],
                    'window_days' => $days,
                    'first_at' => $row['first_at'],
                    'last_at' => $row['last_at'],
                ],
                'explanation' => sprintf(
                    '%s: %s was found in %d different infants inside %d days (%s). A cluster can point to a shared source. Review cohorting, hand hygiene and shared equipment now; it is not proof of an outbreak.',
                    $unitNames[(int) $row['nicu_id']] ?? 'Unit',
                    $row['organism'],
                    (int) $row['patients'],
                    $days,
                    (string) ($row['patient_codes'] ?? '')
                ),
            ];
        }
        return $events;
    }

    /** An organism that the unit has not recorded in the baseline period. */
    private function newOrganism(array $rule, array $config, ?int $nicuId): array
    {
        $recentDays = (int) ($config['recent_days'] ?? 30);
        $baselineDays = (int) ($config['baseline_days'] ?? 365);
        $rows = Database::all(
            "SELECT a.nicu_id, o.name AS organism, MIN(t.collected_at) AS first_at, COUNT(DISTINCT a.id) AS patients
             FROM laboratory_tests t
             JOIN culture_isolates c ON c.test_id = t.id AND c.is_positive = 1
             JOIN organisms o ON o.id = c.organism_id
             JOIN admissions a ON a.id = t.admission_id
             WHERE t.status IN ('resulted','verified')
               AND t.collected_at >= datetime('now', ?)
               AND (? IS NULL OR a.nicu_id = ?)
             GROUP BY a.nicu_id, o.name",
            ['-' . $recentDays . ' days', $nicuId, $nicuId]
        );
        $unitNames = $this->unitNames();
        $events = [];
        foreach ($rows as $row) {
            $prior = (int) Database::scalar(
                "SELECT COUNT(*) FROM laboratory_tests t
                 JOIN culture_isolates c ON c.test_id = t.id AND c.is_positive = 1
                 JOIN organisms o ON o.id = c.organism_id
                 JOIN admissions a ON a.id = t.admission_id
                 WHERE a.nicu_id = ? AND o.name = ?
                   AND t.collected_at < datetime('now', ?)
                   AND t.collected_at >= datetime('now', ?)",
                [(int) $row['nicu_id'], $row['organism'], '-' . $recentDays . ' days', '-' . $baselineDays . ' days']
            );
            if ($prior > 0) {
                continue;
            }
            $events[] = [
                'admission_id' => null,
                'nicu_id' => (int) $row['nicu_id'],
                'event_type' => 'organism_new_to_unit',
                'category' => 'aggregate',
                'severity' => 'high',
                'priority' => 1,
                'window_key' => 'new:' . gmdate('Y-m', strtotime((string) $row['first_at'])),
                'basis' => [
                    'organism' => $row['organism'],
                    'first_at' => $row['first_at'],
                    'patients' => (int) $row['patients'],
                    'baseline_days' => $baselineDays,
                ],
                'explanation' => sprintf(
                    '%s: %s was not recorded in this unit in the last %d days, and it now appears in %d infant(s). Check the laboratory record and review possible introduction. It needs human review.',
                    $unitNames[(int) $row['nicu_id']] ?? 'Unit',
                    $row['organism'],
                    $baselineDays,
                    (int) $row['patients']
                ),
            ];
        }
        return $events;
    }

    /** A resistant isolate that is new for this admission. */
    private function newResistantOrganism(array $rule, array $config, ?int $nicuId): array
    {
        $days = (int) ($config['days'] ?? 7);
        $rows = Database::all(
            "SELECT c.id AS isolate_id, t.id AS test_id, t.admission_id, t.collected_at, o.name AS organism,
                    a.nicu_id, p.patient_code
             FROM culture_isolates c
             JOIN laboratory_tests t ON t.id = c.test_id
             JOIN organisms o ON o.id = c.organism_id
             JOIN admissions a ON a.id = t.admission_id
             JOIN patients p ON p.id = a.patient_id
             WHERE c.is_mdro = 1
               AND t.collected_at >= datetime('now', ?)
               AND (? IS NULL OR a.nicu_id = ?)
             ORDER BY t.collected_at DESC",
            ['-' . $days . ' days', $nicuId, $nicuId]
        );
        $events = [];
        foreach ($rows as $row) {
            $earlier = (int) Database::scalar(
                "SELECT COUNT(*) FROM culture_isolates c2
                 JOIN laboratory_tests t2 ON t2.id = c2.test_id
                 WHERE c2.is_mdro = 1 AND t2.admission_id = ? AND c2.organism_id = (SELECT organism_id FROM culture_isolates WHERE id = ?)
                   AND t2.collected_at < ?",
                [(int) $row['admission_id'], (int) $row['isolate_id'], $row['collected_at']]
            );
            if ($earlier > 0) {
                continue;
            }
            $events[] = [
                'admission_id' => (int) $row['admission_id'],
                'nicu_id' => (int) $row['nicu_id'],
                'event_type' => 'resistant_organism_new',
                'category' => 'laboratory',
                'severity' => 'high',
                'priority' => 1,
                'window_key' => substr((string) $row['collected_at'], 0, 10) . ':m' . (int) $row['isolate_id'],
                'basis' => [
                    'isolate_id' => (int) $row['isolate_id'],
                    'test_id' => (int) $row['test_id'],
                    'organism' => $row['organism'],
                    'collected_at' => $row['collected_at'],
                ],
                'explanation' => sprintf(
                    '%s: a multi-drug resistant isolate of %s was recorded on %s. Place the infant on the unit cohorting list and review contact precautions. This is a laboratory finding; a person decides the clinical meaning.',
                    $row['patient_code'],
                    $row['organism'],
                    substr((string) $row['collected_at'], 0, 10)
                ),
            ];
        }
        return $events;
    }

    /** Direct observation hand hygiene compliance below target. */
    private function handHygieneLow(array $rule, array $config, ?int $nicuId): array
    {
        $days = (int) ($config['days'] ?? 30);
        $threshold = (float) ($config['threshold_pct'] ?? 80);
        $minMoments = (int) ($config['min_moments'] ?? 20);
        $rows = Database::all(
            "SELECT h.nicu_id, SUM(h.moments_observed) AS observed, SUM(h.moments_compliant) AS compliant,
                    MAX(h.audit_date) AS last_audit
             FROM hand_hygiene_audits h
             WHERE h.audit_date >= date('now', ?) AND (? IS NULL OR h.nicu_id = ?)
             GROUP BY h.nicu_id",
            ['-' . $days . ' days', $nicuId, $nicuId]
        );
        $unitNames = $this->unitNames();
        $events = [];
        foreach ($rows as $row) {
            $observed = (int) $row['observed'];
            if ($observed < $minMoments) {
                continue;
            }
            $pct = round(((int) $row['compliant'] / $observed) * 100, 1);
            if ($pct >= $threshold) {
                continue;
            }
            $events[] = [
                'admission_id' => null,
                'nicu_id' => (int) $row['nicu_id'],
                'event_type' => 'hand_hygiene_below_target',
                'category' => 'prevention',
                'severity' => $pct < $threshold - 10 ? 'high' : 'medium',
                'priority' => 2,
                'window_key' => gmdate('Y-m'),
                'basis' => [
                    'observed_moments' => $observed,
                    'compliant_moments' => (int) $row['compliant'],
                    'compliance_pct' => $pct,
                    'threshold_pct' => $threshold,
                    'last_audit' => $row['last_audit'],
                ],
                'explanation' => sprintf(
                    '%s: hand hygiene compliance is %s%% over %d observed moments (target %s%%). Hand hygiene is the base of prevention. Review staffing, hand rub access and feedback with the unit.',
                    $unitNames[(int) $row['nicu_id']] ?? 'Unit',
                    number_format($pct, 1),
                    $observed,
                    number_format($threshold, 0)
                ),
            ];
        }
        return $events;
    }

    /** A central line without a documented need review. */
    private function lineNecessityReview(array $rule, array $config, ?int $nicuId): array
    {
        $hours = (int) ($config['hours'] ?? 24);
        $rows = Database::all(
            "SELECT d.id AS device_id, d.admission_id, d.started_at, d.necessity_reviewed_at,
                    a.nicu_id, p.patient_code
             FROM device_records d
             JOIN admissions a ON a.id = d.admission_id
             JOIN patients p ON p.id = a.patient_id
             WHERE d.device_type = 'central_line' AND d.ended_at IS NULL AND a.status = 'active'
               AND d.started_at <= datetime('now', ?)
               AND (d.necessity_reviewed_at IS NULL OR d.necessity_reviewed_at <= datetime('now', ?))
               AND (? IS NULL OR a.nicu_id = ?)",
            ['-' . $hours . ' hours', '-' . $hours . ' hours', $nicuId, $nicuId]
        );
        $events = [];
        foreach ($rows as $row) {
            $days = (int) floor((time() - strtotime((string) $row['started_at'])) / 86400);
            $events[] = [
                'admission_id' => (int) $row['admission_id'],
                'nicu_id' => (int) $row['nicu_id'],
                'event_type' => 'central_line_necessity_review',
                'category' => 'device',
                'severity' => 'medium',
                'priority' => 2,
                'window_key' => gmdate('Y-m-d'),
                'basis' => [
                    'device_id' => (int) $row['device_id'],
                    'line_days' => $days,
                    'started_at' => $row['started_at'],
                    'last_necessity_review' => $row['necessity_reviewed_at'],
                ],
                'explanation' => sprintf(
                    '%s has had a central line for %d days with no documented need review in the last %d hours. Early removal lowers line infection risk. Review the line in the round.',
                    $row['patient_code'],
                    $days,
                    $hours
                ),
            ];
        }
        return $events;
    }

    /** Ventilator event screen from inspired oxygen and mean airway pressure. */
    private function ventilatorEvent(array $rule, array $config, ?int $nicuId): array
    {
        $hours = (int) ($config['window_hours'] ?? 48);
        $fio2Rise = (float) ($config['fio2_rise'] ?? 15);
        $mapRise = (float) ($config['map_rise'] ?? 2);
        $rows = Database::all(
            "SELECT d.admission_id, a.nicu_id, p.patient_code
             FROM device_records d
             JOIN admissions a ON a.id = d.admission_id
             JOIN patients p ON p.id = a.patient_id
             WHERE d.device_type = 'ventilator' AND a.status = 'active'
               AND (d.ended_at IS NULL OR d.ended_at >= datetime('now', ?))
               AND (? IS NULL OR a.nicu_id = ?)
             GROUP BY d.admission_id",
            ['-' . $hours . ' hours', $nicuId, $nicuId]
        );
        $events = [];
        foreach ($rows as $row) {
            $observations = Database::all(
                "SELECT fio2, map_cmh2, recorded_at FROM clinical_observations
                 WHERE admission_id = ? AND recorded_at >= datetime('now', ?)
                   AND (fio2 IS NOT NULL OR map_cmh2 IS NOT NULL)
                 ORDER BY recorded_at ASC",
                [(int) $row['admission_id'], '-' . $hours . ' hours']
            );
            if (count($observations) < 2) {
                continue;
            }
            $half = max(1, (int) floor(count($observations) / 2));
            $older = array_slice($observations, 0, $half);
            $recent = array_slice($observations, $half);
            $olderFio2 = array_filter(array_column($older, 'fio2'), static fn ($v) => $v !== null);
            $recentFio2 = array_filter(array_column($recent, 'fio2'), static fn ($v) => $v !== null);
            $olderMap = array_filter(array_column($older, 'map_cmh2'), static fn ($v) => $v !== null);
            $recentMap = array_filter(array_column($recent, 'map_cmh2'), static fn ($v) => $v !== null);
            $fio2Delta = ($olderFio2 && $recentFio2) ? (max($recentFio2) - min($olderFio2)) : 0.0;
            $mapDelta = ($olderMap && $recentMap) ? (max($recentMap) - min($olderMap)) : 0.0;
            if ($fio2Delta < $fio2Rise && $mapDelta < $mapRise) {
                continue;
            }
            $events[] = [
                'admission_id' => (int) $row['admission_id'],
                'nicu_id' => (int) $row['nicu_id'],
                'event_type' => 'ventilator_event_screen',
                'category' => 'device',
                'severity' => 'medium',
                'priority' => 2,
                'window_key' => gmdate('Y-m-d'),
                'basis' => [
                    'fio2_rise_points' => round($fio2Delta, 1),
                    'map_rise_cmh2' => round($mapDelta, 1),
                    'readings' => count($observations),
                    'window_hours' => $hours,
                ],
                'explanation' => sprintf(
                    '%s: inspired oxygen rose by %s points and mean airway pressure by %s cmH2O while ventilated. This is a screen for a ventilator event, not a diagnosis. Review the respiratory record and device care.',
                    $row['patient_code'],
                    number_format($fio2Delta, 1),
                    number_format($mapDelta, 1)
                ),
            ];
        }
        return $events;
    }

    /** Missing or failed care bundle checks for an active device. */
    private function bundleGap(array $rule, array $config, ?int $nicuId): array
    {
        $days = (int) ($config['days'] ?? 7);
        $rows = Database::all(
            "SELECT d.id AS device_id, d.admission_id, d.device_type, d.started_at, a.nicu_id, p.patient_code
             FROM device_records d
             JOIN admissions a ON a.id = d.admission_id
             JOIN patients p ON p.id = a.patient_id
             WHERE d.device_type IN ('central_line','ventilator') AND d.ended_at IS NULL AND a.status = 'active'
               AND d.started_at <= datetime('now', '-2 days')
               AND (? IS NULL OR a.nicu_id = ?)",
            [$nicuId, $nicuId]
        );
        $events = [];
        foreach ($rows as $row) {
            $bundleType = $row['device_type'] === 'central_line' ? 'central_line_maintenance' : 'ventilator';
            $latest = Database::one(
                'SELECT checked_on, passed, items_passed, items_total FROM bundle_checks
                 WHERE admission_id = ? AND bundle_type = ? ORDER BY checked_on DESC, id DESC LIMIT 1',
                [(int) $row['admission_id'], $bundleType]
            );
            $missing = $latest === null || strtotime((string) $latest['checked_on']) < strtotime('-' . $days . ' days');
            $failed = !$missing && (int) $latest['passed'] === 0;
            if (!$missing && !$failed) {
                continue;
            }
            $events[] = [
                'admission_id' => (int) $row['admission_id'],
                'nicu_id' => (int) $row['nicu_id'],
                'event_type' => $missing ? 'bundle_check_missing' : 'bundle_check_failed',
                'category' => 'prevention',
                'severity' => 'medium',
                'priority' => 2,
                'window_key' => gmdate('Y-m-d') . ':' . $bundleType,
                'basis' => [
                    'device' => $row['device_type'],
                    'bundle_type' => $bundleType,
                    'last_check' => $latest['checked_on'] ?? null,
                    'items_passed' => $latest['items_passed'] ?? null,
                    'items_total' => $latest['items_total'] ?? null,
                ],
                'explanation' => $missing
                    ? sprintf(
                        '%s has a %s with no care bundle check in the last %d days. The bundle is the main control for this device. Complete the checklist with the shift team.',
                        $row['patient_code'],
                        str_replace('_', ' ', (string) $row['device_type']),
                        $days
                    )
                    : sprintf(
                        '%s: the last %s bundle check passed %d of %d items on %s. Review the failed items with the team.',
                        $row['patient_code'],
                        str_replace('_', ' ', (string) $row['device_type']),
                        (int) $latest['items_passed'],
                        (int) $latest['items_total'],
                        $latest['checked_on']
                    ),
            ];
        }
        return $events;
    }

    /** Exposure recorded without an isolation or cohorting step. */
    private function exposureWithoutIsolation(array $rule, array $config, ?int $nicuId): array
    {
        $hours = (int) ($config['hours'] ?? 12);
        $rows = Database::all(
            "SELECT e.id, e.admission_id, e.nicu_id, e.pathogen, e.exposed_on, e.exposure_type,
                    n.name AS unit_name, p.patient_code
             FROM exposure_events e
             JOIN nicu_units n ON n.id = e.nicu_id
             LEFT JOIN admissions a ON a.id = e.admission_id
             LEFT JOIN patients p ON p.id = a.patient_id
             WHERE e.isolation_started = 0
               AND e.exposed_on <= datetime('now', ?)
               AND (? IS NULL OR e.nicu_id = ?)
             ORDER BY e.exposed_on DESC",
            ['-' . $hours . ' hours', $nicuId, $nicuId]
        );
        $events = [];
        foreach ($rows as $row) {
            $events[] = [
                'admission_id' => $row['admission_id'] !== null ? (int) $row['admission_id'] : null,
                'nicu_id' => (int) $row['nicu_id'],
                'event_type' => 'exposure_without_isolation',
                'category' => 'prevention',
                'severity' => 'high',
                'priority' => 1,
                'window_key' => 'exposure:' . (int) $row['id'],
                'basis' => [
                    'exposure_id' => (int) $row['id'],
                    'pathogen' => $row['pathogen'],
                    'exposure_type' => $row['exposure_type'],
                    'exposed_on' => $row['exposed_on'],
                    'hours_to_isolate' => $hours,
                ],
                'explanation' => sprintf(
                    '%s: exposure to %s was recorded on %s with no isolation step after %d hours. Add contact, droplet or airborne precautions as the exposure plan requires.',
                    $row['patient_code'] ?? $row['unit_name'],
                    $row['pathogen'],
                    substr((string) $row['exposed_on'], 0, 10),
                    $hours
                ),
            ];
        }
        return $events;
    }

    /** Environmental cleaning audit gap or low pass rate. */
    private function cleaningGap(array $rule, array $config, ?int $nicuId): array
    {
        $days = (int) ($config['days'] ?? 7);
        $lowDays = (int) ($config['low_days'] ?? 30);
        $threshold = (float) ($config['threshold_pct'] ?? 90);
        $units = Database::all('SELECT id, name FROM nicu_units WHERE (? IS NULL OR id = ?)', [$nicuId, $nicuId]);
        $events = [];
        foreach ($units as $unit) {
            $lastAudit = Database::scalar('SELECT MAX(audit_date) FROM cleaning_audits WHERE nicu_id = ?', [(int) $unit['id']]);
            $summary = Database::one(
                "SELECT COUNT(*) AS audits, COALESCE(SUM(items_checked),0) AS checked, COALESCE(SUM(items_passed),0) AS passed
                 FROM cleaning_audits WHERE nicu_id = ? AND audit_date >= date('now', ?)",
                [(int) $unit['id'], '-' . $lowDays . ' days']
            );
            $checked = (int) ($summary['checked'] ?? 0);
            $missing = $lastAudit === null || strtotime((string) $lastAudit) < strtotime('-' . $days . ' days');
            $pct = $checked > 0 ? round(((int) $summary['passed'] / $checked) * 100, 1) : null;
            $low = $pct !== null && $pct < $threshold;
            if (!$missing && !$low) {
                continue;
            }
            $events[] = [
                'admission_id' => null,
                'nicu_id' => (int) $unit['id'],
                'event_type' => $missing ? 'cleaning_audit_missing' : 'cleaning_pass_rate_low',
                'category' => 'prevention',
                'severity' => 'medium',
                'priority' => 2,
                'window_key' => gmdate('Y-m'),
                'basis' => [
                    'last_audit' => $lastAudit,
                    'audits_in_window' => (int) ($summary['audits'] ?? 0),
                    'pass_rate_pct' => $pct,
                    'threshold_pct' => $threshold,
                ],
                'explanation' => $missing
                    ? sprintf('%s: no environmental cleaning audit in the last %d days. Cleaning of shared equipment and surfaces is part of prevention. Schedule an audit with the environment team.', $unit['name'], $days)
                    : sprintf('%s: cleaning pass rate is %s%% over the last %d days (target %s%%). Review the failed items with the cleaning team.', $unit['name'], number_format((float) $pct, 1), $lowDays, number_format($threshold, 0)),
            ];
        }
        return $events;
    }

    /** Antimicrobial days per 1000 patient-days above target. */
    private function antimicrobialUse(array $rule, array $config, ?int $nicuId): array
    {
        $days = (int) ($config['days'] ?? 30);
        $threshold = (float) ($config['threshold_per_1000_patient_days'] ?? 300);
        $minPatientDays = (float) ($config['min_patient_days'] ?? 10);
        $to = gmdate('Y-m-d');
        $from = gmdate('Y-m-d', strtotime('-' . $days . ' days'));
        $units = Database::all('SELECT id, name FROM nicu_units WHERE (? IS NULL OR id = ?)', [$nicuId, $nicuId]);
        $events = [];
        foreach ($units as $unit) {
            $courses = Database::all(
                "SELECT au.started_on, au.ended_on FROM antimicrobial_use au
                 JOIN admissions a ON a.id = au.admission_id
                 WHERE a.nicu_id = ? AND date(au.started_on) <= ?
                   AND (au.ended_on IS NULL OR date(au.ended_on) >= ?)",
                [(int) $unit['id'], $to, $from]
            );
            $windowStart = strtotime($from . ' 00:00:00');
            $windowEnd = strtotime($to . ' 23:59:59');
            $drugDays = 0.0;
            foreach ($courses as $course) {
                $start = max(strtotime((string) $course['started_on']), $windowStart);
                $end = min(strtotime((string) ($course['ended_on'] ?? $to)), $windowEnd);
                if ($end > $start) {
                    $drugDays += ($end - $start) / 86400;
                }
            }
            $patientDays = $this->patientDaysBetween((int) $unit['id'], $from, $to);
            if ($drugDays <= 0 || $patientDays < $minPatientDays) {
                continue;
            }
            $rate = round($drugDays / $patientDays * 1000, 1);
            if ($rate <= $threshold) {
                continue;
            }
            $events[] = [
                'admission_id' => null,
                'nicu_id' => (int) $unit['id'],
                'event_type' => 'antimicrobial_use_above_threshold',
                'category' => 'prevention',
                'severity' => 'medium',
                'priority' => 2,
                'window_key' => gmdate('Y-m'),
                'basis' => [
                    'antimicrobial_days' => round($drugDays, 1),
                    'patient_days' => $patientDays,
                    'rate_per_1000_patient_days' => $rate,
                    'threshold' => $threshold,
                    'window_days' => $days,
                ],
                'explanation' => sprintf(
                    '%s: antimicrobial use is %s days per 1000 patient-days over %d days (target %s). Review ongoing courses with the stewardship team.',
                    $unit['name'],
                    number_format($rate, 1),
                    $days,
                    number_format($threshold, 0)
                ),
            ];
        }
        return $events;
    }

    /** Unit id to name map for unit-level explanations. */
    private function unitNames(): array
    {
        $rows = Database::all('SELECT id, name FROM nicu_units');
        return array_column($rows, 'name', 'id');
    }

    /** Store the signal and its alert exactly once. */
    private function persist(array $rule, array $event): ?array
    {
        $existing = Database::one(
            'SELECT id FROM surveillance_events WHERE rule_code = ? AND admission_id IS ? AND window_key = ?',
            [$rule['code'], $event['admission_id'], $event['window_key']]
        );
        if ($existing !== null) {
            return null;
        }

        return Database::transaction(function () use ($rule, $event): array {
            $eventId = Database::insert(
                'INSERT INTO surveillance_events (admission_id, rule_code, event_type, detected_at, window_key, basis_json, status)
                 VALUES (?,?,?,?,?,?,?)',
                [
                    $event['admission_id'],
                    $rule['code'],
                    $event['event_type'],
                    gmdate('Y-m-d H:i:s'),
                    $event['window_key'],
                    json_encode($event['basis'], JSON_UNESCAPED_SLASHES),
                    'signal',
                ]
            );

            $alertCode = sprintf('AL-%s-%04d', gmdate('ymd'), random_int(1, 9999));
            while (Database::scalar('SELECT 1 FROM alerts WHERE alert_code = ?', [$alertCode]) !== null) {
                $alertCode = sprintf('AL-%s-%04d', gmdate('ymd'), random_int(1, 9999));
            }
            $sla = gmdate('Y-m-d H:i:s', time() + ((int) ($event['priority'] ?? 3) === 1 ? 4 : 24) * 3600);

            $alertId = Database::insert(
                'INSERT INTO alerts (alert_code, category, source, severity, priority, nicu_id, admission_id, event_id, explanation, status, sla_due_at)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?)',
                [
                    $alertCode,
                    $event['category'],
                    'rule:' . $rule['code'],
                    $event['severity'],
                    (int) ($event['priority'] ?? 3),
                    $event['nicu_id'],
                    $event['admission_id'],
                    $eventId,
                    $event['explanation'],
                    'new',
                    $sla,
                ]
            );

            $this->notifyReviewers($event['nicu_id'], $alertCode, $event['explanation'], $alertId);

            return ['id' => $alertId, 'alert_code' => $alertCode, 'category' => $event['category'], 'severity' => $event['severity']];
        });
    }

    private function notifyReviewers(int $nicuId, string $alertCode, string $explanation, int $alertId): void
    {
        $facilityId = Database::scalar('SELECT facility_id FROM nicu_units WHERE id = ?', [$nicuId]);
        $users = Database::all(
            "SELECT id FROM users
             WHERE is_active = 1 AND role_code IN ('ipc','hospital_admin')
               AND (facility_id IS NULL OR facility_id = ?)",
            [$facilityId]
        );
        foreach ($users as $user) {
            Database::insert(
                'INSERT INTO notifications (user_id, title, body, link) VALUES (?,?,?,?)',
                [
                    (int) $user['id'],
                    'New surveillance signal ' . $alertCode,
                    mb_strimwidth($explanation, 0, 180, '...'),
                    '/alerts/' . $alertId,
                ]
            );
        }
    }

    public function patientDaysBetween(int $nicuId, string $from, string $to, ?int $maxDays = null): float
    {
        $rows = Database::all(
            "SELECT admitted_at, COALESCE(discharged_at, datetime('now')) AS ended_at
             FROM admissions
             WHERE nicu_id = ? AND date(admitted_at) <= ?
               AND date(COALESCE(discharged_at, datetime('now'))) >= ?",
            [$nicuId, $to, $from]
        );
        $total = 0.0;
        $windowStart = strtotime($from . ' 00:00:00');
        $windowEnd = strtotime($to . ' 23:59:59');
        foreach ($rows as $row) {
            $start = max(strtotime((string) $row['admitted_at']), $windowStart);
            $end = min(strtotime((string) $row['ended_at']), $windowEnd);
            if ($end > $start) {
                $total += ($end - $start) / 86400;
            }
        }
        return round($total, 2);
    }

    public function patientDays(int $nicuId, int $days): float
    {
        $rows = Database::all(
            "SELECT admitted_at, COALESCE(discharged_at, datetime('now')) AS ended_at
             FROM admissions
             WHERE nicu_id = ? AND admitted_at >= datetime('now', ?)
               AND status IN ('active','discharged')",
            [$nicuId, '-' . $days . ' days']
        );
        $total = 0.0;
        $start = strtotime('-' . $days . ' days');
        foreach ($rows as $row) {
            $from = max(strtotime((string) $row['admitted_at']), $start);
            $to = strtotime((string) $row['ended_at']);
            if ($to > $from) {
                $total += ($to - $from) / 86400;
            }
        }
        return round($total, 2);
    }
}
