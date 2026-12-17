<?php
declare(strict_types=1);

/**
 * NeoShield API integration tests. Runs against a live PHP server and the
 * seeded SQLite database. Synthetic data only.
 *
 * Usage: php tests/api_test.php [base_url]
 */

$base = rtrim($argv[1] ?? 'http://127.0.0.1:8080', '/');
$pass = 0;
$fail = 0;
$failures = [];

function request(string $method, string $path, ?string $token = null, ?array $body = null, bool $raw = false): array
{
    global $base;
    $ch = curl_init($base . $path);
    $headers = ['Accept: application/json'];
    if ($token !== null) {
        $headers[] = 'Authorization: Bearer ' . $token;
    }
    $options = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_TIMEOUT => 15,
    ];
    if ($body !== null) {
        $headers[] = 'Content-Type: application/json';
        $options[CURLOPT_HTTPHEADER] = $headers;
        $options[CURLOPT_POSTFIELDS] = json_encode($body);
    }
    curl_setopt_array($ch, $options);
    $response = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $type = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    curl_close($ch);
    $decoded = $raw ? null : json_decode((string) $response, true);
    return ['status' => $status, 'body' => $decoded, 'raw' => (string) $response, 'type' => $type];
}

function check(string $name, bool $condition, string $detail = ''): void
{
    global $pass, $fail, $failures;
    if ($condition) {
        $pass++;
        echo "  PASS  {$name}\n";
        return;
    }
    $fail++;
    $failures[] = $name . ($detail !== '' ? ' (' . $detail . ')' : '');
    echo "  FAIL  {$name}" . ($detail !== '' ? ' — ' . $detail : '') . "\n";
}

function login(string $email, string $password = 'NeoShield#2026'): ?string
{
    $result = request('POST', '/api/auth/login', null, ['email' => $email, 'password' => $password]);
    return $result['status'] === 200 ? ($result['body']['token'] ?? null) : null;
}

echo "NeoShield API tests against {$base}\n\n";

echo "Health and authentication\n";
$health = request('GET', '/api/health');
check('health endpoint answers 200', $health['status'] === 200);
check('health states ok', ($health['body']['status'] ?? '') === 'ok');

$anonymous = request('GET', '/api/dashboard/overview');
check('protected endpoint rejects anonymous request', $anonymous['status'] === 401);

$badLogin = request('POST', '/api/auth/login', null, ['email' => 'nobody@example.test', 'password' => 'wrong-password']);
check('unknown account cannot sign in', $badLogin['status'] === 401);

$ipcToken = login('ipc@neoshield.demo');
check('IPC officer can sign in', $ipcToken !== null);
$doctorToken = login('doctor@neoshield.demo');
$nurseToken = login('nurse@neoshield.demo');
$labToken = login('lab@neoshield.demo');
$researcherToken = login('research@neoshield.demo');
check('all demo roles can sign in', $doctorToken !== null && $nurseToken !== null && $labToken !== null && $researcherToken !== null);

echo "\nRole-based access control\n";
$nurseAdmin = request('GET', '/api/admin/users', $nurseToken);
check('nurse cannot read user administration', $nurseAdmin['status'] === 403);
$nurseCreate = request('POST', '/api/patients', $nurseToken, ['nicu_id' => 1, 'sex' => 'female', 'gestational_age_weeks' => 34, 'birth_weight_g' => 2000]);
check('nurse cannot create an admission', $nurseCreate['status'] === 403);
$researcherPatients = request('GET', '/api/patients', $researcherToken);
check('researcher cannot read patient records', $researcherPatients['status'] === 403);
$researcherDashboard = request('GET', '/api/dashboard/activity', $researcherToken);
$activity = $researcherDashboard['body']['signals'] ?? [];
$hasPatientCode = false;
foreach ($activity as $signal) {
    if (isset($signal['patient_code'])) {
        $hasPatientCode = true;
    }
}
check('researcher activity feed has no patient identifiers', $researcherDashboard['status'] === 200 && !$hasPatientCode);
$ipcAdmin = request('GET', '/api/admin/users', $ipcToken);
check('IPC officer cannot read user administration', $ipcAdmin['status'] === 403);

echo "\nInput validation\n";
$badAge = request('POST', '/api/patients', $doctorToken, ['nicu_id' => 1, 'sex' => 'female', 'gestational_age_weeks' => 90, 'birth_weight_g' => 2000]);
check('gestational age is validated', $badAge['status'] === 422);
$badWeight = request('POST', '/api/patients', $doctorToken, ['nicu_id' => 1, 'sex' => 'male', 'gestational_age_weeks' => 34, 'birth_weight_g' => 9000]);
check('birth weight is validated', $badWeight['status'] === 422);
$badSex = request('POST', '/api/patients', $doctorToken, ['nicu_id' => 1, 'sex' => 'other', 'gestational_age_weeks' => 34, 'birth_weight_g' => 2000]);
check('sex is validated', $badSex['status'] === 422);
$noAdmission = request('POST', '/api/labs', $labToken, ['admission_id' => 999999, 'specimen_type' => 'blood', 'test_type' => 'Blood culture', 'collected_at' => '2026-01-01 10:00:00']);
check('laboratory record needs an existing admission', $noAdmission['status'] === 422);
$badCsv = request('POST', '/api/labs/import', $labToken, ['csv' => "wrong,header\n1,2"]);
check('CSV import rejects a wrong header', $badCsv['status'] === 422);
$badTemperature = request('POST', '/api/observations', $nurseToken, ['admission_id' => 1, 'temperature_c' => 55]);
check('temperature range is validated', $badTemperature['status'] === 422);

echo "\nCore workflow: admission, laboratory, surveillance, alert review\n";
$created = request('POST', '/api/patients', $doctorToken, [
    'nicu_id' => 1, 'sex' => 'female', 'gestational_age_weeks' => 31.5, 'birth_weight_g' => 1450,
    'reason' => 'suspected sepsis',
]);
check('doctor creates an admission', $created['status'] === 201);
$admissionId = $created['body']['data']['admission_id'] ?? 0;
$admissionCode = $created['body']['data']['admission_code'] ?? '';
check('admission identifier returned', $admissionId > 0 && $admissionCode !== '');

$lab = request('POST', '/api/labs', $labToken, [
    'admission_id' => $admissionId,
    'specimen_type' => 'blood',
    'test_type' => 'Blood culture',
    'collected_at' => gmdate('Y-m-d H:i:s'),
    'is_positive' => true,
    'organism' => 'Klebsiella pneumoniae',
    'results' => [['analyte' => 'CRP', 'value' => '48', 'unit' => 'mg/L']],
]);
check('laboratory record is created', $lab['status'] === 201);
$labId = $lab['body']['id'] ?? 0;
$verify = request('POST', "/api/labs/{$labId}/status", $labToken, ['status' => 'verified']);
check('laboratory record is verified by the laboratory role', $verify['status'] === 200);

$run = request('POST', '/api/surveillance/run', $ipcToken, []);
check('surveillance engine runs', $run['status'] === 200);
$secondRun = request('POST', '/api/surveillance/run', $ipcToken, []);
check('second engine run creates no duplicate signals for the same window', ($secondRun['body']['duplicates_skipped'] ?? 0) > 0);

$alerts = request('GET', '/api/alerts?status=pending&per_page=50', $ipcToken);
check('alert queue loads', $alerts['status'] === 200 && count($alerts['body']['data'] ?? []) > 0);
$target = null;
foreach ($alerts['body']['data'] ?? [] as $alert) {
    if ((int) $alert['admission_id'] === $admissionId) {
        $target = $alert;
        break;
    }
}
check('the new positive culture produced an alert for the admission', $target !== null);
if ($target !== null) {
    $detail = request('GET', '/api/alerts/' . $target['id'], $ipcToken);
    check('alert detail includes the evidence basis', $detail['status'] === 200 && isset($detail['body']['event']));
    $dismissWithoutReason = request('POST', '/api/alerts/' . $target['id'] . '/review', $ipcToken, ['decision' => 'dismiss']);
    check('dismissal without a reason is rejected', $dismissWithoutReason['status'] === 422);
    $review = request('POST', '/api/alerts/' . $target['id'] . '/review', $ipcToken, [
        'decision' => 'open_investigation', 'note' => 'Automated test: positive culture reviewed, investigation opened.', 'title' => 'Test investigation',
    ]);
    check('IPC opens an investigation from the alert', $review['status'] === 200 && ($review['body']['investigation_id'] ?? 0) > 0);
    $investigationId = $review['body']['investigation_id'] ?? 0;
    $action = request('POST', "/api/investigations/{$investigationId}/actions", $ipcToken, [
        'description' => 'Automated test corrective action', 'due_date' => gmdate('Y-m-d', strtotime('+7 days')),
    ]);
    check('corrective action is created', $action['status'] === 201);
    $closeEarly = request('PUT', "/api/investigations/{$investigationId}", $ipcToken, [
        'status' => 'closed', 'findings' => 'Reviewed.', 'closure_notes' => 'Closed for test.',
    ]);
    check('investigation cannot close with an open corrective action', $closeEarly['status'] === 409);
    $actionId = $action['body']['id'] ?? 0;
    $complete = request('PUT', "/api/investigations/{$investigationId}/actions/{$actionId}", $ipcToken, ['status' => 'completed', 'progress' => 100]);
    check('corrective action can be completed', $complete['status'] === 200);
    $close = request('PUT', "/api/investigations/{$investigationId}", $ipcToken, [
        'status' => 'closed', 'findings' => 'Reviewed with the unit team.', 'closure_notes' => 'Actions complete.',
    ]);
    check('investigation closes after actions complete', $close['status'] === 200);
    $history = request('GET', '/api/alerts/' . $target['id'], $ipcToken);
    check('alert is resolved after investigation closure', ($history['body']['alert']['status'] ?? '') === 'resolved');
}

echo "\nAnalytics, AI and reports\n";
$overview = request('GET', '/api/dashboard/overview', $ipcToken);
check('dashboard overview returns KPIs', $overview['status'] === 200 && isset($overview['body']['kpis']['alerts_pending']));
$indicators = request('GET', '/api/surveillance/overview', $ipcToken);
check('surveillance indicators include denominators', $indicators['status'] === 200 && isset($indicators['body']['units'][0]['patient_days']));
$aiAnalytics = request('GET', '/api/ai/analytics', $ipcToken);
check('AI analytics endpoint answers', $aiAnalytics['status'] === 200);
$aiRun = request('POST', '/api/ai/run', $ipcToken, ['metric' => 'positive_culture_rate_per_1000']);
check('anomaly detection runs (model or documented fallback)', $aiRun['status'] === 200 && ($aiRun['body']['saved_predictions'] ?? 0) > 0);
$csv = request('GET', '/api/reports/weekly_surveillance?format=csv', $ipcToken);
check('CSV report exports', $csv['status'] === 200 && str_contains($csv['raw'], 'Weekly surveillance report'));
$pdf = request('GET', '/api/reports/weekly_surveillance?format=pdf', $ipcToken);
check('PDF report exports a valid PDF header', $pdf['status'] === 200 && str_starts_with($pdf['raw'], '%PDF'));
$reportHistory = request('GET', '/api/reports/history', $ipcToken);
check('report history records generated reports', $reportHistory['status'] === 200 && count($reportHistory['body']['data'] ?? []) > 0);
$summary = request('GET', '/api/reports/weekly_surveillance/summary', $ipcToken);
check('report summary is traceable to its sources', $summary['status'] === 200 && isset($summary['body']['sources']));

echo "\nSession handling\n";
$me = request('GET', '/api/auth/me', $ipcToken);
check('session profile is returned', $me['status'] === 200 && ($me['body']['user']['role_code'] ?? '') === 'ipc');
$logout = request('POST', '/api/auth/logout', $ipcToken);
check('logout answers 200', $logout['status'] === 200);
$afterLogout = request('GET', '/api/auth/me', $ipcToken);
check('revoked token is rejected', $afterLogout['status'] === 401);

echo "\nResult: {$pass} passed, {$fail} failed\n";
if ($fail > 0) {
    echo "Failures:\n";
    foreach ($failures as $failure) {
        echo '  - ' . $failure . "\n";
    }
    exit(1);
}
echo "All checks passed. All records used here are synthetic.\n";
