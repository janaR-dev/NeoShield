<?php
declare(strict_types=1);

namespace NeoShield\Services;

use NeoShield\Core\Database;
use NeoShield\Core\Http;
use NeoShield\Core\Scope;

/**
 * Aggregated surveillance analytics. Every number comes from SQL over the
 * database; rates use patient-day or device-day denominators and are omitted
 * when the denominator is missing or zero.
 */
final class AnalyticsService
{
    public function from(): string
    {
        $value = (string) (Http::input('from') ?? '');
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? $value : gmdate('Y-m-d', strtotime('-29 days'));
    }

    public function to(): string
    {
        $value = (string) (Http::input('to') ?? '');
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? $value : gmdate('Y-m-d');
    }

    public function overview(): array
    {
        [$from, $to] = [$this->from(), $this->to()];
        [$scopeSql, $scopeParams] = Scope::nicuSql('n');
        $range = [$from . ' 00:00:00', $to . ' 23:59:59'];

        $admissions = Database::one(
            "SELECT COUNT(*) AS total,
                    SUM(CASE WHEN a.status = 'active' THEN 1 ELSE 0 END) AS active
             FROM admissions a JOIN nicu_units n ON n.id = a.nicu_id
             WHERE $scopeSql",
            $scopeParams
        );

        $events = Database::one(
            "SELECT COUNT(*) AS total,
                    SUM(CASE WHEN e.status = 'verified' THEN 1 ELSE 0 END) AS verified,
                    SUM(CASE WHEN e.status = 'dismissed' THEN 1 ELSE 0 END) AS dismissed
             FROM surveillance_events e JOIN nicu_units n ON n.id = COALESCE(
                 (SELECT a.nicu_id FROM admissions a WHERE a.id = e.admission_id), n.id)
             WHERE e.detected_at BETWEEN ? AND ? AND $scopeSql",
            array_merge($range, $scopeParams)
        );

        $alerts = Database::one(
            "SELECT COUNT(*) AS total,
                    SUM(CASE WHEN al.status IN ('new','assigned','under_review') THEN 1 ELSE 0 END) AS pending,
                    SUM(CASE WHEN al.status = 'investigation' THEN 1 ELSE 0 END) AS in_investigation,
                    SUM(CASE WHEN al.priority = 1 AND al.status IN ('new','assigned','under_review') THEN 1 ELSE 0 END) AS high_priority
             FROM alerts al JOIN nicu_units n ON n.id = al.nicu_id
             WHERE al.created_at BETWEEN ? AND ? AND $scopeSql",
            array_merge($range, $scopeParams)
        );

        $investigations = Database::one(
            "SELECT COUNT(*) AS total,
                    SUM(CASE WHEN i.status IN ('open','in_progress','pending_review') THEN 1 ELSE 0 END) AS open
             FROM investigations i
             LEFT JOIN alerts al ON al.id = i.alert_id
             LEFT JOIN nicu_units n ON n.id = al.nicu_id
             WHERE $scopeSql AND i.opened_at BETWEEN ? AND ?",
            array_merge($scopeParams, $range)
        );

        $actions = Database::one(
            "SELECT COUNT(*) AS total,
                    SUM(CASE WHEN ca.status IN ('pending','in_progress','overdue') THEN 1 ELSE 0 END) AS pending,
                    SUM(CASE WHEN ca.status = 'completed' THEN 1 ELSE 0 END) AS completed
             FROM corrective_actions ca
             JOIN investigations i ON i.id = ca.investigation_id
             LEFT JOIN alerts al ON al.id = i.alert_id
             LEFT JOIN nicu_units n ON n.id = al.nicu_id
             WHERE $scopeSql AND ca.created_at BETWEEN ? AND ?",
            array_merge($scopeParams, $range)
        );

        return [
            'range' => ['from' => $from, 'to' => $to],
            'kpis' => [
                'total_admissions' => (int) $admissions['total'],
                'active_admissions' => (int) $admissions['active'],
                'surveillance_signals' => (int) $events['total'],
                'alerts_pending' => (int) $alerts['pending'] ?? 0,
                'alerts_high_priority' => (int) $alerts['high_priority'] ?? 0,
                'verified_events' => (int) $events['verified'],
                'open_investigations' => (int) $investigations['open'] ?? 0,
                'corrective_actions_pending' => (int) $actions['pending'] ?? 0,
            ],
            'charts' => [
                'events_over_time' => $this->eventsOverTime($from, $to, $scopeSql, $scopeParams),
                'monthly_trend' => $this->monthlyTrend($scopeSql, $scopeParams),
                'organism_distribution' => $this->organismDistribution($range, $scopeSql, $scopeParams),
                'lab_status_distribution' => $this->labStatusDistribution($range, $scopeSql, $scopeParams),
                'alerts_by_unit' => $this->alertsByUnit($range, $scopeSql, $scopeParams),
                'alert_status_distribution' => $this->alertStatusDistribution($range, $scopeSql, $scopeParams),
                'investigation_resolution' => $this->investigationResolution($scopeSql, $scopeParams),
            ],
        ];
    }

    public function eventsOverTime(string $from, string $to, string $scopeSql, array $scopeParams): array
    {
        $rows = Database::all(
            "SELECT date(e.detected_at) AS day,
                    SUM(CASE WHEN e.status = 'signal' THEN 1 ELSE 0 END) AS signals,
                    SUM(CASE WHEN e.status = 'verified' THEN 1 ELSE 0 END) AS verified,
                    SUM(CASE WHEN e.status = 'dismissed' THEN 1 ELSE 0 END) AS dismissed
             FROM surveillance_events e
             JOIN nicu_units n ON n.id = COALESCE((SELECT a.nicu_id FROM admissions a WHERE a.id = e.admission_id), n.id)
             WHERE e.detected_at BETWEEN ? AND ? AND $scopeSql
             GROUP BY day ORDER BY day",
            array_merge([$from . ' 00:00:00', $to . ' 23:59:59'], $scopeParams)
        );
        return array_map(static fn ($r) => [
            'label' => $r['day'],
            'values' => [
                'Signals' => (int) $r['signals'],
                'Verified' => (int) $r['verified'],
                'Dismissed' => (int) $r['dismissed'],
            ],
        ], $rows);
    }

    private function monthlyTrend(string $scopeSql, array $scopeParams): array
    {
        $rows = Database::all(
            "SELECT strftime('%Y-%m', al.created_at) AS month,
                    COUNT(*) AS alerts,
                    SUM(CASE WHEN al.status IN ('verified','dismissed','investigation','resolved') THEN 1 ELSE 0 END) AS reviewed
             FROM alerts al JOIN nicu_units n ON n.id = al.nicu_id
             WHERE al.created_at >= datetime('now', '-6 months') AND $scopeSql
             GROUP BY month ORDER BY month",
            $scopeParams
        );
        return array_map(static fn ($r) => [
            'label' => $r['month'],
            'values' => ['Alerts' => (int) $r['alerts'], 'Reviewed' => (int) $r['reviewed']],
        ], $rows);
    }

    private function organismDistribution(array $range, string $scopeSql, array $scopeParams): array
    {
        $rows = Database::all(
            "SELECT COALESCE(o.name, 'Not identified') AS label, COUNT(*) AS value
             FROM culture_isolates c
             JOIN laboratory_tests t ON t.id = c.test_id
             JOIN admissions a ON a.id = t.admission_id
             JOIN nicu_units n ON n.id = a.nicu_id
             LEFT JOIN organisms o ON o.id = c.organism_id
             WHERE c.is_positive = 1 AND t.collected_at BETWEEN ? AND ? AND $scopeSql
             GROUP BY label ORDER BY value DESC",
            array_merge($range, $scopeParams)
        );
        return array_map(static fn ($r) => ['label' => $r['label'], 'value' => (int) $r['value']], $rows);
    }

    private function labStatusDistribution(array $range, string $scopeSql, array $scopeParams): array
    {
        $rows = Database::all(
            "SELECT t.status AS label, COUNT(*) AS value
             FROM laboratory_tests t
             JOIN admissions a ON a.id = t.admission_id
             JOIN nicu_units n ON n.id = a.nicu_id
             WHERE t.collected_at BETWEEN ? AND ? AND $scopeSql
             GROUP BY t.status ORDER BY value DESC",
            array_merge($range, $scopeParams)
        );
        return array_map(static fn ($r) => ['label' => $r['label'], 'value' => (int) $r['value']], $rows);
    }

    private function alertsByUnit(array $range, string $scopeSql, array $scopeParams): array
    {
        $rows = Database::all(
            "SELECT n.name AS label, COUNT(al.id) AS value
             FROM nicu_units n
             LEFT JOIN alerts al ON al.nicu_id = n.id AND al.created_at BETWEEN ? AND ?
             WHERE $scopeSql
             GROUP BY n.id ORDER BY value DESC",
            array_merge($range, $scopeParams)
        );
        return array_map(static fn ($r) => ['label' => $r['label'], 'value' => (int) $r['value']], $rows);
    }

    private function alertStatusDistribution(array $range, string $scopeSql, array $scopeParams): array
    {
        $rows = Database::all(
            "SELECT al.status AS label, COUNT(*) AS value
             FROM alerts al JOIN nicu_units n ON n.id = al.nicu_id
             WHERE al.created_at BETWEEN ? AND ? AND $scopeSql
             GROUP BY al.status ORDER BY value DESC",
            array_merge($range, $scopeParams)
        );
        return array_map(static fn ($r) => ['label' => rtrim(str_replace('_', ' ', $r['label'])), 'value' => (int) $r['value']], $rows);
    }

    private function investigationResolution(string $scopeSql, array $scopeParams): array
    {
        $rows = Database::all(
            "SELECT strftime('%Y-%m', i.closed_at) AS month,
                    ROUND(AVG(julianday(i.closed_at) - julianday(i.opened_at)), 1) AS avg_days,
                    COUNT(*) AS closed
             FROM investigations i
             LEFT JOIN alerts al ON al.id = i.alert_id
             LEFT JOIN nicu_units n ON n.id = al.nicu_id
             WHERE i.status = 'closed' AND i.closed_at IS NOT NULL AND $scopeSql
             GROUP BY month ORDER BY month DESC LIMIT 6",
            $scopeParams
        );
        return array_reverse(array_map(static fn ($r) => [
            'label' => $r['month'],
            'values' => ['Average days' => (float) $r['avg_days'], 'Closed' => (int) $r['closed']],
        ], $rows));
    }

    public function activity(): array
    {
        [$scopeSql, $scopeParams] = Scope::nicuSql('n');
        $signals = Database::all(
            "SELECT e.id, e.event_type, e.detected_at, e.status, e.rule_code, p.patient_code, n.name AS unit_name
             FROM surveillance_events e
             LEFT JOIN admissions a ON a.id = e.admission_id
             LEFT JOIN patients p ON p.id = a.patient_id
             JOIN nicu_units n ON n.id = COALESCE(a.nicu_id, (SELECT id FROM nicu_units WHERE id = 0))
             WHERE $scopeSql
             ORDER BY e.detected_at DESC LIMIT 8",
            $scopeParams
        );
        $labs = Database::all(
            "SELECT t.id, t.specimen_type, t.test_type, t.status, t.collected_at, p.patient_code
             FROM laboratory_tests t
             JOIN admissions a ON a.id = t.admission_id
             JOIN patients p ON p.id = a.patient_id
             JOIN nicu_units n ON n.id = a.nicu_id
             WHERE $scopeSql ORDER BY t.created_at DESC LIMIT 8",
            $scopeParams
        );
        $incidents = Database::all(
            "SELECT i.id, i.category, i.severity, i.reported_at, n.name AS unit_name
             FROM incident_reports i JOIN nicu_units n ON n.id = i.nicu_id
             WHERE $scopeSql ORDER BY i.reported_at DESC LIMIT 6",
            $scopeParams
        );
        $actions = Database::all(
            "SELECT ca.id, ca.description, ca.due_date, ca.status, ca.progress
             FROM corrective_actions ca
             JOIN investigations i ON i.id = ca.investigation_id
             LEFT JOIN alerts al ON al.id = i.alert_id
             LEFT JOIN nicu_units n ON n.id = al.nicu_id
             WHERE $scopeSql AND ca.status IN ('pending','in_progress','overdue')
             ORDER BY ca.due_date ASC LIMIT 6",
            $scopeParams
        );
        return compact('signals', 'labs', 'incidents', 'actions');
    }

    /** Surveillance indicators with explicit numerators and denominators. */
    public function indicators(): array
    {
        [$from, $to] = [$this->from(), $this->to()];
        $facilityId = Scope::facilityId();
        $units = Database::all(
            'SELECT n.id, n.name, n.code, n.beds, f.name AS facility_name
             FROM nicu_units n JOIN facilities f ON f.id = n.facility_id
             WHERE (? IS NULL OR n.facility_id = ?) ORDER BY n.name',
            [$facilityId, $facilityId]
        );
        $engine = new SurveillanceEngine();
        $result = [];
        foreach ($units as $unit) {
            $days = max(1, (int) round((strtotime($to) - strtotime($from)) / 86400) + 1);
            $positive = (int) Database::scalar(
                "SELECT COUNT(DISTINCT t.admission_id)
                 FROM laboratory_tests t
                 JOIN culture_isolates c ON c.test_id = t.id AND c.is_positive = 1
                 JOIN admissions a ON a.id = t.admission_id
                 WHERE a.nicu_id = ? AND date(t.collected_at) BETWEEN ? AND ?",
                [$unit['id'], $from, $to]
            );
            $patientDays = $engine->patientDaysBetween((int) $unit['id'], $from, $to);
            $lineDays = DeviceDays::between((int) $unit['id'], 'central_line', $from, $to);
            $ventDays = DeviceDays::between((int) $unit['id'], 'ventilator', $from, $to);
            $verified = (int) Database::scalar(
                "SELECT COUNT(*) FROM surveillance_events e
                 JOIN admissions a ON a.id = e.admission_id
                 WHERE a.nicu_id = ? AND e.status = 'verified' AND date(e.detected_at) BETWEEN ? AND ?",
                [$unit['id'], $from, $to]
            );
            $totalEvents = (int) Database::scalar(
                "SELECT COUNT(*) FROM surveillance_events e
                 JOIN admissions a ON a.id = e.admission_id
                 WHERE a.nicu_id = ? AND date(e.detected_at) BETWEEN ? AND ?",
                [$unit['id'], $from, $to]
            );
            $reviewed = (int) Database::scalar(
                "SELECT COUNT(*) FROM surveillance_events e
                 JOIN admissions a ON a.id = e.admission_id
                 WHERE a.nicu_id = ? AND e.status IN ('verified','dismissed') AND date(e.detected_at) BETWEEN ? AND ?",
                [$unit['id'], $from, $to]
            );
            $result[] = [
                'unit' => $unit['name'],
                'unit_code' => $unit['code'],
                'facility' => $unit['facility_name'],
                'positive_culture_admissions' => $positive,
                'patient_days' => $patientDays,
                'positive_culture_rate_per_1000_patient_days' => $patientDays > 0 ? round($positive / $patientDays * 1000, 2) : null,
                'central_line_days' => $lineDays,
                'central_line_utilization_pct' => $patientDays > 0 ? round($lineDays / $patientDays * 100, 1) : null,
                'ventilator_days' => $ventDays,
                'verified_events' => $verified,
                'event_total' => $totalEvents,
                'review_completion_pct' => $totalEvents > 0 ? round($reviewed / $totalEvents * 100, 1) : null,
            ];
        }

        $current = $this->positiveRate($from, $to);
        $prevTo = gmdate('Y-m-d', strtotime($from . ' -1 day'));
        $prevFrom = gmdate('Y-m-d', strtotime($prevTo . ' -' . ((int) round((strtotime($to) - strtotime($from)) / 86400)) . ' days'));

        return [
            'range' => ['from' => $from, 'to' => $to],
            'units' => $result,
            'period_comparison' => [
                'current' => ['from' => $from, 'to' => $to] + $current,
                'previous' => ['from' => $prevFrom, 'to' => $prevTo] + $this->positiveRate($prevFrom, $prevTo),
            ],
            'methodology' => [
                'Numerator: admissions with at least one positive culture in the period (distinct admissions, not isolates).',
                'Denominator: patient-days counted from admission to discharge or to the end of the period.',
                'Device utilisation uses device-days from device_records; a missing device record is not assumed to be zero.',
                'A positive culture is a laboratory finding. It becomes a verified event only after IPC review and is never auto-classified as an infection.',
            ],
        ];
    }

    private function positiveRate(string $from, string $to): array
    {
        [$scopeSql, $scopeParams] = Scope::nicuSql('n');
        $numerator = (int) Database::scalar(
            "SELECT COUNT(DISTINCT t.admission_id)
             FROM laboratory_tests t
             JOIN culture_isolates c ON c.test_id = t.id AND c.is_positive = 1
             JOIN admissions a ON a.id = t.admission_id
             JOIN nicu_units n ON n.id = a.nicu_id
             WHERE date(t.collected_at) BETWEEN ? AND ? AND $scopeSql",
            array_merge([$from, $to], $scopeParams)
        );
        $days = max(1, (int) round((strtotime($to) - strtotime($from)) / 86400) + 1);
        $engine = new SurveillanceEngine();
        $patientDays = 0.0;
        foreach (Scope::unitIds() as $unitId) {
            $patientDays += $engine->patientDaysBetween($unitId, $from, $to, $days);
        }
        return [
            'positive_admissions' => $numerator,
            'patient_days' => round($patientDays, 2),
            'rate_per_1000_patient_days' => $patientDays > 0 ? round($numerator / $patientDays * 1000, 2) : null,
        ];
    }

    /**
     * Prevention indicators per unit: line infection with line-days and birth
     * weight bands, hand hygiene, bundle compliance, cleaning, exposures,
     * antimicrobial use and ventilator event signals.
     */
    public function preventionIndicators(string $from, string $to, ?int $nicuId = null): array
    {
        $facilityId = Scope::facilityId();
        $units = Database::all(
            'SELECT n.id, n.name, n.code FROM nicu_units n
             WHERE (? IS NULL OR n.facility_id = ?) AND (? IS NULL OR n.id = ?) ORDER BY n.name',
            [$facilityId, $facilityId, $nicuId, $nicuId]
        );
        $result = [];
        foreach ($units as $unit) {
            $unitId = (int) $unit['id'];
            $lineDays = DeviceDays::between($unitId, 'central_line', $from, $to);
            $ventDays = DeviceDays::between($unitId, 'ventilator', $from, $to);
            $patientDays = (new SurveillanceEngine())->patientDaysBetween($unitId, $from, $to);

            $clabsi = Database::all(
                "SELECT e.status, e.basis_json FROM surveillance_events e
                 JOIN admissions a ON a.id = e.admission_id
                 WHERE e.rule_code = 'CLABSI' AND a.nicu_id = ? AND date(e.detected_at) BETWEEN ? AND ?",
                [$unitId, $from, $to]
            );
            $bands = ['under_1000g' => 0, '1000_1500g' => 0, 'over_1500g' => 0, 'unknown' => 0];
            $verified = 0;
            foreach ($clabsi as $event) {
                $basis = json_decode((string) $event['basis_json'], true) ?: [];
                if ($event['status'] !== 'verified') {
                    continue;
                }
                $band = (string) ($basis['birth_weight_band'] ?? 'unknown');
                $bands[$band] = ($bands[$band] ?? 0) + 1;
                $verified++;
            }
            $lineDaysByBand = $this->lineDaysByBand($unitId, $from, $to);

            $hh = Database::one(
                "SELECT COALESCE(SUM(moments_observed),0) AS observed, COALESCE(SUM(moments_compliant),0) AS compliant
                 FROM hand_hygiene_audits WHERE nicu_id = ? AND audit_date BETWEEN ? AND ?",
                [$unitId, $from, $to]
            );
            $observed = (int) ($hh['observed'] ?? 0);
            $bundle = Database::one(
                "SELECT COUNT(*) AS checks, COALESCE(SUM(items_total),0) AS items, COALESCE(SUM(items_passed),0) AS passed
                 FROM bundle_checks WHERE nicu_id = ? AND checked_on BETWEEN ? AND ?",
                [$unitId, $from, $to]
            );
            $cleaning = Database::one(
                "SELECT COUNT(*) AS audits, COALESCE(SUM(items_checked),0) AS checked, COALESCE(SUM(items_passed),0) AS passed
                 FROM cleaning_audits WHERE nicu_id = ? AND audit_date BETWEEN ? AND ?",
                [$unitId, $from, $to]
            );
            $exposures = Database::one(
                "SELECT COUNT(*) AS total, SUM(CASE WHEN isolation_started = 0 THEN 1 ELSE 0 END) AS open
                 FROM exposure_events WHERE nicu_id = ? AND date(exposed_on) BETWEEN ? AND ?",
                [$unitId, $from, $to]
            );
            $vaccineEvents = (int) Database::scalar(
                "SELECT COUNT(*) FROM surveillance_events e JOIN admissions a ON a.id = e.admission_id
                 WHERE e.rule_code = 'VAE_SCREEN' AND a.nicu_id = ? AND date(e.detected_at) BETWEEN ? AND ?",
                [$unitId, $from, $to]
            );
            $mdro = (int) Database::scalar(
                "SELECT COUNT(*) FROM culture_isolates c JOIN laboratory_tests t ON t.id = c.test_id
                 JOIN admissions a ON a.id = t.admission_id
                 WHERE a.nicu_id = ? AND c.is_mdro = 1 AND date(t.collected_at) BETWEEN ? AND ?",
                [$unitId, $from, $to]
            );
            $drugDays = $this->antimicrobialDays($unitId, $from, $to);

            $result[] = [
                'unit' => $unit['name'],
                'unit_code' => $unit['code'],
                'patient_days' => $patientDays,
                'central_line_days' => $lineDays,
                'clabsi_events' => count($clabsi),
                'clabsi_verified' => $verified,
                'clabsi_rate_per_1000_line_days' => $lineDays > 0 ? round($verified / $lineDays * 1000, 2) : null,
                'clabsi_by_birth_weight' => array_map(
                    static fn (string $band, int $events): array => [
                        'band' => $band,
                        'events' => $events,
                        'line_days' => $lineDaysByBand[$band] ?? 0,
                        'rate_per_1000_line_days' => ($lineDaysByBand[$band] ?? 0) > 0 ? round($events / $lineDaysByBand[$band] * 1000, 2) : null,
                    ],
                    array_keys($bands), array_values($bands)
                ),
                'hand_hygiene_observed' => $observed,
                'hand_hygiene_compliance_pct' => $observed > 0 ? round(((int) $hh['compliant'] / $observed) * 100, 1) : null,
                'bundle_checks' => (int) ($bundle['checks'] ?? 0),
                'bundle_compliance_pct' => (int) ($bundle['items'] ?? 0) > 0 ? round(((int) $bundle['passed'] / (int) $bundle['items']) * 100, 1) : null,
                'cleaning_audits' => (int) ($cleaning['audits'] ?? 0),
                'cleaning_pass_pct' => (int) ($cleaning['checked'] ?? 0) > 0 ? round(((int) $cleaning['passed'] / (int) $cleaning['checked']) * 100, 1) : null,
                'exposure_events' => (int) ($exposures['total'] ?? 0),
                'exposure_without_isolation' => (int) ($exposures['open'] ?? 0),
                'ventilator_days' => $ventDays,
                'vae_signals' => $vaccineEvents,
                'vae_rate_per_1000_ventilator_days' => $ventDays > 0 ? round($vaccineEvents / $ventDays * 1000, 2) : null,
                'mdro_isolates' => $mdro,
                'antimicrobial_days' => round($drugDays, 1),
                'antimicrobial_days_per_1000_patient_days' => $patientDays > 0 ? round($drugDays / $patientDays * 1000, 1) : null,
            ];
        }
        return $result;
    }

    /** Central line-days split by birth weight band. */
    private function lineDaysByBand(int $nicuId, string $from, string $to): array
    {
        $rows = Database::all(
            "SELECT d.started_at, COALESCE(d.ended_at, datetime('now')) AS ended_at, p.birth_weight_g
             FROM device_records d
             JOIN admissions a ON a.id = d.admission_id
             JOIN patients p ON p.id = a.patient_id
             WHERE a.nicu_id = ? AND d.device_type = 'central_line'
               AND date(d.started_at) <= ? AND date(COALESCE(d.ended_at, datetime('now'))) >= ?",
            [$nicuId, $to, $from]
        );
        $bands = ['under_1000g' => 0.0, '1000_1500g' => 0.0, 'over_1500g' => 0.0, 'unknown' => 0.0];
        $windowStart = strtotime($from . ' 00:00:00');
        $windowEnd = strtotime($to . ' 23:59:59');
        foreach ($rows as $row) {
            $start = max(strtotime((string) $row['started_at']), $windowStart);
            $end = min(strtotime((string) $row['ended_at']), $windowEnd);
            if ($end <= $start) {
                continue;
            }
            $weight = $row['birth_weight_g'] !== null ? (int) $row['birth_weight_g'] : null;
            $band = $weight === null ? 'unknown' : ($weight < 1000 ? 'under_1000g' : ($weight <= 1500 ? '1000_1500g' : 'over_1500g'));
            $bands[$band] += ($end - $start) / 86400;
        }
        return array_map(static fn (float $days): float => round($days, 2), $bands);
    }

    /** Therapy days for antimicrobial courses that overlap the period. */
    private function antimicrobialDays(int $nicuId, string $from, string $to): float
    {
        $rows = Database::all(
            "SELECT au.started_on, au.ended_on FROM antimicrobial_use au
             JOIN admissions a ON a.id = au.admission_id
             WHERE a.nicu_id = ? AND date(au.started_on) <= ?
               AND (au.ended_on IS NULL OR date(au.ended_on) >= ?)",
            [$nicuId, $to, $from]
        );
        $windowStart = strtotime($from . ' 00:00:00');
        $windowEnd = strtotime($to . ' 23:59:59');
        $days = 0.0;
        foreach ($rows as $row) {
            $start = max(strtotime((string) $row['started_on']), $windowStart);
            $end = min(strtotime((string) ($row['ended_on'] ?? $to)), $windowEnd);
            if ($end > $start) {
                $days += ($end - $start) / 86400;
            }
        }
        return $days;
    }

    /** Weekly feature series for the AI service. */
    public function weeklyFeatures(int $weeks = 26): array
    {
        $unitIds = Scope::unitIds();
        $engine = new SurveillanceEngine();
        $series = [];
        for ($i = $weeks - 1; $i >= 0; $i--) {
            $start = gmdate('Y-m-d', strtotime('monday this week -' . $i . ' weeks'));
            $end = gmdate('Y-m-d', strtotime($start . ' +6 days'));
            $positive = (int) Database::scalar(
                "SELECT COUNT(DISTINCT t.admission_id)
                 FROM laboratory_tests t
                 JOIN culture_isolates c ON c.test_id = t.id AND c.is_positive = 1
                 JOIN admissions a ON a.id = t.admission_id
                 WHERE date(t.collected_at) BETWEEN ? AND ?",
                [$start, $end]
            );
            $events = (int) Database::scalar(
                'SELECT COUNT(*) FROM surveillance_events WHERE date(detected_at) BETWEEN ? AND ?',
                [$start, $end]
            );
            $alerts = (int) Database::scalar(
                'SELECT COUNT(*) FROM alerts WHERE date(created_at) BETWEEN ? AND ?',
                [$start, $end]
            );
            $patientDays = 0.0;
            foreach ($unitIds as $unitId) {
                $patientDays += $engine->patientDaysBetween($unitId, $start, $end, 7);
            }
            $lineDays = 0.0;
            foreach ($unitIds as $unitId) {
                $lineDays += DeviceDays::between($unitId, 'central_line', $start, $end);
            }
            $series[] = [
                'week_start' => $start,
                'week_end' => $end,
                'positive_cultures' => $positive,
                'surveillance_events' => $events,
                'alerts' => $alerts,
                'patient_days' => round($patientDays, 2),
                'central_line_days' => round($lineDays, 2),
                'positive_culture_rate_per_1000' => $patientDays > 0 ? round($positive / $patientDays * 1000, 3) : null,
            ];
        }
        return $series;
    }
}
