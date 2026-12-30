<?php

namespace DreamFactory\Core\Utility;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;

/**
 * The message text of an API error response.
 *
 * Laravel's QueryException appends connection details and the statement to the
 * database driver's message ("<driver message> (Connection: x, ..., SQL: ...)"),
 * and services often wrap that text in their own ("Failed to retrieve records from
 * 'orders'.\n<driver message> (Connection: ...)"). Responses carry the message up
 * to the end of the driver's text, without the statement lines PostgreSQL and the
 * Oracle driver add to their messages; the message with the statement goes to the application log at
 * error level, once per exception, without the values of the call (see forLog()). With app.debug on,
 * responses keep the full message.
 */
class ErrorMessage
{
    /** Start of what Laravel's QueryException appends to the driver's message. */
    const QUERY_DETAILS = ' (Connection: ';

    /** Line labels of the Oracle driver's (yajra/laravel-pdo-via-oci8) error text. */
    const ORACLE_CODE = 'Error Code    : ';
    const ORACLE_POSITION = 'Position      : ';
    const ORACLE_STATEMENT = 'Statement     : ';
    const ORACLE_BINDINGS = 'Bindings      : ';

    /** @var \WeakMap|null exceptions whose full message is already in the log */
    protected static $logged;

    /**
     * @param \Throwable $exception
     *
     * @return string
     */
    public static function forResponse(\Throwable $exception)
    {
        $message = (string)$exception->getMessage();
        if (static::debug()) {
            return $message;
        }

        $short = static::withoutQueryDetails($message);
        if ($exception instanceof QueryException && $exception->getPrevious()) {
            // the driver's own text, exactly as the driver reported it
            $short = (string)$exception->getPrevious()->getMessage();
        }

        if ($short !== $message || static::hasOracleDriverLines($short)) {
            // a database error: the statement lines go to the log with the rest
            $short = static::withoutStatementLines($short);
            if ($short !== $message) {
                static::log($message, $exception);
            }
        }

        return $short;
    }

    /**
     * The message without the statement lines PostgreSQL adds after its error text:
     * the statement line and position marker ("LINE 1: ..." and the "^" line
     * below it) and the QUERY and CONTEXT sections. DETAIL and HINT lines are
     * kept. The Oracle driver's statement lines are left out as well (see
     * withoutOracleDriverLines()). A message without such lines is returned unchanged.
     *
     * @param string $message
     *
     * @return string
     */
    public static function withoutStatementLines($message)
    {
        $message = static::withoutOracleDriverLines((string)$message);
        if (!preg_match('/\n(LINE \d+: |QUERY:  |CONTEXT:  )/', $message)) {
            return $message;
        }

        $kept = [];
        $skip = false;
        $marker = false;
        foreach (explode("\n", $message) as $i => $line) {
            if ($marker) {
                // the position marker directly below a statement line
                $marker = false;
                if (preg_match('/^\s*\^\s*$/', $line)) {
                    continue;
                }
            }
            if ($i > 0) {
                if (preg_match('/^LINE \d+: /', $line)) {
                    $marker = true;
                    continue;
                }
                if (preg_match('/^(QUERY|CONTEXT):  /', $line)) {
                    // multi-line sections: skip up to the next labelled line
                    $skip = true;
                    continue;
                }
                if (preg_match('/^[A-Z][A-Z ]*:  /', $line)) {
                    $skip = false;
                }
            }
            if (!$skip) {
                $kept[] = $line;
            }
        }

        return rtrim(implode("\n", $kept));
    }

    /**
     * The message without the lines the Oracle driver (yajra/laravel-pdo-via-oci8) adds
     * after its error code and text: "Position", "Statement" and "Bindings". The
     * "Error Code" and "Error Message" lines are kept. The statement and the bindings
     * can span several lines, so everything from the "Position" line on is left out.
     * A message without such lines is returned unchanged.
     *
     * @param string $message
     *
     * @return string
     */
    public static function withoutOracleDriverLines($message)
    {
        $message = (string)$message;
        if (!static::hasOracleDriverLines($message)) {
            return $message;
        }

        // the first of the later lines, normally "Position"
        $start = static::oracleBlockStart($message);
        $cut = strlen($message);
        foreach ([static::ORACLE_POSITION, static::ORACLE_STATEMENT, static::ORACLE_BINDINGS] as $label) {
            $at = strpos($message, "\n" . $label, $start);
            if (false !== $at && $at < $cut) {
                $cut = $at;
            }
        }

        return rtrim(substr($message, 0, $cut));
    }

    /**
     * Whether the message has the Oracle driver's error block ("Error Code    : "
     * at the start of a line) followed by any of its statement lines.
     *
     * @param string $message
     *
     * @return bool
     */
    protected static function hasOracleDriverLines($message)
    {
        $start = static::oracleBlockStart((string)$message);
        if (false === $start) {
            return false;
        }
        foreach ([static::ORACLE_POSITION, static::ORACLE_STATEMENT, static::ORACLE_BINDINGS] as $label) {
            if (false !== strpos($message, "\n" . $label, $start)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param string $message
     *
     * @return int|false offset of the Oracle driver's "Error Code" line
     */
    protected static function oracleBlockStart($message)
    {
        if (0 === strpos($message, static::ORACLE_CODE)) {
            return 0;
        }

        return strpos($message, "\n" . static::ORACLE_CODE);
    }

    /**
     * The message without the connection and statement details of a QueryException,
     * or the message unchanged when it carries none.
     *
     * @param string $message
     *
     * @return string
     */
    public static function withoutQueryDetails($message)
    {
        $message = (string)$message;
        $pos = strpos($message, static::QUERY_DETAILS);
        if (false === $pos || false === strpos($message, ', SQL: ', $pos)) {
            return $message;
        }

        // From the first occurrence on: the details come last in Laravel's message and
        // in every service message that wraps it.
        return rtrim(substr($message, 0, $pos));
    }

    /**
     * The message as the log keeps it: with connection and statement, without the values they were used
     * with. A statement ends after the table, and values that databases repeat in their own text
     * are left out. With app.debug on or at log level "debug" the message is kept as it is.
     *
     * @param string $message
     *
     * @return string
     */
    public static function forLog($message)
    {
        $message = (string)$message;
        if (static::debug() || static::logsDebug()) {
            return $message;
        }

        $gap = '…';
        // Laravel has put the values into the statement; nothing tells them apart from it any more
        $at = strpos($message, ', SQL: ');
        if (false !== $at) {
            $at += strlen(', SQL: ');
            $message = substr($message, 0, $at) . static::statementForLog(substr($message, $at)) . ')';
        }
        // the Oracle driver lists them at the end
        $at = strpos($message, "\n" . static::ORACLE_BINDINGS);
        if (false !== $at) {
            $message = substr($message, 0, $at) . "\n" . static::ORACLE_BINDINGS . $gap;
        }

        return preg_replace(
            [
                // PostgreSQL: Key (email)=(a@b.c) already exists. Failing row contains (1, a@b.c).
                '/(Key \([^()]*\)=)\(.*?\)(?= (?:already|is|conflicts|=)|\.)/s',
                '/(Failing row contains ).*?(?=\n|\z| \(Connection: )/s',
                // SQL Server: The duplicate key value is (a@b.c).
                '/(duplicate key value is ).*?(?=\.(?:\s|\z)| \(Connection: )/is',
                // MySQL and others: Duplicate entry 'a@b.c' for key, Incorrect date value: 'x' for column
                '/((?:entry|value:?|syntax for (?:type )?[\w ]+:|converting) )(?:\'.*?\'(?=[\s.,):]|\z)|"[^"\n]*")/is',
            ],
            ["$1($gap)", "$1$gap", "$1$gap", "$1$gap"],
            $message
        ) ?? static::withoutQueryDetails($message);
    }

    /**
     * What a statement does to which table: "select id, name from claims …", "update claims …".
     *
     * @param string $sql
     *
     * @return string
     */
    protected static function statementForLog($sql)
    {
        $name = '(?:[\w$#@]+|"[^"]+"|`[^`]+`|\[[^\]]+\])(?:\.(?:[\w$#@]+|"[^"]+"|`[^`]+`|\[[^\]]+\]))*';
        $sql = trim($sql);
        if (preg_match("/^(insert\s+into|update|delete\s+from)\s+($name)/i", $sql, $m)) {
            return "$m[1] $m[2] …";
        }
        if (preg_match("/^select\s+(.*?)\s+from\s+($name)(?![\w(])/is", $sql, $m)) {
            // functions in the list can have values
            $list = preg_match('/^count\((?:1|\*)\) as \S+$/i', $m[1]) || !strpbrk($m[1], "('") ? $m[1] : '…';

            return "select $list from $m[2] …";
        }

        return (preg_match('/^\w+/', $sql, $m) ? $m[0] . ' ' : '') . '…';
    }

    protected static function logsDebug()
    {
        try {
            return 'debug' === strtolower((string)config('logging.log_level', ''));
        } catch (\Throwable $e) {
            return false;
        }
    }

    protected static function debug()
    {
        try {
            return (bool)config('app.debug', false);
        } catch (\Throwable $e) {
            return false;
        }
    }

    protected static function log($message, \Throwable $exception)
    {
        // a response can be built from the same exception more than once
        static::$logged ??= new \WeakMap();
        if (isset(static::$logged[$exception])) {
            return;
        }
        static::$logged[$exception] = true;

        try {
            Log::error(static::forLog($message), ['exception_class' => get_class($exception), 'code' => $exception->getCode()]);
        } catch (\Throwable $e) {
            // no logger available (e.g. outside the application); the response is unaffected
        }
    }
}
