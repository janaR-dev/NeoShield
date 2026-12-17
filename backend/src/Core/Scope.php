<?php
declare(strict_types=1);

namespace NeoShield\Core;

/**
 * Applies the facility scope of the current user. Administrators, IPC officers
 * with no facility and researchers (aggregated only) can see every facility;
 * unit staff see their own facility.
 */
final class Scope
{
    public static function facilityId(): ?int
    {
        if (Http::$user === null) {
            return null;
        }
        if (in_array(Http::$user['role_code'], ['admin', 'researcher'], true)) {
            return null;
        }
        return isset(Http::$user['facility_id']) && Http::$user['facility_id'] !== null
            ? (int) Http::$user['facility_id']
            : null;
    }

    public static function nicuId(): ?int
    {
        $requested = Http::input('nicu_id');
        if (is_numeric($requested)) {
            return (int) $requested;
        }
        return null;
    }

    /**
     * Builds a reusable WHERE fragment for queries that join nicu_units n.
     * @return array{0:string,1:array}
     */
    public static function nicuSql(string $alias = 'n'): array
    {
        $conditions = [];
        $params = [];
        $facility = self::facilityId();
        if ($facility !== null) {
            $conditions[] = $alias . '.facility_id = ?';
            $params[] = $facility;
        }
        $nicu = self::nicuId();
        if ($nicu !== null) {
            $conditions[] = $alias . '.id = ?';
            $params[] = $nicu;
        }
        return [$conditions === [] ? '1=1' : implode(' AND ', $conditions), $params];
    }

    /** Unit ids the user may read. */
    public static function unitIds(): array
    {
        $facility = self::facilityId();
        $rows = $facility === null
            ? Database::all('SELECT id FROM nicu_units ORDER BY id')
            : Database::all('SELECT id FROM nicu_units WHERE facility_id = ? ORDER BY id', [$facility]);
        return array_map('intval', array_column($rows, 'id'));
    }
}
