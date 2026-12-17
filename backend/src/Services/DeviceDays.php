<?php
declare(strict_types=1);

namespace NeoShield\Services;

use NeoShield\Core\Database;

final class DeviceDays
{
    public static function between(int $nicuId, string $deviceType, string $from, string $to): float
    {
        $rows = Database::all(
            "SELECT d.started_at, COALESCE(d.ended_at, datetime('now')) AS ended_at
             FROM device_records d
             JOIN admissions a ON a.id = d.admission_id
             WHERE a.nicu_id = ? AND d.device_type = ?
               AND date(d.started_at) <= ? AND date(COALESCE(d.ended_at, datetime('now'))) >= ?",
            [$nicuId, $deviceType, $to, $from]
        );
        $total = 0.0;
        $windowStart = strtotime($from . ' 00:00:00');
        $windowEnd = strtotime($to . ' 23:59:59');
        foreach ($rows as $row) {
            $start = max(strtotime((string) $row['started_at']), $windowStart);
            $end = min(strtotime((string) $row['ended_at']), $windowEnd);
            if ($end > $start) {
                $total += ($end - $start) / 86400;
            }
        }
        return round($total, 2);
    }
}
