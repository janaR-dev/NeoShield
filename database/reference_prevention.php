<?php
declare(strict_types=1);

/**
 * Reference rows for the prevention module.
 *
 * Shared by database/seed.php (fresh demo database) and database/migrate.php
 * (existing database) so the rule definitions exist in exactly one place.
 *
 * A rule only creates a SIGNAL. A person still reviews it.
 */

$rules = [
    ['CLABSI', 'Central line bloodstream infection review', 'device', 'event',
        'A positive blood culture in an infant with a central line in place for the configured minimum number of days. Numerator for the line-infection rate.',
        ['lookback_days' => 14, 'min_line_days' => 2], 'high'],
    ['OUTBREAK_CLUSTER', 'Possible organism cluster', 'aggregate', 'aggregate',
        'The same organism found in several different infants in one unit inside the window. Points to a possible outbreak that needs review.',
        ['days' => 14, 'min_patients' => 2, 'ignore_organisms' => ['Staphylococcus epidermidis']], 'high'],
    ['NEW_ORGANISM', 'Organism new to the unit', 'aggregate', 'aggregate',
        'An organism found in the unit that has not been recorded there in the baseline period. Possible new introduction or outbreak signal.',
        ['recent_days' => 30, 'baseline_days' => 365], 'high'],
    ['MDRO_NEW', 'New resistant organism', 'laboratory', 'event',
        'A multi-drug resistant isolate in an infant with no earlier resistant isolate of the same organism in this admission.',
        ['days' => 7], 'high'],
    ['HH_LOW', 'Hand hygiene compliance below target', 'prevention', 'aggregate',
        'Direct observation compliance below the target over the audit window. A leading indicator of cross-transmission risk.',
        ['days' => 30, 'threshold_pct' => 80, 'min_moments' => 20], 'medium'],
    ['LINE_NO_REVIEW', 'Central line need not reviewed', 'device', 'event',
        'A central line in place with no documented necessity review in the last 24 hours.',
        ['hours' => 24], 'medium'],
    ['VAE_SCREEN', 'Ventilator event screen', 'device', 'event',
        'A rise in inspired oxygen or mean airway pressure while ventilated. Screen only; a person decides what the change means.',
        ['window_hours' => 48, 'fio2_rise' => 15, 'map_rise' => 2], 'medium'],
    ['BUNDLE_GAP', 'Care bundle check missing or failed', 'prevention', 'event',
        'An active line or ventilator with no bundle checklist in the configured period, or a checklist that failed an item.',
        ['days' => 7], 'medium'],
    ['EXPOSURE_NO_ISOLATION', 'Exposure without isolation', 'prevention', 'event',
        'A recorded exposure with no isolation or cohorting step inside the configured response time.',
        ['hours' => 12], 'high'],
    ['CLEANING_GAP', 'Environmental cleaning gap', 'prevention', 'aggregate',
        'A unit with no cleaning audit in the period, or a pass rate below the target. Environment is part of prevention.',
        ['days' => 7, 'low_days' => 30, 'threshold_pct' => 90], 'medium'],
    ['ANTIBIOTIC_USE', 'Antimicrobial use above threshold', 'prevention', 'aggregate',
        'Antimicrobial days per 1000 patient-days above the target. Supports antibiotic stewardship review.',
        ['days' => 30, 'threshold_per_1000_patient_days' => 300, 'min_patient_days' => 10], 'medium'],
];

$indicators = [
    ['CLABSI_RATE', 'Central line infection rate', 'device',
        'Verified line-associated bloodstream infection signals (rule CLABSI)', 'Central line-days', 'per 1000 line-days'],
    ['HH_COMPLIANCE', 'Hand hygiene compliance', 'prevention',
        'Compliant hand hygiene moments', 'Observed hand hygiene moments', '%'],
    ['BUNDLE_COMPLIANCE', 'Care bundle compliance', 'prevention',
        'Bundle checklist items passed', 'Bundle checklist items checked', '%'],
    ['ANTIBIOTIC_DAYS', 'Antimicrobial days', 'prevention',
        'Antimicrobial therapy days', 'Patient-days', 'per 1000 patient-days'],
    ['VAE_SIGNALS', 'Ventilator event signals', 'device',
        'Ventilator event signals (rule VAE_SCREEN)', 'Ventilator-days', 'per 1000 ventilator-days'],
];

$permissions = ['prevention.read', 'prevention.write'];

$rolePermissions = [
    'prevention.read' => ['admin', 'hospital_admin', 'ipc', 'doctor', 'nurse', 'lab'],
    'prevention.write' => ['admin', 'ipc', 'doctor', 'nurse'],
];

return compact('rules', 'indicators', 'permissions', 'rolePermissions');
