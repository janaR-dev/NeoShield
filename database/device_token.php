<?php
declare(strict_types=1);

/**
 * Manage read-only keys for wall displays (Arduino + LCD).
 *
 * The key is shown once. Store it in the device sketch, not in git.
 *
 * Run:
 *   php database/device_token.php create "Ward LCD" [facility_id]
 *   php database/device_token.php list
 *   php database/device_token.php revoke <id>
 */

$root = dirname(__DIR__);
require $root . '/backend/src/Core/Config.php';
require $root . '/backend/src/Core/Database.php';

use NeoShield\Core\Config;
use NeoShield\Core\Database;

Config::load($root);

if (!Database::isInstalled()) {
    fwrite(STDERR, "The database is not installed. Run: php database/seed.php\n");
    exit(1);
}

$command = $argv[1] ?? 'help';

if ($command === 'create') {
    $label = $argv[2] ?? 'Wall display';
    $facility = isset($argv[3]) && is_numeric($argv[3]) ? (int) $argv[3] : null;
    if ($facility !== null && Database::scalar('SELECT 1 FROM facilities WHERE id = ?', [$facility]) === null) {
        fwrite(STDERR, "No facility with id " . $facility . ".\n");
        exit(1);
    }
    $token = bin2hex(random_bytes(24));
    Database::insert(
        'INSERT INTO device_tokens (label, token_hash, facility_id) VALUES (?,?,?)',
        [$label, hash('sha256', $token), $facility]
    );
    echo "Device key created for: " . $label . "\n";
    echo "Facility: " . ($facility === null ? 'all facilities' : (string) $facility) . "\n";
    echo "Key (shown once, keep it secret):\n" . $token . "\n";
    exit(0);
}

if ($command === 'list') {
    $rows = Database::all(
        'SELECT d.id, d.label, d.facility_id, d.is_active, d.created_at, d.last_seen_at, f.name AS facility_name
         FROM device_tokens d LEFT JOIN facilities f ON f.id = d.facility_id ORDER BY d.id'
    );
    if ($rows === []) {
        echo "No device keys. Create one with: php database/device_token.php create \"Ward LCD\" 1\n";
        exit(0);
    }
    printf("%-4s %-24s %-22s %-8s %-20s %s\n", 'ID', 'LABEL', 'FACILITY', 'ACTIVE', 'CREATED', 'LAST SEEN');
    foreach ($rows as $row) {
        printf(
            "%-4d %-24s %-22s %-8s %-20s %s\n",
            (int) $row['id'],
            substr((string) $row['label'], 0, 24),
            substr((string) ($row['facility_name'] ?? ('all (' . $row['facility_id'] . ')')), 0, 22),
            (int) $row['is_active'] === 1 ? 'yes' : 'no',
            substr((string) $row['created_at'], 0, 19),
            $row['last_seen_at'] ?? '-'
        );
    }
    exit(0);
}

if ($command === 'revoke') {
    $id = isset($argv[2]) && is_numeric($argv[2]) ? (int) $argv[2] : 0;
    if ($id <= 0) {
        fwrite(STDERR, "Usage: php database/device_token.php revoke <id>\n");
        exit(1);
    }
    Database::query('UPDATE device_tokens SET is_active = 0 WHERE id = ?', [$id]);
    echo "Device key " . $id . " is now inactive.\n";
    exit(0);
}

echo "Usage:\n";
echo "  php database/device_token.php create \"Ward LCD\" [facility_id]\n";
echo "  php database/device_token.php list\n";
echo "  php database/device_token.php revoke <id>\n";
