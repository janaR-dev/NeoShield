<?php
declare(strict_types=1);

namespace NeoShield\Services;

use NeoShield\Core\Database;
use NeoShield\Core\Scope;

/**
 * Builds reports from live SQL. Each report states its period, data source,
 * denominators, completeness and methodology so the numbers stay auditable.
 */
final class ReportService
{
    public const TYPES = [
        'daily_surveillance' => 'Daily surveillance report',
        'weekly_surveillance' => 'Weekly surveillance report',
        'monthly_nicu' => 'Monthly NICU report',
        'infection_trends' => 'Infection trend report',
        'laboratory_summary' => 'Laboratory summary',
        'investigation_report' => 'Investigation report',
        'alert_performance' => 'Alert performance report',
        'corrective_action_report' => 'Corrective action report',
        'data_quality' => 'Data quality report',
    ];

    /** Arabic labels for the strings this service emits. Unknown strings pass through. */
    private const AR = [
        'Daily surveillance report' => 'تقرير الترصد اليومي',
        'Weekly surveillance report' => 'تقرير الترصد الأسبوعي',
        'Monthly NICU report' => 'تقرير وحدة الحضانات الشهري',
        'Infection trend report' => 'تقرير اتجاه العدوى',
        'Laboratory summary' => 'ملخص المختبر',
        'Investigation report' => 'تقرير التحقيقات',
        'Alert performance report' => 'تقرير أداء التنبيهات',
        'Corrective action report' => 'تقرير الإجراءات التصحيحية',
        'Data quality report' => 'تقرير جودة البيانات',
        'NeoShield operational database (synthetic demonstration data).' => 'قاعدة بيانات NeoShield التشغيلية (بيانات تجريبية اصطناعية).',
        'This report supports surveillance review. It does not diagnose infection and it does not replace clinical judgement.' => 'يدعم هذا التقرير مراجعة الترصد. وهو لا يشخص العدوى ولا يستبدل الحكم السريري.',
        'Surveillance summary by NICU' => 'ملخص الترصد حسب وحدة الحضانات',
        'Totals' => 'الإجماليات',
        'Weekly positive culture rate and events' => 'معدل الزرع الإيجابي والأحداث الأسبوعية',
        'Specimens and positive cultures' => 'العينات والزرعات الإيجابية',
        'Organism distribution' => 'توزيع الكائنات الدقيقة',
        'Investigations in period' => 'التحقيقات في الفترة',
        'Alert review performance' => 'أداء مراجعة التنبيهات',
        'Alerts by status' => 'التنبيهات حسب الحالة',
        'Corrective actions' => 'الإجراءات التصحيحية',
        'Record completeness' => 'اكتمال السجلات',
        'Missing data alerts' => 'تنبيهات البيانات الناقصة',
        'NICU' => 'وحدة الحضانات',
        'Positive-culture admissions' => 'الإدخالات ذات الزرع الإيجابي',
        'Patient-days' => 'أيام المريض',
        'Rate /1000 patient-days' => 'المعدل /1000 يوم مريض',
        'Alerts' => 'التنبيهات',
        'Verified events' => 'الأحداث المتحققة',
        'Measure' => 'المؤشر',
        'Value' => 'القيمة',
        'Week start' => 'بداية الأسبوع',
        'Positive cultures' => 'الزرعات الإيجابية',
        'Signals' => 'الإشارات',
        'Specimen type' => 'نوع العينة',
        'Tests' => 'الفحوص',
        'Organism' => 'الكائن الدقيق',
        'Isolates' => 'العزلات',
        'Code' => 'الرمز',
        'Title' => 'العنوان',
        'Status' => 'الحالة',
        'Opened' => 'فُتح',
        'Closed' => 'أُغلق',
        'Lead' => 'المسؤول',
        'Count' => 'العدد',
        'Investigation' => 'التحقيق',
        'Action' => 'الإجراء',
        'Owner' => 'المالك',
        'Due' => 'الاستحقاق',
        'Progress %' => 'نسبة التقدم',
        'Check' => 'الفحص',
        'Complete' => 'مكتمل',
        'Total' => 'الإجمالي',
        'Completeness' => 'الاكتمال',
        'Signal' => 'الإشارة',
        'Rates need a patient-day denominator. "n/a" means that the denominator is missing or zero.' => 'تحتاج المعدلات إلى مقام أيام المريض. "غير متاح" يعني أن المقام ناقص أو صفر.',
        'The rate is calculated only when patient-days are available.' => 'يُحسب المعدل فقط عندما تتوفر أيام المريض.',
        'A positive culture is a laboratory finding, not a verified infection.' => 'الزرع الإيجابي نتيجة مختبرية، وليس عدوى متحققة.',
        'Data are read directly from the NeoShield database at generation time.' => 'تُقرأ البيانات مباشرة من قاعدة بيانات NeoShield عند إنشاء التقرير.',
        'A positive culture is a laboratory finding. Verified events require review by an authorised professional.' => 'الزرع الإيجابي نتيجة مختبرية. والأحداث المتحققة تحتاج إلى مراجعة مختص مخوّل.',
        'Rates use explicit denominators (patient-days, device-days). A rate is blank when the denominator is missing.' => 'تستخدم المعدلات مقامات واضحة (أيام المريض، أيام الأجهزة). ويُترك المعدل فارغًا عندما يكون المقام ناقصًا.',
        'Review completion = reviewed alerts / alerts created in the period. Average review hours uses the last status change timestamp.' => 'إتمام المراجعة = التنبيهات المراجعة ÷ التنبيهات المنشأة في الفترة. ويُحسب متوسط ساعات المراجعة من وقت آخر تغيير للحالة.',
        'Completeness compares active admissions with at least one record of each type in the reporting period.' => 'يقارن الاكتمال الإدخالات النشطة التي لديها سجل واحد على الأقل من كل نوع خلال فترة التقرير.',
        'Active admissions with a laboratory record in period' => 'الإدخالات النشطة التي لديها سجل مختبر في الفترة',
        'Active admissions with a clinical observation in period' => 'الإدخالات النشطة التي لديها ملاحظة سريرية في الفترة',
        'Active admissions with a nursing record in period' => 'الإدخالات النشطة التي لديها سجل تمريض في الفترة',
        'Alerts in period' => 'التنبيهات في الفترة',
        'Signals in period' => 'الإشارات في الفترة',
        'Investigations opened' => 'التحقيقات المفتوحة',
        'Alerts created' => 'التنبيهات المنشأة',
        'Alerts reviewed' => 'التنبيهات المراجَعة',
        'Review completion' => 'إتمام المراجعة',
        'Average hours to review' => 'متوسط ساعات المراجعة',
        'Missing laboratory data' => 'بيانات مختبر ناقصة',
        'Nursing records pending review' => 'سجلات تمريض بانتظار المراجعة',
        'Laboratory results not verified' => 'نتائج مختبر غير متحققة',
        'Not identified' => 'غير محدد',
        'open' => 'مفتوح',
        'in progress' => 'قيد التنفيذ',
        'closed' => 'مغلق',
        'completed' => 'مكتمل',
        'pending' => 'معلّق',
        'overdue' => 'متأخر',
        'verified' => 'متحقق',
        'dismissed' => 'مرفوض',
        'new' => 'جديد',
        'resolved' => 'معالج',
        'investigation' => 'تحقيق',
        'cancelled' => 'ملغى',
        'under review' => 'قيد المراجعة',
        'signal' => 'إشارة',
        'assigned' => 'مُسند',
        'Anomalies' => 'الحالات الشاذة',
        'Scored points' => 'النقاط المقيّمة',
    ];

    /** Replace known English labels with the Arabic text, recursively. */
    public static function localize(mixed $value): mixed
    {
        if (is_string($value)) {
            return self::AR[$value] ?? $value;
        }
        if (is_array($value)) {
            $localized = [];
            foreach ($value as $key => $item) {
                $localized[$key] = self::localize($item);
            }
            return $localized;
        }
        return $value;
    }

    public function period(string $type): array
    {
        $from = $this->inputDate('from');
        $to = $this->inputDate('to');
        if ($from !== null && $to !== null) {
            return [$from, $to];
        }
        $end = gmdate('Y-m-d');
        return match ($type) {
            'daily_surveillance' => [$end, $end],
            'weekly_surveillance' => [gmdate('Y-m-d', strtotime('monday this week')), $end],
            'monthly_nicu', 'infection_trends' => [gmdate('Y-m-01'), $end],
            default => [gmdate('Y-m-d', strtotime('-29 days')), $end],
        };
    }

    public function build(string $type, string $lang = 'en'): array
    {
        if (!isset(self::TYPES[$type])) {
            throw new \InvalidArgumentException('Unknown report type.');
        }
        [$from, $to] = $this->period($type);
        $scope = Scope::facilityId();
        $nicuId = Scope::nicuId();
        $sections = match ($type) {
            'daily_surveillance', 'weekly_surveillance', 'monthly_nicu' => $this->surveillancePeriod($from, $to, $scope, $nicuId),
            'infection_trends' => $this->trends($from, $to, $scope, $nicuId),
            'laboratory_summary' => $this->laboratory($from, $to, $scope, $nicuId),
            'investigation_report' => $this->investigations($from, $to, $scope),
            'alert_performance' => $this->alertPerformance($from, $to, $scope),
            'corrective_action_report' => $this->correctiveActions($from, $to, $scope),
            default => $this->dataQuality($from, $to, $scope, $nicuId),
        };

        $report = [
            'type' => $type,
            'title' => self::TYPES[$type],
            'period' => ['from' => $from, 'to' => $to],
            'data_source' => 'NeoShield operational database (synthetic demonstration data).',
            'generated_at' => gmdate('Y-m-d H:i:s') . ' UTC',
            'generated_by' => \NeoShield\Core\Http::$user['full_name'] ?? 'System',
            'completeness' => $this->completeness($from, $to, $scope, $nicuId, $lang),
            'methodology' => $this->methodology($type),
            'sections' => $sections,
            'limitations' => 'This report supports surveillance review. It does not diagnose infection and it does not replace clinical judgement.',
        ];
        return $lang === 'ar' ? self::localize($report) : $report;
    }

    private function surveillancePeriod(string $from, string $to, ?int $facility, ?int $nicu): array
    {
        $units = $this->units($facility, $nicu);
        $patientDays = (new SurveillanceEngine())->patientDaysBetween(0, $from, $to);
        $rows = [];
        $totalDays = 0.0;
        foreach ($units as $unit) {
            $days = (new SurveillanceEngine())->patientDaysBetween((int) $unit['id'], $from, $to);
            $totalDays += $days;
            $positive = (int) Database::scalar(
                "SELECT COUNT(DISTINCT t.admission_id) FROM laboratory_tests t
                 JOIN culture_isolates c ON c.test_id = t.id AND c.is_positive = 1
                 JOIN admissions a ON a.id = t.admission_id
                 WHERE a.nicu_id = ? AND date(t.collected_at) BETWEEN ? AND ?",
                [(int) $unit['id'], $from, $to]
            );
            $alerts = (int) Database::scalar(
                'SELECT COUNT(*) FROM alerts WHERE nicu_id = ? AND date(created_at) BETWEEN ? AND ?',
                [(int) $unit['id'], $from, $to]
            );
            $verified = (int) Database::scalar(
                'SELECT COUNT(*) FROM surveillance_events e JOIN admissions a ON a.id = e.admission_id
                 WHERE a.nicu_id = ? AND e.status = ? AND date(e.detected_at) BETWEEN ? AND ?',
                [(int) $unit['id'], 'verified', $from, $to]
            );
            $rows[] = [
                'unit' => $unit['name'],
                'positive_admissions' => $positive,
                'patient_days' => $days,
                'positive_rate' => $days > 0 ? number_format($positive / $days * 1000, 2) : 'n/a',
                'alerts' => $alerts,
                'verified_events' => $verified,
            ];
        }
        return [
            [
                'heading' => 'Surveillance summary by NICU',
                'columns' => ['NICU', 'Positive-culture admissions', 'Patient-days', 'Rate /1000 patient-days', 'Alerts', 'Verified events'],
                'rows' => $rows,
                'note' => 'Rates need a patient-day denominator. "n/a" means that the denominator is missing or zero.',
            ],
            [
                'heading' => 'Totals',
                'columns' => ['Measure', 'Value'],
                'rows' => [
                    ['Patient-days', $totalDays],
                    ['Alerts in period', (int) Database::scalar('SELECT COUNT(*) FROM alerts WHERE date(created_at) BETWEEN ? AND ?', [$from, $to])],
                    ['Signals in period', (int) Database::scalar('SELECT COUNT(*) FROM surveillance_events WHERE date(detected_at) BETWEEN ? AND ?', [$from, $to])],
                    ['Investigations opened', (int) Database::scalar('SELECT COUNT(*) FROM investigations WHERE date(opened_at) BETWEEN ? AND ?', [$from, $to])],
                ],
            ],
        ];
    }

    private function trends(string $from, string $to, ?int $facility, ?int $nicu): array
    {
        $analytics = new AnalyticsService();
        $weekly = $analytics->weeklyFeatures(12);
        return [[
            'heading' => 'Weekly positive culture rate and events',
            'columns' => ['Week start', 'Positive cultures', 'Patient-days', 'Rate /1000 patient-days', 'Signals', 'Alerts'],
            'rows' => array_map(static fn ($w) => [
                $w['week_start'],
                $w['positive_cultures'],
                $w['patient_days'],
                $w['positive_culture_rate_per_1000'] ?? 'n/a',
                $w['surveillance_events'],
                $w['alerts'],
            ], $weekly),
            'note' => 'The rate is calculated only when patient-days are available.',
        ]];
    }

    private function laboratory(string $from, string $to, ?int $facility, ?int $nicu): array
    {
        $byType = Database::all(
            "SELECT t.specimen_type, COUNT(*) AS total,
                    SUM(CASE WHEN EXISTS (SELECT 1 FROM culture_isolates c WHERE c.test_id = t.id AND c.is_positive = 1) THEN 1 ELSE 0 END) AS positive
             FROM laboratory_tests t JOIN admissions a ON a.id = t.admission_id
             JOIN nicu_units n ON n.id = a.nicu_id
             WHERE date(t.collected_at) BETWEEN ? AND ? AND (? IS NULL OR n.facility_id = ?) AND (? IS NULL OR n.id = ?)
             GROUP BY t.specimen_type ORDER BY total DESC",
            [$from, $to, $facility, $facility, $nicu, $nicu]
        );
        $organisms = Database::all(
            "SELECT COALESCE(o.name, 'Not identified') AS organism, COUNT(*) AS isolates
             FROM culture_isolates c
             JOIN laboratory_tests t ON t.id = c.test_id
             JOIN admissions a ON a.id = t.admission_id
             JOIN nicu_units n ON n.id = a.nicu_id
             LEFT JOIN organisms o ON o.id = c.organism_id
             WHERE c.is_positive = 1 AND date(t.collected_at) BETWEEN ? AND ?
               AND (? IS NULL OR n.facility_id = ?) AND (? IS NULL OR n.id = ?)
             GROUP BY organism ORDER BY isolates DESC",
            [$from, $to, $facility, $facility, $nicu, $nicu]
        );
        return [
            [
                'heading' => 'Specimens and positive cultures',
                'columns' => ['Specimen type', 'Tests', 'Positive cultures'],
                'rows' => array_map(static fn ($r) => [$r['specimen_type'], (int) $r['total'], (int) $r['positive']], $byType),
            ],
            [
                'heading' => 'Organism distribution',
                'columns' => ['Organism', 'Isolates'],
                'rows' => array_map(static fn ($r) => [$r['organism'], (int) $r['isolates']], $organisms),
                'note' => 'A positive culture is a laboratory finding, not a verified infection.',
            ],
        ];
    }

    private function investigations(string $from, string $to, ?int $facility): array
    {
        $rows = Database::all(
            "SELECT i.investigation_code, i.title, i.status, i.opened_at, i.closed_at, u.full_name AS lead
             FROM investigations i LEFT JOIN users u ON u.id = i.lead_id
             WHERE date(i.opened_at) BETWEEN ? AND ? ORDER BY i.opened_at DESC",
            [$from, $to]
        );
        return [[
            'heading' => 'Investigations in period',
            'columns' => ['Code', 'Title', 'Status', 'Opened', 'Closed', 'Lead'],
            'rows' => array_map(static fn ($r) => [
                $r['investigation_code'], $r['title'], $r['status'], substr((string) $r['opened_at'], 0, 10),
                $r['closed_at'] !== null ? substr((string) $r['closed_at'], 0, 10) : '-', $r['lead'] ?? '-',
            ], $rows),
        ]];
    }

    private function alertPerformance(string $from, string $to, ?int $facility): array
    {
        $byStatus = Database::all(
            'SELECT status, COUNT(*) AS total FROM alerts WHERE date(created_at) BETWEEN ? AND ? GROUP BY status',
            [$from, $to]
        );
        $reviewed = (int) Database::scalar(
            "SELECT COUNT(*) FROM alerts WHERE date(created_at) BETWEEN ? AND ? AND status IN ('verified','dismissed','investigation','resolved')",
            [$from, $to]
        );
        $total = (int) Database::scalar('SELECT COUNT(*) FROM alerts WHERE date(created_at) BETWEEN ? AND ?', [$from, $to]);
        $avg = Database::scalar(
            "SELECT ROUND(AVG(julianday(updated_at) - julianday(created_at)) * 24, 1) FROM alerts
             WHERE date(created_at) BETWEEN ? AND ? AND status IN ('verified','dismissed','investigation','resolved')",
            [$from, $to]
        );
        return [
            [
                'heading' => 'Alert review performance',
                'columns' => ['Measure', 'Value'],
                'rows' => [
                    ['Alerts created', $total],
                    ['Alerts reviewed', $reviewed],
                    ['Review completion', $total > 0 ? number_format($reviewed / $total * 100, 1) . '%' : 'n/a'],
                    ['Average hours to review', $avg ?? 'n/a'],
                ],
            ],
            [
                'heading' => 'Alerts by status',
                'columns' => ['Status', 'Count'],
                'rows' => array_map(static fn ($r) => [str_replace('_', ' ', $r['status']), (int) $r['total']], $byStatus),
            ],
        ];
    }

    private function correctiveActions(string $from, string $to, ?int $facility): array
    {
        $rows = Database::all(
            "SELECT ca.description, ca.status, ca.progress, ca.due_date, u.full_name AS owner, i.investigation_code
             FROM corrective_actions ca
             LEFT JOIN users u ON u.id = ca.owner_id
             JOIN investigations i ON i.id = ca.investigation_id
             WHERE date(ca.created_at) BETWEEN ? AND ? ORDER BY ca.due_date",
            [$from, $to]
        );
        return [[
            'heading' => 'Corrective actions',
            'columns' => ['Investigation', 'Action', 'Owner', 'Due', 'Status', 'Progress %'],
            'rows' => array_map(static fn ($r) => [
                $r['investigation_code'], $r['description'], $r['owner'] ?? '-', $r['due_date'] ?? '-', $r['status'], (int) $r['progress'],
            ], $rows),
        ]];
    }

    private function dataQuality(string $from, string $to, ?int $facility, ?int $nicu): array
    {
        $completeness = $this->completeness($from, $to, $facility, $nicu);
        return [
            [
                'heading' => 'Record completeness',
                'columns' => ['Check', 'Complete', 'Total', 'Completeness'],
                'rows' => array_map(static fn ($row) => [$row['label'], $row['complete'], $row['total'], $row['percent']], $completeness['checks']),
            ],
            [
                'heading' => 'Missing data alerts',
                'columns' => ['Signal', 'Count'],
                'rows' => [
                    ['Missing laboratory data', (int) Database::scalar("SELECT COUNT(*) FROM surveillance_events WHERE rule_code = 'MISSING_LAB' AND date(detected_at) BETWEEN ? AND ?", [$from, $to])],
                    ['Nursing records pending review', (int) Database::scalar("SELECT COUNT(*) FROM nursing_records WHERE document_status != 'complete'")],
                    ['Laboratory results not verified', (int) Database::scalar("SELECT COUNT(*) FROM laboratory_tests WHERE status = 'resulted'")],
                ],
            ],
        ];
    }

    public function completeness(string $from, string $to, ?int $facility, ?int $nicu, string $lang = 'en'): array
    {
        $params = [$from, $to, $facility, $facility, $nicu, $nicu];
        $admissions = (int) Database::scalar(
            "SELECT COUNT(*) FROM admissions a JOIN nicu_units n ON n.id = a.nicu_id
             WHERE a.status = 'active' AND (? IS NULL OR n.facility_id = ?) AND (? IS NULL OR n.id = ?)",
            [$facility, $facility, $nicu, $nicu]
        );
        $withLab = (int) Database::scalar(
            "SELECT COUNT(*) FROM admissions a JOIN nicu_units n ON n.id = a.nicu_id
             WHERE a.status = 'active' AND EXISTS (SELECT 1 FROM laboratory_tests t WHERE t.admission_id = a.id AND date(t.collected_at) BETWEEN ? AND ?)
               AND (? IS NULL OR n.facility_id = ?) AND (? IS NULL OR n.id = ?)",
            $params
        );
        $withObservation = (int) Database::scalar(
            "SELECT COUNT(*) FROM admissions a JOIN nicu_units n ON n.id = a.nicu_id
             WHERE a.status = 'active' AND EXISTS (SELECT 1 FROM clinical_observations o WHERE o.admission_id = a.id AND date(o.recorded_at) BETWEEN ? AND ?)
               AND (? IS NULL OR n.facility_id = ?) AND (? IS NULL OR n.id = ?)",
            $params
        );
        $withNursing = (int) Database::scalar(
            "SELECT COUNT(*) FROM admissions a JOIN nicu_units n ON n.id = a.nicu_id
             WHERE a.status = 'active' AND EXISTS (SELECT 1 FROM nursing_records nr WHERE nr.admission_id = a.id AND date(nr.recorded_at) BETWEEN ? AND ?)
               AND (? IS NULL OR n.facility_id = ?) AND (? IS NULL OR n.id = ?)",
            $params
        );
        $make = static function (string $label, int $complete, int $total): array {
            return [
                'label' => $label,
                'complete' => $complete,
                'total' => $total,
                'percent' => $total > 0 ? number_format($complete / $total * 100, 1) . '%' : 'n/a',
            ];
        };
        $checks = [
            $make('Active admissions with a laboratory record in period', $withLab, $admissions),
            $make('Active admissions with a clinical observation in period', $withObservation, $admissions),
            $make('Active admissions with a nursing record in period', $withNursing, $admissions),
        ];
        $percentages = [];
        foreach ($checks as $check) {
            if ($check['percent'] !== 'n/a') {
                $percentages[] = (float) $check['percent'];
            }
        }
        $result = [
            'checks' => $checks,
            'overall' => $percentages === [] ? 'n/a' : number_format(array_sum($percentages) / count($percentages), 1) . '%',
        ];
        return $lang === 'ar' ? self::localize($result) : $result;
    }

    private function units(?int $facility, ?int $nicu): array
    {
        return Database::all(
            'SELECT n.id, n.name FROM nicu_units n WHERE (? IS NULL OR n.facility_id = ?) AND (? IS NULL OR n.id = ?) ORDER BY n.name',
            [$facility, $facility, $nicu, $nicu]
        );
    }

    private function methodology(string $type): array
    {
        $common = [
            'Data are read directly from the NeoShield database at generation time.',
            'A positive culture is a laboratory finding. Verified events require review by an authorised professional.',
            'Rates use explicit denominators (patient-days, device-days). A rate is blank when the denominator is missing.',
        ];
        return match ($type) {
            'alert_performance' => array_merge($common, ['Review completion = reviewed alerts / alerts created in the period. Average review hours uses the last status change timestamp.']),
            'data_quality' => array_merge($common, ['Completeness compares active admissions with at least one record of each type in the reporting period.']),
            default => $common,
        };
    }

    private function inputDate(string $key): ?string
    {
        $value = (string) (\NeoShield\Core\Http::input($key) ?? '');
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? $value : null;
    }
}
