<?php
declare(strict_types=1);

namespace NeoShield\Controllers;

use NeoShield\Core\Auth;
use NeoShield\Core\Http;
use NeoShield\Services\AnalyticsService;

final class DashboardController
{
    public function overview(): void
    {
        $service = new AnalyticsService();
        $data = $service->overview();
        $data['ai'] = null;
        if (Auth::hasPermission('ai.read')) {
            $data['ai'] = [
                'latest' => \NeoShield\Core\Database::all(
                    'SELECT metric, score, priority, is_anomaly, explanation, created_at FROM model_predictions ORDER BY id DESC LIMIT 5'
                ),
                'service' => (new \NeoShield\Services\AiClient())->health(),
            ];
        }
        Http::json($data);
    }

    public function activity(): void
    {
        $data = (new AnalyticsService())->activity();
        // Researcher and aggregate-only roles never receive patient identifiers.
        if (!Auth::hasPermission('patients.read')) {
            foreach (['signals', 'labs'] as $key) {
                foreach ($data[$key] as $index => $row) {
                    unset($data[$key][$index]['patient_code']);
                }
            }
        }
        Http::json($data);
    }
}
