<?php

namespace DreamFactory\Core\Statistics;

/**
 * The registration reference: a hash of the instance id (table instance_id, created with the first administrator
 * account). The licence and interim reports and the install notification carry it, so that DreamFactory can match
 * the reports to the registration notice of the same installation.
 *
 * It is a pseudonym, not an anonymous value: the instance id is a creation time (uniqid()), so whoever holds the
 * reference and a report can find the instance id again. DF_STATS_LINK=false (config df.stats.link) withholds it.
 */
final class InstallRef
{
    public const DOMAIN = 'df-install-ref-v1|';
    public const PATTERN = '/^[0-9a-f]{64}$/';

    /** hex(sha256("df-install-ref-v1|" . instance_id)), or null for an empty or non-string id. */
    public static function of(mixed $instanceId): ?string
    {
        if (!is_string($instanceId) && !is_int($instanceId)) {
            return null;
        }
        $id = trim((string)$instanceId);

        return $id === '' ? null : hash('sha256', self::DOMAIN . $id);
    }

    /** False when DF_STATS_LINK=false: the reports and the install notification are sent without the reference. */
    public static function enabled(): bool
    {
        return Config::bool('link', true);
    }

    public static function valid(mixed $ref): bool
    {
        return is_string($ref) && preg_match(self::PATTERN, $ref) === 1;
    }
}
