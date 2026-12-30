<?php

namespace DreamFactory\Core\Utility;

use Illuminate\Support\Facades\Context;

/**
 * What every log line of an API call has at its end, in all channels and also in the jobs the call puts into a queue:
 *
 *   {"request":"5f0c2f8e-..."}   the trace id, which the answer has as X-DreamFactory-Trace-Id
 *
 * Other packages can add to it. Nothing here comes from the data of a call.
 */
class LogContext
{
    /** Field of a log line with the trace id. */
    const REQUEST = 'request';

    public static function begin(): void
    {
        self::add(self::REQUEST, TraceId::get());
    }

    /** @param string|int $value */
    public static function add(string $name, $value): void
    {
        try {
            Context::add($name, $value);
        } catch (\Throwable $e) {
            // a call goes on without it
        }
    }
}
