<?php
declare(strict_types=1);

namespace NeoShield\Controllers;

use NeoShield\Core\AuditLogger;
use NeoShield\Core\Database;
use NeoShield\Core\Http;
use NeoShield\Core\Scope;
use NeoShield\Services\AiClient;
use NeoShield\Services\AnalyticsService;
use NeoShield\Services\ReportService;

final class AiController
{
    private const METRICS = ['positive_culture_rate_per_1000', 'alerts', 'surveillance_events'];

    public function analytics(): void
    {
        $analytics = new AnalyticsService();
        $lang = $this->lang();
        $predictions = Database::all(
            'SELECT p.*, m.version AS model_version, n.name AS unit_name
             FROM model_predictions p
             LEFT JOIN model_versions m ON m.id = p.model_version_id
             LEFT JOIN nicu_units n ON n.id = p.nicu_id
             ORDER BY p.id DESC LIMIT 25'
        );
        $anomalies = array_values(array_filter($predictions, static fn ($p) => (int) $p['is_anomaly'] === 1));
        $priorityCounts = [];
        foreach ($anomalies as $row) {
            $key = (string) ($row['priority'] ?? 'unset');
            $priorityCounts[$key] = ($priorityCounts[$key] ?? 0) + 1;
        }
        $buckets = ['0.0-0.2' => 0, '0.2-0.4' => 0, '0.4-0.6' => 0, '0.6-0.8' => 0, '0.8-1.0' => 0];
        foreach ($predictions as $row) {
            $score = (float) $row['score'];
            if ($score < 0.2) {
                $buckets['0.0-0.2']++;
            } elseif ($score < 0.4) {
                $buckets['0.2-0.4']++;
            } elseif ($score < 0.6) {
                $buckets['0.4-0.6']++;
            } elseif ($score < 0.8) {
                $buckets['0.6-0.8']++;
            } else {
                $buckets['0.8-1.0']++;
            }
        }
        $trend = Database::all(
            "SELECT date(created_at) AS label,
                    SUM(CASE WHEN is_anomaly = 1 THEN 1 ELSE 0 END) AS anomalies,
                    COUNT(*) AS scored
             FROM model_predictions WHERE created_at >= datetime('now', '-30 days')
             GROUP BY label ORDER BY label"
        );

        Http::json([
            'service' => (new AiClient())->health(),
            'model' => Database::one('SELECT * FROM model_versions ORDER BY id DESC LIMIT 1'),
            'predictions' => $predictions,
            'summary' => [
                'anomalies_detected' => count($anomalies),
                'scored_points' => count($predictions),
                'by_priority' => $priorityCounts,
                'score_distribution' => array_map(static fn ($label, $value) => ['label' => $label, 'value' => $value], array_keys($buckets), array_values($buckets)),
            ],
            'trend' => array_map(static fn ($r) => [
                'label' => $r['label'],
                'values' => ['Anomalies' => (int) $r['anomalies'], 'Scored points' => (int) $r['scored']],
            ], $trend),
            'features' => $analytics->weeklyFeatures(12),
            'data_quality' => (new ReportService())->completeness(
                gmdate('Y-m-d', strtotime('-29 days')),
                gmdate('Y-m-d'),
                Scope::facilityId(),
                Scope::nicuId(),
                $lang
            ),
        ]);
    }

    public function modelStatus(): void
    {
        Http::json([
            'service' => (new AiClient())->health(),
            'models' => Database::all('SELECT * FROM model_versions ORDER BY id DESC'),
        ]);
    }

    public function run(): void
    {
        $analytics = new AnalyticsService();
        $series = $analytics->weeklyFeatures(26);
        $metric = (string) Http::input('metric', 'positive_culture_rate_per_1000');
        $lang = $this->lang();
        if (!in_array($metric, self::METRICS, true)) {
            Http::error('Unknown metric.', 422);
            return;
        }

        $response = AiClient::call('/anomaly/detect', [
            'metric' => $metric,
            'series' => $series,
            'source' => 'neoshield-php-backend',
            'lang' => $lang,
        ]);

        $usedModel = (string) ($response['model_version'] ?? 'isolation-forest');
        if ($response === null || !isset($response['results'])) {
            $response = $this->statisticalFallback($series, $metric, $lang);
            $usedModel = 'statistical fallback (AI service unavailable)';
        }

        // Register the exact model that produced these predictions, with its real
        // evaluation metrics from the AI service training run.
        $modelVersionId = null;
        $version = isset($response['model_version']) ? (string) $response['model_version'] : null;
        if ($version !== null && $version !== '') {
            $existing = Database::one('SELECT id FROM model_versions WHERE version = ?', [$version]);
            $modelVersionId = $existing !== null ? (int) $existing['id'] : Database::insert(
                'INSERT INTO model_versions (version, algorithm, trained_at, metrics_json, status, notes) VALUES (?,?,?,?,?,?)',
                [
                    $version,
                    'Isolation Forest (NumPy implementation)',
                    (string) ($response['trained_at'] ?? gmdate('Y-m-d H:i:s')),
                    json_encode($response['metrics'] ?? [], JSON_UNESCAPED_SLASHES),
                    'active',
                    'Registered automatically from the AI service after inference.',
                ]
            );
        }
        if ($modelVersionId === null) {
            $latest = Database::scalar('SELECT id FROM model_versions ORDER BY id DESC LIMIT 1');
            $modelVersionId = $latest !== null ? (int) $latest : null;
        }
        $nicuId = Http::intInput('nicu_id') ?: (Scope::unitIds()[0] ?? null);
        $saved = 0;
        $alertsCreated = 0;

        foreach ($response['results'] as $result) {
            if (!is_array($result) || !isset($result['week_start'])) {
                continue;
            }
            $isAnomaly = !empty($result['is_anomaly']);
            $predictionId = Database::insert(
                'INSERT INTO model_predictions (model_version_id, nicu_id, metric, period_start, period_end, score, priority, is_anomaly, explanation, payload_json)
                 VALUES (?,?,?,?,?,?,?,?,?,?)',
                [
                    $modelVersionId !== null ? (int) $modelVersionId : null,
                    $nicuId !== null ? (int) $nicuId : null,
                    $metric,
                    (string) $result['week_start'],
                    (string) ($result['week_end'] ?? $result['week_start']),
                    (float) ($result['score'] ?? 0),
                    (string) ($result['priority'] ?? 'low'),
                    $isAnomaly ? 1 : 0,
                    (string) ($result['explanation'] ?? ''),
                    json_encode($result, JSON_UNESCAPED_SLASHES),
                ]
            );
            $saved++;
            // Only recent high-priority anomalies become reviewable alerts. Historical
            // weeks stay in the model history so the queue does not flood with old signals.
            $recent = strtotime((string) $result['week_start']) >= strtotime('-28 days');
            if ($isAnomaly && $recent && ($result['priority'] ?? '') === 'high' && $nicuId !== null) {
                $alertsCreated += $this->createAnomalyAlert($result, $metric, (int) $nicuId, $predictionId);
            }
        }

        AuditLogger::log('ai.anomaly_run', 'model_predictions', null, ['metric' => $metric, 'predictions' => $saved, 'model' => $usedModel]);
        Http::json([
            'model' => $usedModel,
            'metric' => $metric,
            'saved_predictions' => $saved,
            'alerts_created' => $alertsCreated,
            'results' => $response['results'],
            'limitations' => $response['limitations'] ?? 'Anomaly scores describe statistical deviation in aggregated indicators. They do not diagnose infection in any infant.',
        ]);
    }

    private function createAnomalyAlert(array $result, string $metric, int $nicuId, int $predictionId): int
    {
        $weekStart = (string) $result['week_start'];
        $existing = Database::scalar(
            "SELECT 1 FROM alerts WHERE category = 'ai_anomaly' AND source = ?",
            ['ai:' . $metric . ':' . $weekStart]
        );
        if ($existing !== null) {
            return 0;
        }
        $alertCode = sprintf('AI-%s-%04d', gmdate('ymd'), random_int(1, 9999));
        $alertId = Database::insert(
            'INSERT INTO alerts (alert_code, category, source, severity, priority, nicu_id, explanation, status, sla_due_at)
             VALUES (?,?,?,?,?,?,?,?,?)',
            [
                $alertCode,
                'ai_anomaly',
                'ai:' . $metric . ':' . $weekStart,
                (string) ($result['priority'] === 'high' ? 'high' : 'medium'),
                (string) ($result['priority'] === 'high' ? 1 : 2),
                $nicuId,
                (string) ($result['explanation'] ?? 'An anomaly was detected in an aggregated surveillance indicator.'),
                'new',
                gmdate('Y-m-d H:i:s', time() + 24 * 3600),
            ]
        );
        $this->notifyIpc($nicuId, $alertCode, $alertId);
        AuditLogger::log('ai.alert_created', 'alert', (string) $alertId, ['prediction_id' => $predictionId, 'metric' => $metric]);
        return 1;
    }

    private function notifyIpc(int $nicuId, string $alertCode, int $alertId): void
    {
        $facilityId = Database::scalar('SELECT facility_id FROM nicu_units WHERE id = ?', [$nicuId]);
        foreach (Database::all("SELECT id FROM users WHERE is_active = 1 AND role_code IN ('ipc','hospital_admin') AND (facility_id IS NULL OR facility_id = ?)", [$facilityId]) as $user) {
            Database::insert('INSERT INTO notifications (user_id, title, body, link) VALUES (?,?,?,?)', [
                (int) $user['id'],
                'AI anomaly signal ' . $alertCode,
                'An aggregated surveillance indicator changed in a way that the anomaly model flagged for review.',
                '/alerts/' . $alertId,
            ]);
        }
    }

    /**
     * Works without the AI service: rolling mean and standard deviation over the
     * preceding weeks. It is a simple statistical screen, not the trained model.
     */
    private function statisticalFallback(array $series, string $metric, string $lang = 'en'): array
    {
        $arabic = $lang === 'ar';
        $results = [];
        $values = [];
        foreach ($series as $index => $week) {
            $value = $week[$metric] ?? null;
            if ($value === null) {
                $results[] = [
                    'week_start' => $week['week_start'],
                    'week_end' => $week['week_end'],
                    'value' => null,
                    'score' => 0,
                    'is_anomaly' => false,
                    'priority' => 'low',
                    'explanation' => $arabic
                        ? 'لا توجد قيمة: المقام ناقص لهذا الأسبوع.'
                        : 'No value: the denominator is missing for this week.',
                ];
                continue;
            }
            $value = (float) $value;
            $history = array_slice($values, -8);
            $score = 0.0;
            $isAnomaly = false;
            $explanation = $arabic
                ? 'القيمة داخل النطاق المتوقع للأسابيع الأخيرة.'
                : 'Value is inside the expected range of the recent weeks.';
            if (count($history) >= 4) {
                $mean = array_sum($history) / count($history);
                $variance = 0.0;
                foreach ($history as $h) {
                    $variance += ($h - $mean) ** 2;
                }
                $sd = sqrt($variance / count($history));
                if ($sd > 0) {
                    $z = ($value - $mean) / $sd;
                    $score = min(1, abs($z) / 3);
                    $isAnomaly = abs($z) >= 2.5;
                    $explanation = $arabic
                        ? sprintf(
                            '%s هو %s (متوسط الأسابيع %d الأخيرة: %s، الانحراف المعياري: %s). الأسبوع يبعد %s انحراف معياري عن المتوسط الأخير.',
                            $metric,
                            number_format($value, 3),
                            count($history),
                            number_format($mean, 3),
                            number_format($sd, 3),
                            number_format($z, 2)
                        )
                        : sprintf(
                            '%s is %s (mean of the last %d weeks: %s, standard deviation: %s). The week is %s standard deviations from the recent mean.',
                            $metric,
                            number_format($value, 3),
                            count($history),
                            number_format($mean, 3),
                            number_format($sd, 3),
                            number_format($z, 2)
                        );
                }
            }
            $results[] = [
                'week_start' => $week['week_start'],
                'week_end' => $week['week_end'],
                'value' => $value,
                'score' => round($score, 3),
                'is_anomaly' => $isAnomaly,
                'priority' => $isAnomaly ? ($score >= 0.83 ? 'high' : 'medium') : 'low',
                'explanation' => $explanation,
                'contributors' => [['feature' => $metric, 'value' => $value, 'direction' => $value > ($history ? array_sum($history) / count($history) : $value) ? 'above recent mean' : 'below recent mean']],
                'review_focus' => $arabic
                    ? 'تحقق من اكتمال بيانات الأسبوع وجمع العينات حديثًا وسجلات أيام الأجهزة قبل تفسير التغيّر.'
                    : 'Check data completeness for the week, recent specimen collection, and device-day records before you interpret the change.',
            ];
            $values[] = $value;
        }
        return [
            'results' => $results,
            'limitations' => $arabic
                ? 'شاشة إحصائية بديلة. تعذّر الوصول إلى نموذج غابة العزل المدرّب، لذلك تستخدم الدرجات متوسطًا متحركًا وانحرافًا معياريًا.'
                : 'Fallback statistical screen. The trained Isolation Forest model was not reachable, so scores use a rolling mean and standard deviation.',
        ];
    }

    private function lang(): string
    {
        return strtolower((string) Http::input('lang', 'en')) === 'ar' ? 'ar' : 'en';
    }

    public function summarize(string $id): void
    {
        $investigation = Database::one(
            'SELECT i.*, u.full_name AS lead_name, al.alert_code, al.explanation, al.status AS alert_status, al.nicu_id
             FROM investigations i
             LEFT JOIN users u ON u.id = i.lead_id
             LEFT JOIN alerts al ON al.id = i.alert_id
             WHERE i.id = ?',
            [(int) $id]
        );
        if ($investigation === null) {
            Http::error('Investigation not found.', 404);
            return;
        }
        $actions = Database::all('SELECT description, status, progress, due_date FROM corrective_actions WHERE investigation_id = ?', [(int) $id]);
        $notes = $investigation['alert_id'] !== null
            ? Database::all('SELECT note, created_at FROM alert_notes WHERE alert_id = ?', [(int) $investigation['alert_id']])
            : [];

        $response = AiClient::call('/reports/summarize', [
            'investigation' => $investigation,
            'actions' => $actions,
            'notes' => $notes,
        ]);

        if ($response === null || !isset($response['summary'])) {
            $response = $this->fallbackSummary($investigation, $actions, $notes);
        }
        AuditLogger::log('ai.summary_generated', 'investigation', (string) $id);
        Http::json($response);
    }

    private function fallbackSummary(array $investigation, array $actions, array $notes): array
    {
        $open = array_values(array_filter($actions, static fn ($a) => !in_array($a['status'], ['completed', 'cancelled'], true)));
        $lines = [];
        $lines[] = sprintf('%s (%s) is %s. Lead: %s.', $investigation['title'], $investigation['investigation_code'], str_replace('_', ' ', (string) $investigation['status']), $investigation['lead_name'] ?? 'not assigned');
        if (($investigation['explanation'] ?? '') !== '') {
            $lines[] = 'Trigger: ' . $investigation['explanation'];
        }
        $lines[] = sprintf('%d corrective action(s), %d still open.', count($actions), count($open));
        $lines[] = sprintf('%d alert note(s) on record.', count($notes));
        if (trim((string) ($investigation['findings'] ?? '')) === '') {
            $lines[] = 'Gap: the findings field is empty. Document the review before closure.';
        }
        if ($open !== []) {
            $lines[] = 'Gap: corrective actions must be completed or cancelled before the investigation closes.';
        }
        return [
            'summary' => implode(' ', $lines),
            'generated_by' => 'rule-based summarizer (AI service unavailable)',
            'sources' => ['investigations#' . $investigation['id'], 'corrective_actions:' . count($actions), 'alert_notes:' . count($notes)],
            'gaps' => array_values(array_filter([trim((string) ($investigation['findings'] ?? '')) === '' ? 'Findings are empty.' : null, $open !== [] ? 'Open corrective actions remain.' : null])),
            'note' => 'This summary only reorganises stored records. It adds no clinical interpretation.',
        ];
    }
}
