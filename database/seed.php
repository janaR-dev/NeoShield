<?php
declare(strict_types=1);

/**
 * NeoShield synthetic data seed.
 *
 * Every person, facility, admission and result created here is SYNTHETIC and
 * must not be used as clinical data. Run: php database/seed.php [--keep]
 */

$root = dirname(__DIR__);
require $root . '/backend/src/Core/Config.php';
require $root . '/backend/src/Core/Database.php';
require $root . '/backend/src/Services/SurveillanceEngine.php';

use NeoShield\Core\Config;
use NeoShield\Core\Database;

Config::load($root);
$dbPath = (string) Config::get('db_path');
$keep = in_array('--keep', $argv ?? [], true);
if (!$keep && is_file($dbPath)) {
    @unlink($dbPath);
    @unlink($dbPath . '-wal');
    @unlink($dbPath . '-shm');
}
if (!is_dir(dirname($dbPath))) {
    mkdir(dirname($dbPath), 0775, true);
}

$pdo = Database::connection();
$pdo->exec("CREATE TABLE IF NOT EXISTS schema_migrations (version TEXT PRIMARY KEY, applied_at TEXT NOT NULL DEFAULT (datetime('now')))");
$migrationFiles = glob($root . '/database/migrations/*.sql') ?: [];
sort($migrationFiles);
foreach ($migrationFiles as $migrationFile) {
    $pdo->exec((string) file_get_contents($migrationFile));
    $pdo->prepare('INSERT OR IGNORE INTO schema_migrations (version) VALUES (?)')->execute([basename($migrationFile)]);
}
$reference = require $root . '/database/reference_prevention.php';
$pdo->exec('PRAGMA foreign_keys = OFF');
$pdo->beginTransaction();

mt_srand(20261210);

$insert = static function (string $table, array $row) use ($pdo): int {
    $columns = array_keys($row);
    $sql = 'INSERT INTO ' . $table . ' (' . implode(',', $columns) . ') VALUES (' . implode(',', array_fill(0, count($columns), '?')) . ')';
    $stmt = $pdo->prepare($sql);
    $stmt->execute(array_values($row));
    return (int) $pdo->lastInsertId();
};

// ---------------------------------------------------------------- reference
$roles = [
    'admin' => ['System Administrator', 'Platform configuration, users, audit.'],
    'hospital_admin' => ['Hospital Administrator / NICU Manager', 'Unit performance and investigation oversight.'],
    'ipc' => ['Infection Prevention and Control Officer', 'Reviews signals, verifies events, leads investigations.'],
    'doctor' => ['Neonatologist / Pediatric Doctor', 'Clinical review and documentation for admissions.'],
    'nurse' => ['Nurse', 'Observations, nursing care, incidents and handover.'],
    'lab' => ['Laboratory Personnel', 'Laboratory results and verification.'],
    'researcher' => ['Researcher / Read-Only Analyst', 'Aggregated, de-identified analytics only.'],
];
foreach ($roles as $code => [$name, $description]) {
    $insert('roles', ['code' => $code, 'name' => $name, 'description' => $description]);
}

$permissions = [
    'dashboard.read', 'patients.read', 'patients.write', 'labs.read', 'labs.write', 'labs.verify',
    'observations.read', 'observations.write', 'surveillance.read', 'surveillance.run', 'surveillance.configure',
    'alerts.read', 'alerts.review', 'investigations.read', 'investigations.write',
    'reports.read', 'reports.generate', 'ai.read', 'ai.run',
    'users.manage', 'facilities.manage', 'settings.manage', 'audit.read', 'analytics.aggregate',
];
foreach ($permissions as $permission) {
    $insert('permissions', ['code' => $permission, 'name' => ucwords(str_replace(['.', '_'], [' ', ' '], $permission))]);
}
foreach ($reference['permissions'] as $permission) {
    if (!in_array($permission, $permissions, true)) {
        $insert('permissions', ['code' => $permission, 'name' => ucwords(str_replace(['.', '_'], [' ', ' '], $permission))]);
        $permissions[] = $permission;
    }
}

$rolePermissions = [
    'admin' => $permissions,
    'hospital_admin' => [
        'dashboard.read', 'patients.read', 'labs.read', 'observations.read', 'surveillance.read',
        'alerts.read', 'alerts.review', 'investigations.read', 'investigations.write',
        'reports.read', 'reports.generate', 'ai.read', 'facilities.manage', 'analytics.aggregate',
    ],
    'ipc' => [
        'dashboard.read', 'patients.read', 'labs.read', 'observations.read', 'surveillance.read',
        'surveillance.run', 'surveillance.configure', 'alerts.read', 'alerts.review',
        'investigations.read', 'investigations.write', 'reports.read', 'reports.generate', 'ai.read', 'ai.run',
    ],
    'doctor' => [
        'dashboard.read', 'patients.read', 'patients.write', 'labs.read', 'observations.read', 'observations.write',
        'surveillance.read', 'alerts.read', 'investigations.read', 'investigations.write', 'reports.read', 'ai.read',
    ],
    'nurse' => [
        'dashboard.read', 'patients.read', 'labs.read', 'observations.read', 'observations.write',
        'surveillance.read', 'alerts.read', 'reports.read',
    ],
    'lab' => [
        'dashboard.read', 'patients.read', 'labs.read', 'labs.write', 'labs.verify', 'observations.read',
        'alerts.read', 'reports.read',
    ],
    'researcher' => ['dashboard.read', 'analytics.aggregate', 'reports.read', 'reports.generate', 'ai.read'],
];
foreach ($rolePermissions as $role => $codes) {
    foreach ($codes as $code) {
        $insert('role_permissions', ['role_code' => $role, 'permission_code' => $code]);
    }
}
foreach ($reference['rolePermissions'] as $permission => $roles) {
    foreach ($roles as $role) {
        if (!in_array($permission, $rolePermissions[$role] ?? [], true)) {
            $insert('role_permissions', ['role_code' => $role, 'permission_code' => $permission]);
        }
    }
}

$facilities = [];
foreach ([
    ['LS', 'Lakeview Regional Referral Hospital', 'Nairobi', 'Kenya'],
    ['MK', 'Mount Kenya Teaching Hospital', 'Nyeri', 'Kenya'],
    ['CG', 'Coast General Hospital', 'Mombasa', 'Kenya'],
] as [$code, $name, $city, $country]) {
    $facilities[$code] = $insert('facilities', ['code' => $code, 'name' => $name, 'city' => $city, 'country' => $country]);
}

$units = [];
foreach ([
    ['LS', 'NICU-A', 'NICU Unit A (level III)', 12],
    ['LS', 'NICU-B', 'NICU Unit B (level II)', 8],
    ['MK', 'NICU-C', 'Neonatal ICU', 10],
    ['CG', 'NICU-D', 'Neonatal ICU', 6],
    ['CG', 'SCBU', 'Special Care Baby Unit', 8],
] as [$facility, $code, $name, $beds]) {
    $units[$code] = $insert('nicu_units', [
        'facility_id' => $facilities[$facility], 'code' => $code, 'name' => $name, 'beds' => $beds,
    ]);
}

$organisms = ['Staphylococcus aureus', 'Klebsiella pneumoniae', 'Escherichia coli', 'Staphylococcus epidermidis',
    'Enterococcus faecalis', 'Pseudomonas aeruginosa', 'Candida albicans', 'Streptococcus agalactiae'];
$organismIds = [];
foreach ($organisms as $name) {
    $organismIds[$name] = $insert('organisms', [
        'name' => $name,
        'gram_stain' => str_contains($name, 'Streptococcus') || str_contains($name, 'Staphylococcus') || str_contains($name, 'Enterococcus') ? 'positive' : 'negative',
    ]);
}

// --------------------------------------------------------------------- users
$password = password_hash('NeoShield#2026', PASSWORD_DEFAULT);
$users = [
    ['Amina Wanjiru', 'admin@neoshield.demo', 'admin', null, null, 'Platform administrator'],
    ['Daniel Otieno', 'manager@neoshield.demo', 'hospital_admin', $facilities['LS'], $units['NICU-A'], 'NICU manager'],
    ['Grace Mwangi', 'ipc@neoshield.demo', 'ipc', $facilities['LS'], $units['NICU-A'], 'IPC officer'],
    ['Dr. Peter Kamau', 'doctor@neoshield.demo', 'doctor', $facilities['LS'], $units['NICU-A'], 'Neonatologist'],
    ['Sarah Achieng', 'nurse@neoshield.demo', 'nurse', $facilities['LS'], $units['NICU-A'], 'NICU nurse'],
    ['Joseph Mutiso', 'lab@neoshield.demo', 'lab', $facilities['LS'], $units['NICU-A'], 'Laboratory technologist'],
    ['Dr. Halima Noor', 'research@neoshield.demo', 'researcher', null, null, 'Health data researcher'],
    ['Dr. Ruth Chepkoech', 'ipc.mk@neoshield.demo', 'ipc', $facilities['MK'], $units['NICU-C'], 'IPC officer'],
    ['Dr. Ali Hassan', 'ipc.cg@neoshield.demo', 'ipc', $facilities['CG'], $units['NICU-D'], 'IPC officer'],
    ['Mary Njeri', 'nurse.mk@neoshield.demo', 'nurse', $facilities['MK'], $units['NICU-C'], 'NICU nurse'],
    ['Dr. Faith Kilonzo', 'doctor.mk@neoshield.demo', 'doctor', $facilities['MK'], $units['NICU-C'], 'Neonatologist'],
    ['Brian Ouma', 'lab.cg@neoshield.demo', 'lab', $facilities['CG'], $units['NICU-D'], 'Laboratory technologist'],
];
$userIds = [];
foreach ($users as [$name, $email, $role, $facilityId, $nicuId, $title]) {
    $id = $insert('users', [
        'full_name' => $name, 'email' => $email, 'password_hash' => $password, 'role_code' => $role,
        'facility_id' => $facilityId, 'nicu_id' => $nicuId, 'is_active' => 1,
    ]);
    $insert('staff_profiles', ['user_id' => $id, 'job_title' => $title, 'registration_no' => 'SYN-' . str_pad((string) $id, 5, '0', STR_PAD_LEFT), 'nicu_id' => $nicuId]);
    $userIds[$email] = $id;
}

foreach ([
    ['alert_sla_hours_critical', '4'],
    ['alert_sla_hours_standard', '24'],
    ['notification_email_enabled', '0'],
    ['surveillance_review_days', '7'],
] as [$key, $value]) {
    $insert('settings', ['key' => $key, 'value' => $value]);
}

// ------------------------------------------------------------------- rules
$rules = [
    ['POS_CULTURE', 'Positive culture needs review', 'laboratory', 'event',
        'A positive culture in blood, CSF or another specimen needs human review before it can be linked to a surveillance event.',
        ['lookback_days' => 14, 'exclude_organisms' => ['Streptococcus agalactiae'], 'exclude_reasons' => ['necrotising enterocolitis']], 'high'],
    ['CRP_RISE', 'Inflammatory marker rise', 'laboratory', 'event',
        'CRP at or above the threshold with a doubling against the previous result.',
        ['analyte' => 'CRP', 'threshold' => 20, 'ratio' => 2, 'window_days' => 7], 'medium'],
    ['FEVER_CLUSTER', 'Repeated high temperature', 'clinical', 'event',
        'Two or more temperature readings at or above the threshold inside the window.',
        ['threshold_temp' => 38.0, 'hours' => 24, 'min_count' => 2], 'medium'],
    ['MISSING_LAB', 'Laboratory data missing', 'data_quality', 'event',
        'An active admission with no laboratory record for the configured number of days.',
        ['days' => 2], 'low'],
    ['CENTRAL_LINE', 'Prolonged central line', 'device', 'event',
        'A central line in place longer than the configured period without device review.',
        ['device' => 'central_line', 'max_days' => 7], 'medium'],
    ['INCIDENT_OPEN', 'Incident without investigation', 'incident', 'event',
        'An incident report still open after the configured period.',
        ['hours' => 72], 'medium'],
    ['UNIT_CULTURE_RATE', 'Unit culture rate above threshold', 'aggregate', 'aggregate',
        'Unit-level positive culture rate per 1000 patient-days above the configured threshold.',
        ['days' => 14, 'threshold_per_1000_patient_days' => 6, 'min_patient_days' => 10], 'high'],
    ['OVERDUE_ACTION', 'Corrective action overdue', 'corrective_action', 'event',
        'A corrective action that passed its due date without completion.',
        ['grace_days' => 0], 'medium'],
];
foreach (array_merge($rules, $reference['rules']) as [$code, $name, $category, $type, $description, $config, $severity]) {
    $insert('surveillance_rules', [
        'code' => $code, 'name' => $name, 'category' => $category, 'rule_type' => $type,
        'description' => $description, 'config_json' => json_encode($config), 'severity' => $severity,
    ]);
}

foreach ([
    ['POS_RATE', 'Positive culture rate', 'laboratory', 'Admissions with at least one positive culture', 'Patient-days in the period', 'per 1000 patient-days'],
    ['REVIEW_COMPLETION', 'Surveillance review completion', 'process', 'Signals reviewed (verified or dismissed)', 'All signals generated', '%'],
    ['CL_UTIL', 'Central line utilisation', 'device', 'Central-line days', 'Patient-days', '%'],
    ['ALERT_REVIEW_TIME', 'Alert review time', 'process', 'Reviewed alerts', 'Hours from alert creation to review', 'hours'],
    ['ACTION_CLOSURE', 'Corrective action closure', 'process', 'Completed corrective actions', 'All corrective actions in period', '%'],
] as [$code, $name, $category, $numerator, $denominator, $unit]) {
    $insert('surveillance_indicators', [
        'code' => $code, 'name' => $name, 'category' => $category,
        'numerator_definition' => $numerator, 'denominator_definition' => $denominator, 'unit_label' => $unit,
    ]);
}
foreach ($reference['indicators'] as [$code, $name, $category, $numerator, $denominator, $unit]) {
    $insert('surveillance_indicators', [
        'code' => $code, 'name' => $name, 'category' => $category,
        'numerator_definition' => $numerator, 'denominator_definition' => $denominator, 'unit_label' => $unit,
    ]);
}

// ----------------------------------------------------------------- patients
$unitCodes = array_keys($units);
$patientSeq = 0;
$admissions = [];
$activeAdmissions = [];
$dischargedAdmissions = [];
$now = time();

for ($i = 0; $i < 120; $i++) {
    $patientSeq++;
    $unitCode = $unitCodes[$i % count($unitCodes)];
    $unitId = $units[$unitCode];
    $facilityId = (int) $pdo->query('SELECT facility_id FROM nicu_units WHERE id = ' . $unitId)->fetchColumn();
    $daysAgo = mt_rand(0, 175);
    $admittedAt = gmdate('Y-m-d H:i:s', $now - $daysAgo * 86400 - mt_rand(0, 20) * 3600);
    $stayDays = mt_rand(3, 30);
    $dischargedAt = $daysAgo > $stayDays && mt_rand(0, 100) < 72
        ? gmdate('Y-m-d H:i:s', strtotime($admittedAt) + $stayDays * 86400)
        : null;
    $status = $dischargedAt === null ? 'active' : 'discharged';
    if ($dischargedAt !== null && strtotime($dischargedAt) > $now - 2 * 86400) {
        $dischargedAt = null;
        $status = 'active';
    }
    $patientCode = sprintf('NS-P%05d', $patientSeq);
    $patientId = $insert('patients', [
        'patient_code' => $patientCode,
        'facility_id' => $facilityId,
        'nicu_id' => $unitId,
        'sex' => mt_rand(0, 1) === 1 ? 'male' : 'female',
        'gestational_age_weeks' => round(mt_rand(260, 400) / 10, 1),
        'birth_weight_g' => mt_rand(700, 3900),
        'birth_date' => substr($admittedAt, 0, 10),
    ]);
    $admissionCode = sprintf('ADM-%s-%04d', date('Ymd', strtotime($admittedAt)), $i + 1);
    $admissionId = $insert('admissions', [
        'admission_code' => $admissionCode,
        'patient_id' => $patientId,
        'nicu_id' => $unitId,
        'admitted_at' => $admittedAt,
        'discharged_at' => $dischargedAt,
        'status' => $status,
        'reason' => ['prematurity', 'respiratory distress', 'suspected sepsis', 'low birth weight', 'feeding difficulty', 'jaundice'][mt_rand(0, 5)],
    ]);
    $admissions[] = ['id' => $admissionId, 'code' => $admissionCode, 'unit_id' => $unitId, 'facility_id' => $facilityId,
        'admitted_at' => $admittedAt, 'discharged_at' => $dischargedAt, 'status' => $status, 'patient_code' => $patientCode];
    if ($status === 'active') {
        $activeAdmissions[] = $admissionId;
    } else {
        $dischargedAdmissions[] = $admissionId;
    }
}

// ------------------------------------------------------- laboratory records
$cultureCount = 0;
foreach ($admissions as $admission) {
    $tests = mt_rand(1, 5);
    $start = strtotime($admission['admitted_at']);
    $end = $admission['discharged_at'] !== null ? strtotime($admission['discharged_at']) : $now;
    for ($t = 0; $t < $tests; $t++) {
        $collected = $start + (int) (($end - $start) * (mt_rand(5, 95) / 100));
        if ($collected > $now) {
            $collected = $now - mt_rand(1, 48) * 3600;
        }
        $isCulture = $t % 2 === 0;
        $specimen = $isCulture ? ['blood', 'blood', 'csf', 'urine', 'swab'][mt_rand(0, 4)] : 'blood';
        $testType = $isCulture ? ($specimen === 'csf' ? 'CSF culture' : ucfirst($specimen) . ' culture') : 'CRP';
        $resultedAt = min($now, $collected + mt_rand(6, 72) * 3600);
        $verified = $collected < $now - 5 * 86400 && mt_rand(0, 100) < 70;
        $status = $resultedAt >= $now - 3600 ? 'pending' : ($verified ? 'verified' : 'resulted');
        $testId = $insert('laboratory_tests', [
            'admission_id' => $admission['id'], 'specimen_type' => $specimen, 'test_type' => $testType,
            'collected_at' => gmdate('Y-m-d H:i:s', $collected),
            'resulted_at' => $status === 'pending' ? null : gmdate('Y-m-d H:i:s', $resultedAt),
            'status' => $status, 'entered_by' => $userIds['lab@neoshield.demo'],
            'verified_by' => $status === 'verified' ? $userIds['lab.cg@neoshield.demo'] : null,
            'notes' => 'Synthetic record for demonstration.',
        ]);
        if ($testType === 'CRP') {
            $raised = mt_rand(0, 100) < 25;
            $value = $raised ? mt_rand(25, 180) : mt_rand(2, 18);
            $insert('laboratory_results', ['test_id' => $testId, 'analyte' => 'CRP', 'value' => (string) $value, 'unit' => 'mg/L', 'flag' => $value > 20 ? 'high' : 'normal']);
            $insert('laboratory_results', ['test_id' => $testId, 'analyte' => 'WBC', 'value' => (string) mt_rand(4000, 24000), 'unit' => 'cells/uL', 'flag' => '']);
        } else {
            $positive = mt_rand(0, 100) < ($collected > $now - 21 * 86400 ? 22 : 12);
            $organism = $organisms[mt_rand(0, count($organisms) - 1)];
            $susceptibility = $positive ? [
                'ampicillin' => mt_rand(0, 1) ? 'S' : 'R',
                'gentamicin' => mt_rand(0, 1) ? 'S' : 'R',
                'meropenem' => mt_rand(0, 100) < 70 ? 'S' : 'R',
            ] : null;
            $isMdro = $positive && ($susceptibility['meropenem'] === 'R' && (mt_rand(0, 100) < 55 || $susceptibility['ampicillin'] === 'R')) ? 1 : 0;
            $insert('culture_isolates', [
                'test_id' => $testId,
                'organism_id' => $positive ? $organismIds[$organism] : null,
                'is_positive' => $positive ? 1 : 0,
                'is_mdro' => $isMdro,
                'susceptibility_json' => $susceptibility !== null ? json_encode($susceptibility) : null,
            ]);
            if ($positive) {
                $cultureCount++;
            }
        }
    }
}

// ------------------------------------------------- observations and devices
foreach ($admissions as $admission) {
    $isActive = $admission['status'] === 'active';
    $days = $isActive ? 8 : 0;
    if ($isActive && mt_rand(0, 100) < 12) {
        // A small group carries a fever cluster so the rule engine has work to do.
        for ($h = 0; $h < 6; $h++) {
            $at = $now - $h * 5 * 3600 - mt_rand(0, 1800);
            $insert('clinical_observations', [
                'admission_id' => $admission['id'], 'recorded_at' => gmdate('Y-m-d H:i:s', $at),
                'temperature_c' => round(38.1 + mt_rand(0, 6) / 10, 1), 'heart_rate' => mt_rand(140, 190),
                'resp_rate' => mt_rand(40, 75), 'weight_g' => mt_rand(900, 3500),
                'oxygen_support' => mt_rand(0, 1) ? 'nasal cannula' : 'none',
                'notes' => 'Temperature above 38 C recorded. Clinical review requested.',
                'recorded_by' => $userIds['nurse@neoshield.demo'],
            ]);
        }
    }
    $ventilated = $isActive && mt_rand(0, 100) < 18;
    $oxygenRise = $ventilated && mt_rand(0, 100) < 30;
    for ($d = 0; $d < $days; $d++) {
        $at = $now - $d * 86400 - mt_rand(0, 8) * 3600;
        $oxygen = $ventilated ? 'ventilator' : ['none', 'nasal cannula', 'CPAP'][mt_rand(0, 2)];
        $fio2 = null;
        $map = null;
        if ($oxygen === 'ventilator' || $oxygen === 'CPAP') {
            $fio2 = 21 + mt_rand(0, 14);
            $map = 6 + mt_rand(0, 4);
            if ($oxygenRise && $d <= 1) {
                // Simulated rise in oxygen need for the ventilator event screen.
                $fio2 += 22;
                $map += 3;
            }
        }
        $insert('clinical_observations', [
            'admission_id' => $admission['id'], 'recorded_at' => gmdate('Y-m-d H:i:s', $at),
            'temperature_c' => round(36.3 + mt_rand(0, 15) / 10, 1), 'heart_rate' => mt_rand(120, 175),
            'resp_rate' => mt_rand(35, 65), 'weight_g' => mt_rand(900, 3600),
            'oxygen_support' => $oxygen, 'fio2' => $fio2, 'map_cmh2' => $map,
            'notes' => 'Routine synthetic observation.', 'recorded_by' => $userIds['nurse@neoshield.demo'],
        ]);
    }
    if (mt_rand(0, 100) < 30) {
        $deviceType = ['central_line', 'central_line', 'ventilator', 'urinary_catheter'][mt_rand(0, 3)];
        $started = strtotime($admission['admitted_at']) + 86400;
        $ended = $admission['discharged_at'] !== null ? strtotime($admission['discharged_at']) : null;
        $insert('device_records', [
            'admission_id' => $admission['id'], 'device_type' => $deviceType,
            'started_at' => gmdate('Y-m-d H:i:s', $started),
            'ended_at' => $ended !== null ? gmdate('Y-m-d H:i:s', min($ended, $now)) : null,
            'necessity_reviewed_at' => $deviceType === 'central_line' && mt_rand(0, 100) < 55
                ? gmdate('Y-m-d H:i:s', min($now, $started + mt_rand(1, 4) * 86400))
                : null,
            'notes' => 'Synthetic device record.',
        ]);
    }
}

// ------------------------------------------------- nursing, handover, incident
$nurses = [$userIds['nurse@neoshield.demo'], $userIds['nurse.mk@neoshield.demo']];
$shift = static fn (int $ts): string => ((int) gmdate('G', $ts) < 7) ? 'night' : ((int) gmdate('G', $ts) < 15 ? 'day' : 'evening');
foreach ($activeAdmissions as $admissionId) {
    $admission = null;
    foreach ($admissions as $candidate) {
        if ($candidate['id'] === $admissionId) {
            $admission = $candidate;
            break;
        }
    }
    for ($d = 0; $d < 3; $d++) {
        $at = $now - $d * 86400 - mt_rand(0, 10) * 3600;
        $insert('nursing_records', [
            'admission_id' => $admissionId, 'shift' => $shift($at),
            'care_notes' => ['Feeds tolerated. Warmth maintained.', 'Monitor alarm reviewed. Infant settled.',
                'Central line dressing checked.', 'Parent counselling done.'][mt_rand(0, 3)],
            'device_present' => mt_rand(0, 100) < 40 ? 1 : 0,
            'device_type' => mt_rand(0, 100) < 40 ? 'central_line' : '',
            'document_status' => mt_rand(0, 100) < 82 ? 'complete' : (mt_rand(0, 1) ? 'pending_review' : 'incomplete'),
            'recorded_by' => $nurses[mt_rand(0, 1)],
            'recorded_at' => gmdate('Y-m-d H:i:s', $at),
        ]);
    }
    $insert('handover_records', [
        'nicu_id' => $admission['unit_id'], 'admission_id' => $admissionId,
        'from_staff' => $userIds['nurse@neoshield.demo'], 'to_staff' => $userIds['nurse.mk@neoshield.demo'],
        'shift_date' => gmdate('Y-m-d', $now - 86400),
        'summary' => 'Synthetic shift handover: stable infant, feeds and observations continued.',
        'tasks_pending' => mt_rand(0, 1) ? 'Repeat CRP in the morning.' : 'None.',
    ]);
}

$incidentCategories = ['device_issue', 'hand_hygiene', 'medication_error', 'documentation_gap', 'equipment_failure'];
for ($i = 0; $i < 14; $i++) {
    $admission = $admissions[mt_rand(0, count($admissions) - 1)];
    $reportedAt = $now - mt_rand(1, 90) * 86400;
    $insert('incident_reports', [
        'nicu_id' => $admission['unit_id'],
        'admission_id' => mt_rand(0, 3) === 0 ? $admission['id'] : null,
        'category' => $incidentCategories[mt_rand(0, count($incidentCategories) - 1)],
        'description' => 'Synthetic incident for demonstration and workflow testing.',
        'severity' => ['low', 'moderate', 'moderate', 'high'][mt_rand(0, 3)],
        'reported_by' => $userIds['nurse@neoshield.demo'],
        'reported_at' => gmdate('Y-m-d H:i:s', $reportedAt),
        'status' => $i < 6 ? 'open' : 'closed',
    ]);
}

// --------------------------------------- historical surveillance and workflow
$statuses = ['new', 'assigned', 'under_review', 'verified', 'dismissed', 'investigation', 'resolved'];
$ipcUsers = [$userIds['ipc@neoshield.demo'], $userIds['ipc.mk@neoshield.demo'], $userIds['ipc.cg@neoshield.demo']];
$eventTypes = [
    ['POS_CULTURE', 'positive_culture_review', 'laboratory', 'high'],
    ['CRP_RISE', 'inflammatory_marker_rise', 'laboratory', 'medium'],
    ['FEVER_CLUSTER', 'temperature_signal', 'clinical', 'medium'],
    ['CENTRAL_LINE', 'device_days_review', 'device', 'medium'],
    ['MISSING_LAB', 'missing_laboratory_data', 'data_quality', 'low'],
];
$historicalAlerts = [];
for ($i = 0; $i < 120; $i++) {
    $admission = $admissions[mt_rand(0, count($admissions) - 1)];
    $detectedAt = $now - mt_rand(2, 175) * 86400 - mt_rand(0, 23) * 3600;
    $template = $eventTypes[mt_rand(0, count($eventTypes) - 1)];
    [$ruleCode, $eventType, $category, $severity] = $template;
    $eventStatus = 'signal';
    $alertStatus = 'new';
    $roll = mt_rand(0, 100);
    if ($detectedAt < $now - 5 * 86400) {
        if ($roll < 55) {
            $eventStatus = 'verified';
            $alertStatus = 'verified';
        } elseif ($roll < 85) {
            $eventStatus = 'dismissed';
            $alertStatus = 'dismissed';
        } else {
            $alertStatus = 'resolved';
            $eventStatus = 'verified';
        }
    } elseif ($roll < 30) {
        $alertStatus = 'under_review';
    } elseif ($roll < 50) {
        $alertStatus = 'assigned';
    }
    $windowKey = gmdate('Ymd', $detectedAt);
    $exists = $pdo->prepare('SELECT 1 FROM surveillance_events WHERE rule_code = ? AND admission_id = ? AND window_key = ?');
    $exists->execute([$ruleCode, $admission['id'], $windowKey]);
    if ($exists->fetchColumn() !== false) {
        continue;
    }
    $eventId = $insert('surveillance_events', [
        'admission_id' => $admission['id'], 'rule_code' => $ruleCode, 'event_type' => $eventType,
        'detected_at' => gmdate('Y-m-d H:i:s', $detectedAt), 'window_key' => $windowKey,
        'basis_json' => json_encode(['synthetic' => true, 'patient_code' => $admission['patient_code']]),
        'status' => $eventStatus,
        'verified_by' => $eventStatus === 'signal' ? null : $ipcUsers[mt_rand(0, 2)],
        'verified_at' => $eventStatus === 'signal' ? null : gmdate('Y-m-d H:i:s', $detectedAt + 3600 * mt_rand(1, 20)),
        'notes' => $eventStatus === 'dismissed' ? 'Reviewed and dismissed: explained by documented clinical context.' : ($eventStatus === 'verified' ? 'Verified by IPC review.' : null),
    ]);
    $alertCode = sprintf('AL-%s-%04d', date('ymd', $detectedAt), $i + 1);
    $alertId = $insert('alerts', [
        'alert_code' => $alertCode, 'category' => $category, 'source' => 'rule:' . $ruleCode,
        'severity' => $severity, 'priority' => $severity === 'high' ? 1 : ($severity === 'medium' ? 2 : 3),
        'nicu_id' => $admission['unit_id'], 'admission_id' => $admission['id'], 'event_id' => $eventId,
        'explanation' => 'Synthetic surveillance signal for demonstration. A positive culture or an unusual indicator needs human review; this is not a diagnosis.',
        'status' => $alertStatus,
        'assigned_to' => in_array($alertStatus, ['new'], true) ? null : $ipcUsers[mt_rand(0, 2)],
        'created_at' => gmdate('Y-m-d H:i:s', $detectedAt),
        'updated_at' => gmdate('Y-m-d H:i:s', $detectedAt + 3600 * mt_rand(0, 30)),
        'sla_due_at' => gmdate('Y-m-d H:i:s', $detectedAt + ($severity === 'high' ? 4 : 24) * 3600),
    ]);
    if ($eventStatus === 'dismissed') {
        $insert('alert_notes', [
            'alert_id' => $alertId, 'author_id' => $ipcUsers[mt_rand(0, 2)],
            'note' => 'Dismissed after review: the clinical record explains the finding. No further action.',
            'created_at' => gmdate('Y-m-d H:i:s', $detectedAt + 7200),
        ]);
    }
    $historicalAlerts[] = ['id' => $alertId, 'status' => $alertStatus, 'severity' => $severity, 'unit_id' => $admission['unit_id'], 'detected' => $detectedAt];
}

// ------------------------------------------------ investigations and actions
$investigationAlerts = array_values(array_filter($historicalAlerts, static fn ($a) => in_array($a['status'], ['investigation', 'resolved'], true)));
$actionStates = ['pending', 'in_progress', 'completed', 'overdue'];
for ($i = 0; $i < 12; $i++) {
    $alert = $investigationAlerts[$i % max(1, count($investigationAlerts))] ?? null;
    if ($alert === null) {
        break;
    }
    $openedAt = $alert['detected'] + 3600 * 6;
    $closed = $i < 6;
    $investigationId = $insert('investigations', [
        'investigation_code' => sprintf('INV-%s-%04d', date('ymd', $openedAt), $i + 1),
        'alert_id' => $alert['id'],
        'title' => ['Cluster review', 'Line-care practice review', 'Hand hygiene review', 'Laboratory follow-up review'][$i % 4] . ' ' . ($i + 1),
        'status' => $closed ? 'closed' : ['open', 'in_progress', 'pending_review'][$i % 3],
        'lead_id' => $ipcUsers[$i % 3],
        'opened_at' => gmdate('Y-m-d H:i:s', $openedAt),
        'closed_at' => $closed ? gmdate('Y-m-d H:i:s', $openedAt + 86400 * mt_rand(2, 12)) : null,
        'findings' => $closed ? 'Review completed. Findings recorded against the surveillance evidence. No further cases linked to this signal.' : 'Review in progress. Evidence is being collected with the unit team.',
        'closure_notes' => $closed ? 'Closed with documented findings and completed corrective actions.' : null,
        'root_cause_json' => $closed ? json_encode([
            'factors' => [$i % 2 === 0 ? 'line_care' : 'hand_hygiene', 'staffing'],
            'note' => 'Root cause review with the unit team. Contributing factors recorded before closure.',
        ]) : null,
    ]);
    $insert('investigation_assignments', ['investigation_id' => $investigationId, 'user_id' => $ipcUsers[$i % 3], 'team_role' => 'lead']);
    $insert('investigation_assignments', ['investigation_id' => $investigationId, 'user_id' => $userIds['nurse@neoshield.demo'], 'team_role' => 'member']);
    $actions = mt_rand(1, 3);
    for ($a = 0; $a < $actions; $a++) {
        $state = $closed ? 'completed' : $actionStates[mt_rand(0, 3)];
        $progress = $state === 'completed' ? 100 : ($state === 'overdue' ? mt_rand(10, 80) : mt_rand(0, 70));
        $insert('corrective_actions', [
            'investigation_id' => $investigationId,
            'description' => ['Refresh hand hygiene training for the unit.', 'Audit central-line dressing changes for two weeks.',
                'Add missing laboratory fields to the documentation checklist.', 'Review device-day documentation with the shift lead.'][mt_rand(0, 3)],
            'owner_id' => $i % 2 === 0 ? $userIds['manager@neoshield.demo'] : $ipcUsers[$i % 3],
            'due_date' => gmdate('Y-m-d', $closed ? $openedAt + 86400 * 7 : $now + mt_rand(-8, 14) * 86400),
            'status' => $state,
            'progress' => $progress,
            'completed_at' => $state === 'completed' ? gmdate('Y-m-d H:i:s', $openedAt + 86400 * 6) : null,
            'notes' => 'Synthetic corrective action.',
        ]);
    }
    if ($closed) {
        $pdo->prepare('UPDATE alerts SET status = ?, updated_at = ? WHERE id = ?')
            ->execute(['resolved', gmdate('Y-m-d H:i:s', $openedAt + 86400 * 12), $alert['id']]);
    }
}

// ---------------------------------------- line-associated and resistant cases
// A small set of positive blood cultures taken while a central line was in
// place, so the line infection rule and its rate have demonstration data.
$lineAdmissions = Database::all(
    "SELECT d.admission_id, MIN(d.started_at) AS started_at, a.nicu_id
     FROM device_records d JOIN admissions a ON a.id = d.admission_id
     WHERE d.device_type = 'central_line' AND d.ended_at IS NULL AND a.status = 'active'
       AND d.started_at <= datetime('now', '-3 days')
     GROUP BY d.admission_id ORDER BY d.id LIMIT 5"
);
foreach ($lineAdmissions as $index => $line) {
    $collectedAt = $now - (1 + $index) * 86400;
    $testId = $insert('laboratory_tests', [
        'admission_id' => $line['admission_id'], 'specimen_type' => 'blood', 'test_type' => 'Blood culture',
        'collected_at' => gmdate('Y-m-d H:i:s', $collectedAt),
        'resulted_at' => gmdate('Y-m-d H:i:s', $collectedAt + 36 * 3600),
        'status' => 'verified', 'entered_by' => $userIds['lab@neoshield.demo'],
        'verified_by' => $userIds['lab.cg@neoshield.demo'],
        'notes' => 'Synthetic line-associated culture for demonstration.',
    ]);
    $organism = ['Staphylococcus aureus', 'Klebsiella pneumoniae', 'Staphylococcus epidermidis', 'Escherichia coli'][$index % 4];
    $resistant = $index === 1 || $index === 4;
    $insert('culture_isolates', [
        'test_id' => $testId, 'organism_id' => $organismIds[$organism], 'is_positive' => 1,
        'is_mdro' => $resistant ? 1 : 0,
        'susceptibility_json' => json_encode([
            'ampicillin' => $resistant ? 'R' : 'S',
            'gentamicin' => $resistant ? 'R' : 'S',
            'meropenem' => $resistant ? 'R' : 'S',
        ]),
    ]);
}

// Two confirmed cultures with the same organism in one unit, so the cluster
// rule has demonstration data.
$clusterUnit = (int) Database::scalar("SELECT id FROM nicu_units WHERE code = 'NICU-A'");
$clusterAdmissions = Database::all(
    'SELECT id FROM admissions WHERE nicu_id = ? AND status = ? ORDER BY id LIMIT 2',
    [$clusterUnit, 'active']
);
foreach ($clusterAdmissions as $clusterIndex => $clusterAdmission) {
    $collectedAt = $now - (5 + $clusterIndex * 4) * 86400;
    $testId = $insert('laboratory_tests', [
        'admission_id' => (int) $clusterAdmission['id'], 'specimen_type' => 'blood', 'test_type' => 'Blood culture',
        'collected_at' => gmdate('Y-m-d H:i:s', $collectedAt),
        'resulted_at' => gmdate('Y-m-d H:i:s', $collectedAt + 30 * 3600),
        'status' => 'verified', 'entered_by' => $userIds['lab@neoshield.demo'],
        'verified_by' => $userIds['lab.cg@neoshield.demo'],
        'notes' => 'Synthetic cluster culture for demonstration.',
    ]);
    $insert('culture_isolates', [
        'test_id' => $testId, 'organism_id' => $organismIds['Staphylococcus aureus'], 'is_positive' => 1,
        'is_mdro' => 0,
        'susceptibility_json' => json_encode(['ampicillin' => 'S', 'gentamicin' => 'S', 'meropenem' => 'S']),
    ]);
}

// ------------------------------------------------ prevention and quality data
// Ventilated infants with a recorded rise in oxygen need, so the ventilator
// event screen has demonstration data.
$ventAdmissions = Database::all(
    "SELECT d.admission_id FROM device_records d JOIN admissions a ON a.id = d.admission_id
     WHERE d.device_type = 'ventilator' AND d.ended_at IS NULL AND a.status = 'active'
     GROUP BY d.admission_id ORDER BY d.id LIMIT 3"
);
foreach ($ventAdmissions as $vent) {
    $series = [[40, 30, 7.5], [30, 32, 7.0], [20, 55, 10.0], [10, 60, 11.0]];
    foreach ($series as [$hoursAgo, $fio2, $map]) {
        $insert('clinical_observations', [
            'admission_id' => $vent['admission_id'],
            'recorded_at' => gmdate('Y-m-d H:i:s', $now - $hoursAgo * 3600),
            'temperature_c' => 36.8, 'heart_rate' => 150, 'resp_rate' => 55,
            'oxygen_support' => 'ventilator', 'fio2' => $fio2, 'map_cmh2' => $map,
            'notes' => 'Ventilator observation. Synthetic record for the event screen.',
            'recorded_by' => $userIds['nurse@neoshield.demo'],
        ]);
    }
}

$unitIds = array_values($units);
$auditRoles = ['nurse', 'doctor', 'midwife', 'support_worker'];
foreach ($unitIds as $unitId) {
    for ($a = 0; $a < 8; $a++) {
        $auditAt = $now - ($a * 8 + mt_rand(0, 3)) * 86400;
        $observed = mt_rand(18, 40);
        $compliant = (int) round($observed * (mt_rand(70, 97) / 100));
        $insert('hand_hygiene_audits', [
            'nicu_id' => $unitId, 'audit_date' => gmdate('Y-m-d', $auditAt),
            'shift' => ['day', 'evening', 'night'][mt_rand(0, 2)],
            'staff_role' => $auditRoles[mt_rand(0, count($auditRoles) - 1)],
            'moments_observed' => $observed, 'moments_compliant' => $compliant,
            'auditor_id' => $ipcUsers[mt_rand(0, 2)],
            'notes' => 'Direct observation audit. Synthetic record for demonstration.',
        ]);
    }
}

$centralLineRows = Database::all(
    "SELECT DISTINCT d.admission_id, a.nicu_id FROM device_records d JOIN admissions a ON a.id = d.admission_id
     WHERE d.device_type = 'central_line'"
);
$checklistItems = ['hand_hygiene', 'skin_antisepsis', 'barrier_precautions', 'dressing_intact', 'hub_scrub', 'tubing_change'];
foreach ($centralLineRows as $index => $row) {
    $checks = mt_rand(1, 2);
    for ($c = 0; $c < $checks; $c++) {
        $checkedOn = $now - ($c * 6 + mt_rand(0, 4) + ($index % 5 === 0 ? 9 : 0)) * 86400;
        $passed = 0;
        $checklist = [];
        foreach ($checklistItems as $item) {
            $ok = mt_rand(0, 100) < 88;
            $checklist[$item] = $ok;
            $passed += $ok ? 1 : 0;
        }
        $insert('bundle_checks', [
            'nicu_id' => $row['nicu_id'], 'admission_id' => $row['admission_id'],
            'bundle_type' => 'central_line_maintenance',
            'checked_on' => gmdate('Y-m-d', $checkedOn),
            'checklist_json' => json_encode($checklist),
            'items_total' => count($checklistItems), 'items_passed' => $passed,
            'passed' => $passed === count($checklistItems) ? 1 : 0,
            'checked_by' => $ipcUsers[mt_rand(0, 2)],
            'notes' => 'Line maintenance bundle check. Synthetic record.',
        ]);
    }
}

foreach ($unitIds as $unitId) {
    for ($c = 0; $c < 3; $c++) {
        $auditAt = $now - ($c * 9 + mt_rand(0, 2)) * 86400;
        $checked = mt_rand(10, 20);
        $passed = (int) round($checked * (mt_rand(85, 100) / 100));
        $insert('cleaning_audits', [
            'nicu_id' => $unitId,
            'area' => ['patient bed space', 'shared equipment', 'hand hygiene station', 'utility room'][mt_rand(0, 3)],
            'audit_date' => gmdate('Y-m-d', $auditAt),
            'items_checked' => $checked, 'items_passed' => $passed,
            'issues' => $passed === $checked ? null : 'One or more surfaces failed the cleaning check. Re-clean and re-audit.',
            'auditor_id' => $ipcUsers[mt_rand(0, 2)],
        ]);
    }
}

$pathogens = ['Measles', 'Varicella zoster', 'Pertussis', 'Influenza A', 'SARS-CoV-2', 'MRSA'];
$exposurePool = array_values(array_filter(
    $admissions,
    static fn (array $admission): bool => $admission['facility_id'] === $facilities['LS']
));
for ($e = 0; $e < 6; $e++) {
    $admission = $exposurePool[mt_rand(0, count($exposurePool) - 1)];
    $exposedOn = $now - mt_rand(1, 20) * 86400 - mt_rand(0, 12) * 3600;
    $isolation = $e < 4 ? 1 : 0;
    $insert('exposure_events', [
        'nicu_id' => $admission['unit_id'], 'admission_id' => $admission['id'],
        'pathogen' => $pathogens[$e],
        'exposure_type' => ['patient', 'staff', 'visitor'][mt_rand(0, 2)],
        'exposed_on' => gmdate('Y-m-d H:i:s', $exposedOn),
        'isolation_started' => $isolation,
        'isolation_type' => $isolation ? ['contact', 'droplet', 'airborne'][mt_rand(0, 2)] : null,
        'notes' => 'Synthetic exposure record for surveillance review.',
        'reported_by' => $ipcUsers[mt_rand(0, 2)],
    ]);
}

$antimicrobials = ['Ampicillin', 'Gentamicin', 'Cefotaxime', 'Meropenem', 'Vancomycin'];
foreach ($admissions as $index => $admission) {
    if ($index % 5 === 0) {
        continue;
    }
    $courses = $admission['status'] === 'active' ? 1 : mt_rand(1, 2);
    for ($c = 0; $c < $courses; $c++) {
        $start = strtotime((string) $admission['admitted_at']) + mt_rand(1, 4) * 86400;
        $end = $admission['discharged_at'] !== null ? strtotime((string) $admission['discharged_at']) : null;
        $ongoing = $admission['status'] === 'active' && $c === 0;
        $insert('antimicrobial_use', [
            'admission_id' => $admission['id'],
            'drug_name' => $antimicrobials[mt_rand(0, count($antimicrobials) - 1)],
            'started_on' => gmdate('Y-m-d', min($start, $now)),
            'ended_on' => $ongoing ? null : gmdate('Y-m-d', min($end ?? $now, $start + mt_rand(3, 10) * 86400)),
            'indication' => ['suspected sepsis', 'confirmed culture', 'surgical prophylaxis'][mt_rand(0, 2)],
            'created_by' => $userIds['doctor@neoshield.demo'],
        ]);
    }
}

// A few platform notifications
foreach ($ipcUsers as $ipcId) {
    $insert('notifications', [
        'user_id' => $ipcId, 'title' => 'Welcome to NeoShield',
        'body' => 'This demo environment contains synthetic data only. Start with the surveillance dashboard.',
        'link' => '/dashboard',
    ]);
}

$pdo->commit();
$pdo->exec('PRAGMA foreign_keys = ON');

// Run the real rule engine once so the alert queue contains fresh signals.
$engine = new NeoShield\Services\SurveillanceEngine();
$result = $engine->run();

// A few line infection signals are verified in the demo record, so the rate
// has a value. In a real unit a person does this in the alert review.
$verifiedLineSignals = 0;
foreach (Database::all("SELECT id FROM surveillance_events WHERE rule_code = 'CLABSI' AND status = 'signal' ORDER BY id LIMIT 3") as $row) {
    Database::query(
        'UPDATE surveillance_events SET status = ?, verified_by = ?, verified_at = ?, notes = ? WHERE id = ?',
        ['verified', $userIds['ipc@neoshield.demo'], gmdate('Y-m-d H:i:s'), 'Reviewed and verified by IPC in the demo record.', (int) $row['id']]
    );
    Database::query("UPDATE alerts SET status = 'verified', updated_at = ? WHERE event_id = ?", [gmdate('Y-m-d H:i:s'), (int) $row['id']]);
    $verifiedLineSignals++;
}

$counts = [];
foreach (['facilities', 'nicu_units', 'users', 'patients', 'admissions', 'laboratory_tests', 'clinical_observations',
             'device_records', 'nursing_records', 'incident_reports', 'surveillance_events', 'alerts',
             'investigations', 'corrective_actions', 'model_predictions'] as $table) {
    $counts[$table] = (int) Database::scalar('SELECT COUNT(*) FROM ' . $table);
}

echo "NeoShield synthetic database created.\n";
foreach ($counts as $table => $count) {
    echo '  ' . str_pad($table, 24) . $count . "\n";
}
echo 'Rule engine signals created: ' . $result['signals_created'] . ' (duplicates skipped: ' . $result['duplicates_skipped'] . ")\n";
echo 'Line infection signals verified in the demo record: ' . $verifiedLineSignals . "\n";
echo "Demo password for every account: NeoShield#2026\n";
