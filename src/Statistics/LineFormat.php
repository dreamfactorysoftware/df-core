<?php

namespace DreamFactory\Core\Statistics;

/**
 * Segment line format, version 1: one record per line, 28 tab-separated fields, "\n"-terminated.
 *
 * This class describes the format and decodes it; the encoder and the kind and flag values are defined once in
 * Recorder (the request path loads only that class), and encode() uses them. String fields are stripped of tabs and
 * line breaks and truncated to their maximum length; integer fields are written as decimal integers.
 */
final class LineFormat
{
    public const VERSION = 1;

    /** Field names in line order. */
    public const FIELDS = [
        'v', 'ts', 'kind', 'channel', 'origin', 'svc_id', 'svc_name', 'svc_type', 'verb', 'status', 'stop', 'cache',
        'requestor', 'app_id', 'role_id', 'user_id', 'admin', 'agent_id', 'mcp_method', 'tool', 'outcome', 'n',
        'bytes', 'dur_ms', 'flags', 'units', 'trace8', 'parent_svc',
    ];

    public const FIELD_COUNT = 28;

    /** String fields and their maximum length. Every other field is an integer. */
    public const STRINGS = [
        'kind'       => 1,
        'channel'    => 16,
        'origin'     => 16,
        'svc_name'   => 64,
        'svc_type'   => 40,
        'verb'       => 10,
        'stop'       => 8,
        'mcp_method' => 16,
        'tool'       => 64,
        'outcome'    => 8,
        'trace8'     => 8,
    ];

    /** Integer fields. */
    public const INTS = [
        'v', 'ts', 'svc_id', 'status', 'cache', 'requestor', 'app_id', 'role_id', 'user_id', 'admin', 'agent_id', 'n',
        'bytes', 'dur_ms', 'flags', 'units', 'parent_svc',
    ];

    public const KIND_ENTRY = Recorder::KIND_ENTRY;
    public const KIND_INNER = Recorder::KIND_INNER;
    public const KIND_SCRIPT = Recorder::KIND_SCRIPT;

    // flags (bit field)
    public const HOP_INVALID = Recorder::HOP_INVALID;
    public const UNMARKED_LOOPBACK = Recorder::UNMARKED_LOOPBACK;
    public const NO_REQUEST_HANDLED = Recorder::NO_REQUEST_HANDLED;
    public const STREAM_STATUS = Recorder::STREAM_STATUS;
    public const HOP_UNTRUSTED_BASE = Recorder::HOP_UNTRUSTED_BASE;
    public const HOP_ORPHAN = Recorder::HOP_ORPHAN;
    public const FALLBACK_SAMPLED = Recorder::FALLBACK_SAMPLED;
    public const UNRESOLVED_SERVICE = Recorder::UNRESOLVED_SERVICE;

    // request classes of external entry lines (bits 8-14; see Recorder::requestClasses())
    public const AGENT_SHIFT = Recorder::AGENT_SHIFT;
    public const AGENT_MASK = Recorder::AGENT_MASK;
    public const HOST_SHIFT = Recorder::HOST_SHIFT;
    public const HOST_MASK = Recorder::HOST_MASK;
    public const CLIENT_SHIFT = Recorder::CLIENT_SHIFT;
    public const CLIENT_MASK = Recorder::CLIENT_MASK;
    public const CLASS_MASK = Recorder::CLASS_MASK;
    public const AGENT_NONE = Recorder::AGENT_NONE;
    public const AGENT_HEALTH_CHECK = Recorder::AGENT_HEALTH_CHECK;
    public const AGENT_PROBE = Recorder::AGENT_PROBE;
    public const AGENT_MONITOR = Recorder::AGENT_MONITOR;
    public const AGENT_BROWSER = Recorder::AGENT_BROWSER;
    public const AGENT_DEV_TOOL = Recorder::AGENT_DEV_TOOL;
    public const AGENT_OTHER = Recorder::AGENT_OTHER;
    public const HOST_INTERNAL = Recorder::HOST_INTERNAL;
    public const HOST_NONPROD = Recorder::HOST_NONPROD;
    public const HOST_NAMED = Recorder::HOST_NAMED;
    public const CLIENT_LOOPBACK = Recorder::CLIENT_LOOPBACK;
    public const CLIENT_PRIVATE = Recorder::CLIENT_PRIVATE;
    public const CLIENT_PUBLIC = Recorder::CLIENT_PUBLIC;

    /** [agent, host, client] classes of a flags value. */
    public static function classes(int $flags): array
    {
        return [($flags & self::AGENT_MASK) >> self::AGENT_SHIFT, ($flags & self::HOST_MASK) >> self::HOST_SHIFT,
                ($flags & self::CLIENT_MASK) >> self::CLIENT_SHIFT];
    }

    /** Default values of a record; encode() fills missing fields from here. */
    public const DEFAULTS = [
        'v' => self::VERSION, 'ts' => 0, 'kind' => self::KIND_ENTRY, 'channel' => 'other', 'origin' => 'ext',
        'svc_id' => 0, 'svc_name' => '', 'svc_type' => '', 'verb' => '', 'status' => 0, 'stop' => '', 'cache' => 0,
        'requestor' => 0, 'app_id' => 0, 'role_id' => 0, 'user_id' => 0, 'admin' => 0, 'agent_id' => 0,
        'mcp_method' => '', 'tool' => '', 'outcome' => '', 'n' => 1, 'bytes' => 0, 'dur_ms' => 0, 'flags' => 0,
        'units' => 1, 'trace8' => '', 'parent_svc' => 0,
    ];

    /**
     * Encodes one record (field name => value) as a line including the trailing "\n".
     */
    public static function encode(array $r): string
    {
        $v = array_replace(self::DEFAULTS, array_intersect_key($r, self::DEFAULTS));
        foreach (self::STRINGS as $k => $max) {
            $x = $v[$k];
            if (!is_string($x)) {
                $v[$k] = is_scalar($x) ? (string)$x : '';
            }
        }
        foreach (self::INTS as $k) {
            if (!is_int($v[$k])) {
                $x = $v[$k];
                $v[$k] = (is_numeric($x) || is_bool($x)) ? (int)$x : 0;
            }
        }

        return Recorder::line(array_values($v));
    }

    /**
     * Decodes one line (with or without the trailing newline). Returns null for a line that is not a valid v1
     * record: wrong field count, unknown version, or a non-integer value in an integer field.
     */
    public static function decode(string $line): ?array
    {
        $line = rtrim($line, "\r\n");
        if ($line === '' || !preg_match(self::$pattern ??= self::pattern(), $line)) {
            return null;
        }
        $r = array_combine(self::FIELDS, explode("\t", $line));
        foreach (self::INTS as $k) {
            $r[$k] = (int)$r[$k];
        }

        return $r;
    }

    private static ?string $pattern = null;

    /** True when $line (without the newline) is a valid v1 line. */
    public static function valid(string $line): bool
    {
        return preg_match(self::$pattern ??= self::pattern(), $line) === 1;
    }

    /**
     * One pattern for a whole v1 line: version 1, 28 tab-separated fields, integers as -?\d{1,19}, strings without
     * tabs and within their maximum length (bytes).
     */
    private static function pattern(): string
    {
        $parts = [];
        foreach (self::FIELDS as $i => $k) {
            if ($i === 0) {
                $parts[] = (string)self::VERSION;
            } elseif (isset(self::STRINGS[$k])) {
                $parts[] = '[^\t]{0,' . self::STRINGS[$k] . '}';
            } else {
                $parts[] = '-?\d{1,19}';
            }
        }

        return '/^' . implode('\t', $parts) . '$/D';
    }

    /** Removes tabs and line breaks and truncates to $max bytes (without splitting a UTF-8 character). */
    public static function clean(string $s, int $max): string
    {
        return Recorder::clean($s, $max);
    }

    /**
     * Normalises a name that has not been resolved against the service table (taken from the URL): lower case,
     * only [a-z0-9_.-], at most 64 characters. The flusher resolves it or drops it.
     */
    public static function unresolvedName(?string $s): string
    {
        return Recorder::unresolvedName($s);
    }
}
