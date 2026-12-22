<?php

namespace DreamFactory\Core\Statistics;

/**
 * The typed dimension schema shared by stat_bucket, stat_hop, stat_hour, stat_day and stat_adjust.
 *
 * normalize() casts every value by SCHEMA and maps unknown enumeration values to 'other', so the same dimensions give
 * the same dims_key and the same digests whatever the database driver returned (strings from pdo_sqlsrv, booleans
 * from PostgreSQL, integers from MySQL/SQLite).
 */
final class Dims
{
    /** Dimension columns in table order: name => [type, max length (strings)]. */
    public const SCHEMA = [
        'kind'         => ['s', 1],
        'channel'      => ['s', 12],
        'origin'       => ['s', 12],
        'service_id'   => ['i', 0],
        'service_name' => ['s', 64],
        'service_type' => ['s', 40],
        'verb'         => ['s', 8],
        'status'       => ['i', 0],
        'stop'         => ['s', 8],
        'cache_hit'    => ['b', 0],
        'requestor'    => ['i', 0],
        'app_id'       => ['i', 0],
        'role_id'      => ['i', 0],
        'admin'        => ['b', 0],
        'agent'        => ['b', 0],
        'mcp_method'   => ['s', 16],
        'tool'         => ['s', 64],
        'outcome'      => ['s', 8],
        'flags'        => ['i', 0],
    ];

    public const MEASURES = ['n', 'units', 'bytes', 'dur_ms', 'slow', 'n_err'];

    /** Fixed value sets; anything else becomes 'other'. '' is allowed where listed. */
    public const ENUMS = [
        'kind'       => ['e', 'i', 'x'],
        'channel'    => ['api', 'mcp', 'ai_gw', 'graphql', 'storage', 'agent', 'script', 'other'],
        'origin'     => [
            'ext', 'script', 'mcp', 'chat', 'data_chat', 'ai', 'builder', 'graphql', 'ai_gw', 'agent', 'internal',
            'scheduler', 'subscription', 'console', 'other',
        ],
        'verb'       => ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'HEAD', 'OPTIONS', '*', '', 'other'],
        'stop'       => ['service', 'auth', 'access', 'limit', 'route', 'pre', '', 'other'],
        'mcp_method' => [
            '', 'initialize', 'tools/list', 'tools/call', 'resources', 'prompts', 'notification', 'ping', 'other',
        ],
        'outcome'    => ['', 'ok', 'error', 'denied', 'unknown', 'other'],
    ];

    /** Responses at or above this duration count as slow. */
    public const SLOW_MS = 1000;

    /** Tool values that are not tool names. */
    public const TOOL_UNKNOWN = '~unknown';
    public const TOOL_OTHER = '~other';

    /**
     * Returns the dimension values of $row (any extra keys are ignored), typed and in SCHEMA order.
     */
    public static function normalize(array $row): array
    {
        $out = [];
        foreach (self::SCHEMA as $k => [$type, $max]) {
            $v = $row[$k] ?? null;
            if ($type === 's') {
                $v = is_string($v) ? $v : (is_scalar($v) ? (string)$v : '');
                if ($k === 'kind' && $v === '') {
                    $v = 'e';
                }
                if (isset(self::ENUMS[$k])) {
                    if ($k === 'verb') {
                        $v = strtoupper($v);
                    }
                    if (!in_array($v, self::ENUMS[$k], true)) {
                        $v = $k === 'kind' ? 'e' : 'other';
                    }
                } elseif (strlen($v) > $max) {
                    $v = LineFormat::clean($v, $max);
                }
            } elseif ($type === 'b') {
                $v = self::int($v) !== 0 ? 1 : 0;
            } else {
                $v = self::int($v);
            }
            $out[$k] = $v;
        }

        return $out;
    }

    /** dims_key: md5 of the canonical form of the normalised dimensions. */
    public static function key(array $row): string
    {
        return md5(Canonical::encode(self::normalize($row)));
    }

    /** Measures of $row as integers (missing ones are 0). */
    public static function measures(array $row): array
    {
        $out = [];
        foreach (self::MEASURES as $m) {
            $out[$m] = self::int($row[$m] ?? 0);
        }

        return $out;
    }

    /** Adds the measures of $b to $a. */
    public static function add(array $a, array $b): array
    {
        foreach (self::MEASURES as $m) {
            $a[$m] = ($a[$m] ?? 0) + self::int($b[$m] ?? 0);
        }

        return $a;
    }

    /**
     * Dimensions (in SCHEMA order, not yet normalised) and measures of one decoded segment line
     * (LineFormat::decode). Names are not resolved here.
     */
    public static function fromLine(array $l): array
    {
        $dims = [
            'kind'         => $l['kind'],
            'channel'      => $l['channel'],
            'origin'       => $l['origin'],
            'service_id'   => $l['svc_id'],
            'service_name' => $l['svc_name'],
            'service_type' => $l['svc_type'],
            'verb'         => $l['verb'],
            'status'       => $l['status'],
            'stop'         => $l['stop'],
            'cache_hit'    => $l['cache'],
            'requestor'    => $l['requestor'],
            'app_id'       => $l['app_id'],
            'role_id'      => $l['role_id'],
            'admin'        => $l['admin'],
            'agent'        => $l['agent_id'] > 0 ? 1 : 0,
            'mcp_method'   => $l['mcp_method'],
            'tool'         => $l['tool'],
            'outcome'      => $l['outcome'],
            'flags'        => $l['flags'],
        ];
        $measures = self::lineMeasures($l);

        return $dims + $measures;
    }

    /**
     * Measures of one decoded segment line: bytes, duration and slow only for entries; errors are 5xx statuses. A line
     * for several requests holds their total duration and either only slow ones or none (see Standby::compact()).
     */
    public static function lineMeasures(array $l): array
    {
        return self::measuresOf($l['kind'], (int)$l['status'], (int)$l['n'], (int)$l['units'], (int)$l['bytes'],
            (int)$l['dur_ms']);
    }

    public static function measuresOf(string $kind, int $status, int $n, int $units, int $bytes, int $dur): array
    {
        $isEntry = $kind === LineFormat::KIND_ENTRY;

        return [
            'n'      => $n,
            'units'  => $units,
            'bytes'  => $isEntry ? $bytes : 0,
            'dur_ms' => $isEntry ? $dur : 0,
            'slow'   => ($isEntry && $dur >= self::SLOW_MS * max(1, $n)) ? $n : 0,
            'n_err'  => ($kind !== LineFormat::KIND_SCRIPT && $status >= 500) ? $n : 0,
        ];
    }

    /** Status class used when the collapse level reaches exact statuses: 200, 300, 400, 500 (0 stays 0). */
    public static function statusClass(int $status): int
    {
        return $status >= 100 ? intdiv($status, 100) * 100 : $status;
    }

    /** Integer value of a column whatever the driver returned. */
    public static function int(mixed $v): int
    {
        if (is_int($v)) {
            return $v;
        }
        if (is_bool($v)) {
            return $v ? 1 : 0;
        }
        if (is_numeric($v)) {
            return (int)$v;
        }
        if ($v === 't' || $v === 'true') {
            return 1;
        }

        return 0;
    }
}
