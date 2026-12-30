<?php

namespace DreamFactory\Core\Utility;

use DreamFactory\Core\Enums\DbComparisonOperators;
use DreamFactory\Core\Exceptions\ForbiddenException;
use DreamFactory\Core\Models\BaseSystemLookup;

/**
 * The values in the record filters of a role that depend on who calls: {user.email}, {user.id}, {app.id} and the
 * lookup keys of a user, an app, a role or the server.
 *
 * A filter needs its value. A call by a caller who has none is answered with 403. Text in braces that names no lookup,
 * such as a GUID, is a value like any other.
 *
 * Names consist of letters, digits, underscores and dots. A lookup key with a hyphen in its name, and a private one, are
 * not available to filters.
 */
class FilterValues
{
    /** Ends of the answer to a call without the value. */
    const NEEDS_PERSON = 'depends on who is signed in. Send the session token of a user too ' .
        '(X-DreamFactory-Session-Token request header).';
    const NO_VALUE = 'depends on a value that is not set for this caller. An administrator can set it.';

    /** Lookups filled in from the session, as Session::getLookupValue() knows them. */
    const SECTIONS = ['user', 'role', 'app', 'session', 'df'];

    /** What Session::replaceLookups() looks for. */
    const LOOKUP = '/{\w+[\(|\w|\.\-|\)]*}/';

    /** {name} and {modifier(name)}, one or more modifiers. */
    const WRITTEN_AS_LOOKUP = '/^{(?:\w+\()*[\w.]+\)*}$/D';

    /**
     * @param array|null $filters the conditions of a role's access line: name, operator, value
     *
     * @throws ForbiddenException when the caller has no value for one of them
     */
    public static function refuseWithout(?array $filters, string $service, ?string $component = null): void
    {
        $missing = static::missing($filters);
        if (!$missing) {
            return;
        }
        static::log($missing, $service, $component);
        $path = rtrim($service . '/' . ltrim((string)$component, '/'), '/');
        $signIn = !Session::isAuthenticated() && static::arePersonal($missing);

        throw AccessStatusCodes::refused(
            new ForbiddenException("Access to $path " . ($signIn ? static::NEEDS_PERSON : static::NO_VALUE))
        );
    }

    /**
     * The lookups in these conditions that have no value for the caller, as they are written: "user.email".
     *
     * @return string[]
     */
    public static function missing(?array $filters): array
    {
        $missing = [];
        foreach ((array)$filters as $filter) {
            $value = is_array($filter) ? ($filter['value'] ?? null) : null;
            if (!is_string($value) || !str_contains($value, '{') ||
                DbComparisonOperators::requiresNoValue(strtoupper(trim((string)($filter['operator'] ?? ''))))
            ) {
                continue;
            }
            preg_match_all(static::LOOKUP, $value, $found);
            foreach ($found[0] as $written) {
                $name = static::nameIn($written);
                $whole = static::withoutModifiers($written);
                if ($name !== null && !static::hasValue($name) && static::isLookup($written, $whole, $name)) {
                    $missing[$whole] = true;
                }
            }
        }

        return array_map('strval', array_keys($missing));
    }

    /** The lookup is the last word, after any modifiers: {strtolower(user.email)}. */
    protected static function nameIn(string $written): ?string
    {
        return preg_match_all('/[\w|\.]+/', $written, $words) ? end($words[0]) : null;
    }

    /** All that is written between the braces and the modifiers, also when it has a hyphen: "my-key". */
    protected static function withoutModifiers(string $written): string
    {
        return preg_replace('/^(?:\w+\()+|\)+$/', '', trim($written, '{}'));
    }

    protected static function hasValue(string $name): bool
    {
        $value = null;

        // false is a value too: a filter on a boolean column can use {user.is_sys_admin}
        return Session::getLookupValue($name, $value) && is_scalar($value) && (is_bool($value) || trim((string)$value) !== '');
    }

    protected static function isLookup(string $written, string $whole, string $name): bool
    {
        return preg_match(static::WRITTEN_AS_LOOKUP, $written) === 1 || static::isOfSession($name) ||
            static::isOfSession($whole) || static::isKept($whole, $name);
    }

    protected static function isOfSession(string $name): bool
    {
        $section = strstr($name, '.', true);

        return $section !== false && in_array($section, static::SECTIONS, true);
    }

    /** Whether somebody has a lookup key of one of these names. */
    protected static function isKept(string ...$names): bool
    {
        return BaseSystemLookup::whereIn('name', $names)->exists();
    }

    /** Whether signing in can bring one of the values. */
    protected static function arePersonal(array $names): bool
    {
        foreach ($names as $name) {
            if (str_contains($name, '-')) {
                continue; // not available to filters, signed in or not
            }
            if (preg_match('/^(user|session)\./', $name) ||
                BaseSystemLookup::where('name', $name)->whereNotNull('user_id')->exists()
            ) {
                return true;
            }
        }

        return false;
    }

    /** The names are for the administrator: they stand in the log and not in the answer. */
    protected static function log(array $names, string $service, ?string $component): void
    {
        try {
            \Log::warning('A role filters records by {' . implode('}, {', $names) . '}, which has no value for the caller. ' .
                'The call was refused.', [
                    'service'  => $service,
                    'resource' => $component,
                    'role_id'  => Session::getRoleId(),
                    'app_id'   => Session::get('app.id'),
                    'user_id'  => Session::getCurrentUserId(),
                ]);
        } catch (\Throwable $e) {
            // no logger; the answer is the same
        }
    }
}
