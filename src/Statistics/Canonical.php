<?php

namespace DreamFactory\Core\Statistics;

/**
 * Canonical form of closed daily records, and the digest, chain head and MAC computed over it.
 *
 * encode() is json_encode with unescaped slashes and unicode and with object keys sorted recursively; lists keep their
 * order. Every value in a row is cast by its schema first, so the same records encode to the same bytes whatever the
 * database driver returned. tests/fixtures/stats/ holds input rows with their expected keys, digests and heads.
 */
final class Canonical
{
    public const VERSION = 1;

    /** Export dimensions of a daily row, in order, with their type (s = string, i = integer). */
    public const EXPORT_DIMS = [
        'kind'            => 's',
        'channel'         => 's',
        'origin'          => 's',
        'service_hash'    => 's',
        'type_x'          => 's',
        'group_x'         => 's',
        'service_class'   => 's',
        'connector_class' => 's',
        'is_system'       => 'i',
        'verb'            => 's',
        'status'          => 'i',
        'stop'            => 's',
        'cache_hit'       => 'i',
        'requestor'       => 'i',
        'app_class'       => 's',
        'agent'           => 'i',
        'admin'           => 'i',
        'mcp_method'      => 's',
        'tool_hash'       => 's',
        'outcome'         => 's',
        'flags'           => 'i',
    ];

    public static function encode(mixed $v): string
    {
        return json_encode(self::sortKeys($v), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    private static function sortKeys(mixed $v): mixed
    {
        if (!is_array($v)) {
            return $v;
        }
        if (array_is_list($v)) {
            return array_map([self::class, 'sortKeys'], $v);
        }
        ksort($v, SORT_STRING);
        foreach ($v as $k => $x) {
            $v[$k] = self::sortKeys($x);
        }

        return $v;
    }

    /** Export dimensions of one daily row (stat_day / stat_adjust form), typed, as a list in EXPORT_DIMS order. */
    public static function exportDims(array $row): array
    {
        $out = [];
        foreach (self::EXPORT_DIMS as $k => $type) {
            $v = $row[$k] ?? null;
            $out[] = $type === 'i' ? Dims::int($v) : (is_scalar($v) ? (string)$v : '');
        }

        return $out;
    }

    /**
     * Canonical rows of one day: rows grouped by their export dimensions with measures summed, each as
     * [...21 dims, n, units, bytes, dur_ms, slow, n_err], sorted by the JSON of the dimensions.
     */
    public static function rows(array $rows): array
    {
        $groups = [];
        foreach ($rows as $r) {
            $r = (array)$r;
            $dims = self::exportDims($r);
            $k = self::encode($dims);
            $m = Dims::measures($r);
            if (!isset($groups[$k])) {
                $groups[$k] = [$dims, $m];
            } else {
                $groups[$k][1] = Dims::add($groups[$k][1], $m);
            }
        }
        ksort($groups, SORT_STRING);
        $out = [];
        foreach ($groups as [$dims, $m]) {
            $out[] = array_merge($dims, array_values($m));
        }

        return $out;
    }

    /** Canonical adjustment rows: like rows(), prefixed with the original day, sorted by [day, dims]. */
    public static function adjustRows(array $rows): array
    {
        $groups = [];
        foreach ($rows as $r) {
            $r = (array)$r;
            $dims = array_merge([Dims::int($r['day'] ?? 0)], self::exportDims($r));
            $k = self::encode($dims);
            $m = Dims::measures($r);
            if (!isset($groups[$k])) {
                $groups[$k] = [$dims, $m];
            } else {
                $groups[$k][1] = Dims::add($groups[$k][1], $m);
            }
        }
        ksort($groups, SORT_STRING);
        $out = [];
        foreach ($groups as [$dims, $m]) {
            $out[] = array_merge($dims, array_values($m));
        }

        return $out;
    }

    /**
     * The document a day's digest is computed over.
     */
    public static function dayDocument(
        string $envId,
        int $day,
        array $rows,
        array $adjust,
        ?string $snapshotDigest,
        array $facts,
        array $quality
    ): array {
        return [
            'v'        => self::VERSION,
            'env'      => $envId,
            'day'      => $day,
            'rows'     => $rows,
            'adjust'   => $adjust,
            'snapshot' => ($snapshotDigest === null || $snapshotDigest === '') ? null : $snapshotDigest,
            'facts'    => $facts,
            'quality'  => $quality,
        ];
    }

    public static function digest(array $document): string
    {
        return hash('sha256', self::encode($document));
    }

    public static function genesis(string $envId): string
    {
        return hash('sha256', 'df-stat-genesis:' . $envId);
    }

    public static function head(string $prevHead, string $digest): string
    {
        return hash('sha256', hex2bin($prevHead) . hex2bin($digest));
    }

    public static function mac(string $head, string $statKey): string
    {
        return hash_hmac('sha256', $head, $statKey);
    }
}
