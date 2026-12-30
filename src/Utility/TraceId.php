<?php

namespace DreamFactory\Core\Utility;

use Illuminate\Support\Str;

/**
 * Platform-wide trace id: one id per inbound request, propagated across
 * chat -> MCP -> REST hops via the X-DreamFactory-Trace-Id header, so every
 * audit row produced by one agent action (ai_usage_log, ai_prompt_log,
 * mcp_request_log, ...) can be joined into a single trace.
 */
class TraceId
{
    public const HEADER = 'X-DreamFactory-Trace-Id';

    private static ?string $id = null;

    public static function get(): string
    {
        if (self::$id === null) {
            // request() throws outside an HTTP context (artisan, queue workers,
            // bare unit-test containers) — those hops mint a fresh id instead.
            $inbound = null;
            $test = false;
            if (app()->bound('request')) {
                $test = TestMark::isTest(); // leaves the id without the mark of a test
                $inbound = request()?->header(self::HEADER);
            }
            $new = (string) Str::uuid();
            if ($test) {
                // Its id says so in every log, and further hops know it by that.
                $new = TestMark::TRACE . substr(str_replace('-', '', $new), 0, 28);
            }
            self::$id = self::isValid($inbound) ? $inbound : $new;
        }

        return self::$id;
    }

    /**
     * The id for a further hop of this server that passes on nothing else, as an MCP daemon does: the id of a test
     * with its mark (see TestMark), any other as get() has it. Only for headers of such calls, never for a log.
     */
    public static function forward(): string
    {
        $id = self::get();
        $mark = TestMark::isTestTrace($id) ? TestMark::of() : null;

        return $mark === null ? $id : TestMark::TRACE . $mark . '-' . substr($id, strlen(TestMark::TRACE));
    }

    /**
     * Accept a sane external id (agents, gateways, retries of parked tasks)
     * without letting a caller inject junk into audit rows.
     */
    public static function isValid(?string $id): bool
    {
        return is_string($id) && preg_match('/^[A-Za-z0-9._-]{8,64}$/', $id) === 1;
    }

    /** Testing/long-running-worker hook; a normal PHP-FPM request never needs it. */
    public static function reset(): void
    {
        self::$id = null;
    }
}
