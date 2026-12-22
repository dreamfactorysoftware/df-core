<?php

namespace DreamFactory\Core\Utility;

use DreamFactory\Core\Exceptions\ServiceUnavailableException;

/**
 * Reads DF_SCRIPTING_DISABLE (config df.scripting.disable), the setting that turns scripting off.
 *
 * The setting is a list of names, separated by commas, spaces or other punctuation, compared without regard to case:
 *  - empty or not set, or one of "false", "0", "no", "off" as the whole value: nothing is turned off
 *  - "all" anywhere in the list, or one of "true", "1", "yes", "on" as the whole value: all scripting is turned off
 *  - other names: script engines (see df-script)
 * Names joined with "-" or "_" (e.g. "php-nodejs") count both as a whole and as their parts.
 *
 * While all scripting is turned off, service settings that start a program or load native code chosen in a service
 * configuration are not available either. Packages refuse them with check() and the other check methods, when a
 * configuration is saved and when the service runs.
 */
class ScriptingSetting
{
    /**
     * Name that turns off all scripting.
     */
    const ALL = 'all';

    /**
     * Whole values that turn off all scripting, as "all" does.
     */
    const ON_VALUES = ['true', '1', 'yes', 'on'];

    /**
     * Whole values that turn nothing off.
     */
    const OFF_VALUES = ['false', '0', 'no', 'off'];

    /**
     * Characters that end or quote a value in an ODBC connection string, and line breaks.
     */
    const ODBC_SEPARATORS = "/[;{}\r\n\\x00]/";

    /**
     * cURL options that use files, sockets or OpenSSL engines of this instance, or set the URL or its protocols.
     * While all scripting is turned off these are not available, together with the options that take a callback
     * (names ending in FUNCTION).
     */
    const CURL_INSTANCE_OPTIONS = [
        'CURLOPT_URL',
        'CURLOPT_PROTOCOLS',
        'CURLOPT_PROTOCOLS_STR',
        'CURLOPT_REDIR_PROTOCOLS',
        'CURLOPT_REDIR_PROTOCOLS_STR',
        'CURLOPT_COOKIEFILE',
        'CURLOPT_COOKIEJAR',
        'CURLOPT_HSTS',
        'CURLOPT_ALTSVC',
        'CURLOPT_NETRC_FILE',
        'CURLOPT_UNIX_SOCKET_PATH',
        'CURLOPT_ABSTRACT_UNIX_SOCKET',
        'CURLOPT_SSLENGINE',
        'CURLOPT_SSLENGINE_DEFAULT',
    ];

    /**
     * Characters that end a value in a PostgreSQL connection string (libpq) and start another setting: white space,
     * ";" (read as a space), a single quote and a backslash.
     */
    const POSTGRES_SEPARATORS = "/[\\s;'\\\\\\x00]/";

    /**
     * Characters that end a value written in single quotes in a PostgreSQL connection string.
     */
    const POSTGRES_QUOTED_SEPARATORS = "/['\\\\\\x00]/";

    /**
     * The setting as configured. df-script defines config df.scripting.disable and df-core defines
     * df.scripting_disable, both from DF_SCRIPTING_DISABLE, so the setting is part of a cached configuration with or
     * without df-script. Without either, the environment value is read.
     *
     * @return mixed
     */
    public static function value()
    {
        return config('df.scripting.disable', config('df.scripting_disable', env('DF_SCRIPTING_DISABLE')));
    }

    /**
     * Splits a setting into lower case names as written.
     *
     * @param mixed $setting String, list of strings, or a boolean from env()
     *
     * @return string[]
     */
    public static function tokens($setting)
    {
        if (is_array($setting)) {
            $setting = implode(',', array_filter($setting, 'is_scalar'));
        } elseif (is_bool($setting)) {
            $setting = $setting ? static::ALL : '';
        } elseif (!is_scalar($setting)) {
            return [];
        }

        $setting = strtolower(trim((string)$setting));
        if (in_array($setting, static::ON_VALUES, true)) {
            return [static::ALL];
        }
        if (in_array($setting, static::OFF_VALUES, true)) {
            return [];
        }

        $tokens = preg_split('/[^a-z0-9_\-]+/', $setting, -1, PREG_SPLIT_NO_EMPTY);
        $tokens = array_filter($tokens, fn($token) => 1 === preg_match('/[a-z0-9]/', $token));

        return array_values(array_unique($tokens));
    }

    /**
     * Parts of a name joined with "-" or "_"; none for a single name.
     *
     * @param string $token
     *
     * @return string[]
     */
    public static function parts($token)
    {
        $parts = preg_split('/[_\-]+/', $token, -1, PREG_SPLIT_NO_EMPTY);

        return ($parts === [$token]) ? [] : $parts;
    }

    /**
     * Splits a setting into lower case names, including the parts of names joined with "-" or "_".
     *
     * @param mixed $setting
     *
     * @return string[]
     */
    public static function names($setting)
    {
        $names = [];
        foreach (static::tokens($setting) as $token) {
            array_push($names, $token, ...static::parts($token));
        }

        return array_values(array_unique($names));
    }

    /**
     * @param mixed $setting
     *
     * @return bool Whether the setting turns off all scripting
     */
    public static function coversAll($setting)
    {
        return in_array(static::ALL, static::names($setting), true);
    }

    /**
     * @return bool Whether all scripting is turned off on this instance
     */
    public static function allDisabled()
    {
        return static::coversAll(static::value());
    }

    /**
     * Refuses a feature while all scripting is turned off.
     *
     * @param string $feature What is refused, e.g. "A custom mail command"
     * @param string $hint    Optional sentence on what to use instead
     *
     * @throws ServiceUnavailableException
     */
    public static function check($feature, $hint = '')
    {
        if (static::allDisabled()) {
            throw new ServiceUnavailableException(
                "$feature is not available while all scripting is disabled for this instance." .
                ('' === $hint ? '' : ' ' . $hint)
            );
        }
    }

    /**
     * Refuses an ODBC driver given as a path other than the driver the operator installed, while all scripting is
     * turned off. Empty values and driver names without a folder (drivers registered with the ODBC driver manager,
     * e.g. in odbcinst.ini) are accepted. Names and paths with ";", "{", "}" or a line break inside are refused.
     *
     * @param mixed           $driver          Driver as configured for a service
     * @param string|string[] $operatorDrivers Path of the driver the operator installed, or several
     *
     * @throws ServiceUnavailableException
     */
    public static function checkOdbcDriver($driver, $operatorDrivers)
    {
        if (!static::allDisabled() || !is_scalar($driver)) {
            return;
        }

        // drivers are sometimes written in braces, e.g. {/opt/vendor/lib/driver.so}
        $driver = trim(trim((string)$driver), '{}');
        if (1 === preg_match(static::ODBC_SEPARATORS, $driver)) {
            static::check("An ODBC driver with ';', '{', '}' or a line break in its name or path");
        }
        if ('' === $driver || !str_contains($driver, '/')) {
            return;
        }
        $operatorDrivers = array_values(array_unique(array_filter((array)$operatorDrivers, 'is_string')));
        $real = realpath($driver);
        foreach ($operatorDrivers as $operatorDriver) {
            if ($driver === $operatorDriver || (false !== $real && $real === realpath($operatorDriver))) {
                return;
            }
        }

        static::check(
            'An ODBC driver path other than ' . implode(' or ', $operatorDrivers),
            'Use that path, or the name of a driver registered with the ODBC driver manager.'
        );
    }

    /**
     * Refuses values for an ODBC connection string that contain ";", "{", "}" or a line break, while all scripting
     * is turned off.
     *
     * @param array $values      Field name => value
     * @param bool  $withLookups Whether values may hold lookup references such as {db_user}, as in a configuration
     *                           being saved; those are checked with their values when the service connects
     *
     * @throws ServiceUnavailableException
     */
    public static function checkOdbcValues(array $values, $withLookups = false)
    {
        if (!static::allDisabled()) {
            return;
        }

        foreach ($values as $field => $value) {
            if (!is_scalar($value)) {
                continue;
            }
            $value = (string)$value;
            if ($withLookups) {
                $value = preg_replace("/\\{[^{};\r\n\\x00]*\\}/", '', $value);
            }
            if (1 === preg_match(static::ODBC_SEPARATORS, $value)) {
                static::check("An ODBC connection value ($field) with ';', '{', '}' or a line break");
            }
        }
    }

    /**
     * Refuses values for a PostgreSQL connection string (libpq) with white space, ";", a single quote or a
     * backslash, while all scripting is turned off. Values the connector writes in single quotes (e.g. a database
     * name) may contain spaces and ";".
     *
     * @param array    $values       Field name => value
     * @param string[] $quotedFields Fields the connector writes in single quotes
     * @param bool     $withLookups  Whether values may hold lookup references such as {db_host}, as in a
     *                               configuration being saved; those are checked with their values when the service
     *                               connects
     *
     * @throws ServiceUnavailableException
     */
    public static function checkPostgresValues(array $values, array $quotedFields = [], $withLookups = false)
    {
        if (!static::allDisabled()) {
            return;
        }

        foreach ($values as $field => $value) {
            if (!is_scalar($value)) {
                continue;
            }
            $value = (string)$value;
            if ($withLookups) {
                $value = preg_replace("/\\{[^{}\\s;'\\\\\\x00]*\\}/", '', $value);
            }
            if (in_array($field, $quotedFields, true)) {
                if (1 === preg_match(static::POSTGRES_QUOTED_SEPARATORS, $value)) {
                    static::check("A PostgreSQL connection value ($field) with a single quote or a backslash");
                }
            } elseif (1 === preg_match(static::POSTGRES_SEPARATORS, $value)) {
                static::check(
                    "A PostgreSQL connection value ($field) with a space, ';', a single quote or a backslash"
                );
            }
        }
    }

    /**
     * Refuses a URL with a scheme other than http or https while all scripting is turned off. Empty values are
     * accepted.
     *
     * @param mixed  $url
     * @param string $label       What the URL is, e.g. "A base URL"
     * @param bool   $withLookups Whether the URL may hold lookup references, as in a configuration being saved; such
     *                            a URL is checked with its values when the service runs
     *
     * @throws ServiceUnavailableException
     */
    public static function checkHttpUrl($url, $label, $withLookups = false)
    {
        if (!static::allDisabled() || !is_scalar($url)) {
            return;
        }
        $url = trim((string)$url);
        if ('' === $url || ($withLookups && str_contains($url, '{'))) {
            return;
        }
        if (!in_array(strtolower((string)parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true)) {
            static::check("$label without an http or https scheme", 'Start the URL with http:// or https://.');
        }
    }

    /**
     * Refuses the cURL options in CURL_INSTANCE_OPTIONS and the options that take a callback, given by name
     * (e.g. "CURLOPT_COOKIEJAR") or by number, while all scripting is turned off.
     *
     * @param mixed $options cURL option name or number => value
     *
     * @throws ServiceUnavailableException
     */
    public static function checkCurlOptions($options)
    {
        if (!static::allDisabled() || empty($options) || !is_array($options)) {
            return;
        }

        $names = [];
        foreach (array_keys(get_defined_constants(true)['curl'] ?? []) as $name) {
            if (str_starts_with($name, 'CURLOPT_') &&
                (str_ends_with($name, 'FUNCTION') || in_array($name, static::CURL_INSTANCE_OPTIONS, true))
            ) {
                $names[constant($name)] ??= $name;
            }
        }
        foreach (array_keys($options) as $key) {
            if (is_numeric($key)) {
                $option = intval($key);
            } elseif (is_string($key) && defined($key)) {
                $option = constant($key);
            } else {
                continue;
            }
            if (is_int($option) && isset($names[$option])) {
                static::check(
                    'The cURL option ' . (is_numeric($key) ? $names[$option] : $key),
                    'Remove it from the service options.'
                );
            }
        }
    }
}
