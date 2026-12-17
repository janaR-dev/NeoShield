<?php
declare(strict_types=1);

/**
 * Apply pending database migrations and the prevention reference rows.
 *
 * Safe to run more than once: each migration file is recorded in
 * schema_migrations, and reference rows use INSERT OR IGNORE.
 *
 * Run: php database/migrate.php
 */

$root = dirname(__DIR__);
require $root . '/backend/src/Core/Config.php';
require $root . '/backend/src/Core/Database.php';

use NeoShield\Core\Config;
use NeoShield\Core\Database;

Config::load($root);
$pdo = Database::connection();

$pdo->exec("CREATE TABLE IF NOT EXISTS schema_migrations (
    version TEXT PRIMARY KEY,
    applied_at TEXT NOT NULL DEFAULT (datetime('now'))
)");

// An older database was built by seed.php before migration tracking existed.
if (Database::scalar("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'roles'") !== null) {
    $pdo->prepare('INSERT OR IGNORE INTO schema_migrations (version) VALUES (?)')->execute(['001_schema.sql']);
}

$applied = 0;
$files = glob($root . '/database/migrations/*.sql') ?: [];
sort($files);
foreach ($files as $file) {
    $version = basename($file);
    if (Database::scalar('SELECT 1 FROM schema_migrations WHERE version = ?', [$version]) !== null) {
        continue;
    }
    $pdo->exec((string) file_get_contents($file));
    $pdo->prepare('INSERT INTO schema_migrations (version) VALUES (?)')->execute([$version]);
    echo 'Applied ' . $version . "\n";
    $applied++;
}

$reference = require $root . '/database/reference_prevention.php';

$permissions = 0;
foreach ($reference['permissions'] as $code) {
    $stmt = $pdo->prepare('INSERT OR IGNORE INTO permissions (code, name) VALUES (?, ?)');
    $stmt->execute([$code, ucwords(str_replace(['.', '_'], [' ', ' '], $code))]);
    $permissions += $stmt->rowCount();
}

$rolePermissions = 0;
foreach ($reference['rolePermissions'] as $permission => $roles) {
    foreach ($roles as $role) {
        if (Database::scalar('SELECT 1 FROM roles WHERE code = ?', [$role]) === null) {
            continue;
        }
        $stmt = $pdo->prepare('INSERT OR IGNORE INTO role_permissions (role_code, permission_code) VALUES (?, ?)');
        $stmt->execute([$role, $permission]);
        $rolePermissions += $stmt->rowCount();
    }
}

$rules = 0;
foreach ($reference['rules'] as [$code, $name, $category, $type, $description, $config, $severity]) {
    $stmt = $pdo->prepare(
        'INSERT OR IGNORE INTO surveillance_rules (code, name, category, rule_type, description, config_json, severity)
         VALUES (?,?,?,?,?,?,?)'
    );
    $stmt->execute([$code, $name, $category, $type, $description, json_encode($config, JSON_UNESCAPED_SLASHES), $severity]);
    $rules += $stmt->rowCount();
}

$indicators = 0;
foreach ($reference['indicators'] as [$code, $name, $category, $numerator, $denominator, $unit]) {
    $stmt = $pdo->prepare(
        'INSERT OR IGNORE INTO surveillance_indicators (code, name, category, numerator_definition, denominator_definition, unit_label)
         VALUES (?,?,?,?,?,?)'
    );
    $stmt->execute([$code, $name, $category, $numerator, $denominator, $unit]);
    $indicators += $stmt->rowCount();
}

echo 'Migrations applied: ' . $applied . "\n";
echo 'New permissions: ' . $permissions . ', role grants: ' . $rolePermissions . "\n";
echo 'New rules: ' . $rules . ', new indicators: ' . $indicators . "\n";
echo "Done.\n";
