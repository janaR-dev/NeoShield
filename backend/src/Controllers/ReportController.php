<?php
declare(strict_types=1);

namespace NeoShield\Controllers;

use NeoShield\Core\Auth;
use NeoShield\Core\AuditLogger;
use NeoShield\Core\Database;
use NeoShield\Core\Http;
use NeoShield\Services\AiClient;
use NeoShield\Services\ReportFormatter;
use NeoShield\Services\ReportService;

final class ReportController
{
    public function catalog(): void
    {
        $types = $this->lang() === 'ar' ? ReportService::localize(ReportService::TYPES) : ReportService::TYPES;
        Http::json(['data' => $types]);
    }

    public function show(string $type): void
    {
        if (!isset(ReportService::TYPES[$type])) {
            Http::error('Unknown report type.', 404);
            return;
        }
        $service = new ReportService();
        $format = strtolower((string) Http::input('format', 'json'));
        // The built-in PDF font has no Arabic glyphs, so PDF export stays in English.
        $lang = $format === 'pdf' ? 'en' : $this->lang();
        $report = $service->build($type, $lang);
        $fileName = $type . '_' . $report['period']['from'] . '_' . $report['period']['to'];

        $reportId = Database::insert(
            'INSERT INTO report_records (report_type, period_start, period_end, facility_id, nicu_id, generated_by, payload_json, file_name)
             VALUES (?,?,?,?,?,?,?,?)',
            [
                $type,
                $report['period']['from'],
                $report['period']['to'],
                \NeoShield\Core\Scope::facilityId(),
                \NeoShield\Core\Scope::nicuId(),
                (int) Http::$user['id'],
                json_encode($report, JSON_UNESCAPED_SLASHES),
                $fileName . '.' . ($format === 'json' ? 'json' : $format),
            ]
        );
        AuditLogger::log('report.generated', 'report_record', (string) $reportId, ['type' => $type, 'format' => $format]);

        if ($format === 'csv') {
            Http::text(ReportFormatter::csv($report), 'text/csv; charset=utf-8', $fileName . '.csv');
            return;
        }
        if ($format === 'pdf') {
            Http::text(ReportFormatter::pdf($report), 'application/pdf', $fileName . '.pdf');
            return;
        }
        Http::json(['report' => $report, 'report_id' => $reportId]);
    }

    public function history(): void
    {
        $rows = Database::all(
            'SELECT r.id, r.report_type, r.period_start, r.period_end, r.generated_at, r.file_name, u.full_name AS generated_by_name
             FROM report_records r LEFT JOIN users u ON u.id = r.generated_by
             ORDER BY r.id DESC LIMIT 40'
        );
        Http::json(['data' => $rows]);
    }

    /** AI-assisted narrative for a report section; traceable to the report id. */
    public function summarize(string $type): void
    {
        if (!isset(ReportService::TYPES[$type])) {
            Http::error('Unknown report type.', 404);
            return;
        }
        $lang = $this->lang();
        $report = (new ReportService())->build($type, $lang);
        $response = AiClient::call('/reports/summarize-report', ['report' => $report, 'lang' => $lang]);
        $available = $response !== null && isset($response['summary']);
        if (!$available) {
            $bullets = [];
            foreach ($report['sections'] as $section) {
                $bullets[] = $lang === 'ar'
                    ? $section['heading'] . ': ' . count($section['rows']) . ' صفوف.'
                    : $section['heading'] . ': ' . count($section['rows']) . ' row(s).';
            }
            $response = $lang === 'ar'
                ? [
                    'summary' => $report['title'] . ' من ' . $report['period']['from'] . ' إلى ' . $report['period']['to']
                        . '. اكتمال البيانات الكلي: ' . $report['completeness']['overall'] . '. '
                        . implode(' ', $bullets),
                    'generated_by' => 'ملخّص قائم على القواعد (خدمة الذكاء الاصطناعي غير متاحة)',
                    'sources' => ['report:' . $type, 'period:' . $report['period']['from'] . '..' . $report['period']['to']],
                    'note' => 'هذا النص يعيد ترتيب صفوف التقرير فقط. وهو لا يضيف نتائج سريرية.',
                ]
                : [
                    'summary' => 'Report ' . $report['title'] . ' for ' . $report['period']['from'] . ' to ' . $report['period']['to']
                        . '. Overall data completeness: ' . $report['completeness']['overall'] . '. '
                        . implode(' ', $bullets),
                    'generated_by' => 'rule-based summarizer (AI service unavailable)',
                    'sources' => ['report:' . $type, 'period:' . $report['period']['from'] . '..' . $report['period']['to']],
                    'note' => 'This text only reorganises the report rows. It does not add clinical findings.',
                ];
        }
        AuditLogger::log('report.summary_generated', 'report', $type);
        Http::json([
            'summary' => $response['summary'],
            'generated_by' => $response['generated_by'] ?? 'ai-service',
            'sources' => $response['sources'] ?? [],
            'note' => $response['note'] ?? 'Review the summary before you share it.',
            'completeness' => $report['completeness'],
        ]);
    }

    private function lang(): string
    {
        return strtolower((string) Http::input('lang', 'en')) === 'ar' ? 'ar' : 'en';
    }
}
