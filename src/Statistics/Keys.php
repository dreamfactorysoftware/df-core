<?php

namespace DreamFactory\Core\Statistics;

use Illuminate\Database\Connection;

/**
 * Keys for request statistics.
 *
 * k_stat (record MAC, tick header) is derived from APP_KEY. k_name (keyed hashes of service, tool, type and group
 * names in the export form) is derived from the per-install salt in stat_state, not from APP_KEY, so rotating the
 * application key does not change the hashes.
 *
 * The install signing key (Ed25519, ext-sodium) signs exported reports. Its private part is stored in stat_state
 * wrapped with a key derived from the salt, so APP_KEY rotation does not lose it. The wrap only keeps the key from
 * being read casually from one column; whoever holds the database can unwrap it.
 */
final class Keys
{
    public const INSTALL_SK = 'install_sk';
    public const INSTALL_PK = 'install_pk';

    private static ?string $stat = null;

    /** Raw bytes of APP_KEY ('base64:' values decoded). */
    public static function appKeyBytes(): string
    {
        $k = '';
        try {
            $k = (string)config('app.key');
        } catch (\Throwable $e) {
        }
        if (str_starts_with($k, 'base64:')) {
            $d = base64_decode(substr($k, 7), true);
            $k = $d === false ? $k : $d;
        }

        return $k;
    }

    public static function statKey(): string
    {
        return self::$stat ??= self::deriveStatKey(self::appKeyBytes());
    }

    public static function deriveStatKey(string $appKeyBytes): string
    {
        return hash_hmac('sha256', 'df-stat-v1', $appKeyBytes, true);
    }

    /** k_name from the base64 salt stored in stat_state['name_salt']. */
    public static function deriveNameKey(string $saltB64): string
    {
        $salt = base64_decode($saltB64, true);

        return hash_hmac('sha256', 'df-stat-names-v1', $salt === false ? $saltB64 : $salt, true);
    }

    public static function sodium(): bool
    {
        return function_exists('sodium_crypto_sign_keypair') && function_exists('sodium_crypto_secretbox');
    }

    /** Key that wraps the install private key: derived from the name salt, not from APP_KEY. */
    private static function wrapKey(Connection $c): string
    {
        $salt = (string)Sql::state($c, 'name_salt');
        $raw = base64_decode($salt, true);

        return hash_hmac('sha256', 'df-stat-wrap-v1', $raw === false ? $salt : $raw, true);
    }

    /** Base64 install public key, generating the key pair when there is none (null without ext-sodium). */
    public static function installPublicKey(Connection $c): ?string
    {
        if (!self::sodium()) {
            return null;
        }
        $pk = Sql::state($c, self::INSTALL_PK);
        if ($pk === null || $pk === '') {
            self::installKeyPair($c);
            $pk = Sql::state($c, self::INSTALL_PK);
        }

        return ($pk === null || $pk === '') ? null : $pk;
    }

    /**
     * [private key, public key] (raw bytes) of the install, generated and stored at first use. Null without
     * ext-sodium or when the stored key cannot be unwrapped.
     */
    public static function installKeyPair(Connection $c): ?array
    {
        if (!self::sodium()) {
            return null;
        }
        $wrapped = Sql::state($c, self::INSTALL_SK);
        if ($wrapped === null || $wrapped === '') {
            $kp = sodium_crypto_sign_keypair();
            $sk = sodium_crypto_sign_secretkey($kp);
            $pk = sodium_crypto_sign_publickey($kp);
            // first writer wins; a concurrent writer reads the stored pair back
            $n = Sql::insertIgnore($c, 'stat_state', [
                ['name' => self::INSTALL_SK, 'value' => self::wrap($c, $sk), 'updated_at' => time()],
            ], ['name']);
            if ($n > 0) {
                Sql::setState($c, self::INSTALL_PK, base64_encode($pk));

                return [$sk, $pk];
            }
            $wrapped = Sql::state($c, self::INSTALL_SK);
        }
        $sk = self::unwrap($c, (string)$wrapped);
        if ($sk === null) {
            return null;
        }
        $pk = sodium_crypto_sign_publickey_from_secretkey($sk);
        if (Sql::state($c, self::INSTALL_PK) !== base64_encode($pk)) {
            Sql::setState($c, self::INSTALL_PK, base64_encode($pk));
        }

        return [$sk, $pk];
    }

    private static function wrap(Connection $c, string $sk): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        return base64_encode($nonce . sodium_crypto_secretbox($sk, $nonce, self::wrapKey($c)));
    }

    private static function unwrap(Connection $c, string $wrapped): ?string
    {
        $raw = base64_decode($wrapped, true);
        if ($raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            return null;
        }
        $sk = sodium_crypto_secretbox_open(substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), self::wrapKey($c));

        return ($sk === false || strlen($sk) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) ? null : $sk;
    }

    /** Base64 detached Ed25519 signature of $message with the install key, or null. */
    public static function sign(Connection $c, string $message): ?string
    {
        $kp = self::installKeyPair($c);

        return $kp === null ? null : base64_encode(sodium_crypto_sign_detached($message, $kp[0]));
    }

    /**
     * Replaces the install key pair. The new public key is signed with the old private key when it is available
     * (stat_state 'install_pk_change': old key, new key, signature), so a recipient that knew the old key can
     * accept the new one.
     *
     * @return array ['public_key' => base64, 'previous' => base64|null, 'cross_signed' => bool]
     */
    public static function rekey(Connection $c): array
    {
        if (!self::sodium()) {
            throw new \RuntimeException('ext-sodium is not available.');
        }
        $old = null;
        $wrapped = Sql::state($c, self::INSTALL_SK);
        if ($wrapped !== null && $wrapped !== '') {
            $sk = self::unwrap($c, $wrapped);
            if ($sk !== null) {
                $old = [$sk, sodium_crypto_sign_publickey_from_secretkey($sk)];
            }
        }
        $kp = sodium_crypto_sign_keypair();
        $sk = sodium_crypto_sign_secretkey($kp);
        $pk = sodium_crypto_sign_publickey($kp);
        $change = null;
        if ($old !== null) {
            $change = Canonical::encode([
                'old' => base64_encode($old[1]),
                'new' => base64_encode($pk),
                'at'  => time(),
                'sig' => base64_encode(sodium_crypto_sign_detached('df-stat-rekey:' . base64_encode($pk), $old[0])),
            ]);
        }
        $c->transaction(function () use ($c, $sk, $pk, $change) {
            Sql::setState($c, self::INSTALL_SK, self::wrap($c, $sk));
            Sql::setState($c, self::INSTALL_PK, base64_encode($pk));
            if ($change !== null) {
                Sql::setState($c, 'install_pk_change', $change);
            }
        });

        return [
            'public_key'   => base64_encode($pk),
            'previous'     => $old === null ? null : base64_encode($old[1]),
            'cross_signed' => $change !== null,
        ];
    }

    /**
     * Starts a new environment id for a deliberate copy of an instance (for example production copied to staging):
     * the old id becomes the parent and a new install key pair is made.
     *
     * @return array ['env_id' => new id, 'parent_env_id' => old id]
     */
    public static function newEnv(Connection $c): array
    {
        $old = (string)Sql::state($c, 'env_id');
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        $new = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
        $last = $c->table('stat_chain')->max('day');
        $since = $last === null ? Dims::int(Sql::state($c, 'first_day')) : Sql::nextDay(Dims::int($last));
        $history = self::envHistory($c);
        if ($history === []) {
            $history[] = ['env' => $old, 'from' => 0];
        }
        $history[] = ['env' => $new, 'from' => $since];
        $c->transaction(function () use ($c, $old, $new, $history) {
            Sql::setState($c, 'parent_env_id', $old);
            Sql::setState($c, 'env_id', $new);
            Sql::setState($c, 'env_history', Canonical::encode($history));
        });
        if (self::sodium()) {
            self::rekey($c);
        }

        return ['env_id' => $new, 'parent_env_id' => $old];
    }

    /** Environment ids with the first day each applies to (empty until df:stats new-env was used). */
    public static function envHistory(Connection $c): array
    {
        $h = json_decode((string)Sql::state($c, 'env_history'), true);

        return is_array($h) ? array_values(array_filter($h, 'is_array')) : [];
    }

    /** The environment id a day was (or will be) closed under. */
    public static function envFor(Connection $c, int $day): string
    {
        $env = (string)Sql::state($c, 'env_id');
        foreach (self::envHistory($c) as $e) {
            if ($day >= Dims::int($e['from'] ?? 0)) {
                $env = (string)($e['env'] ?? $env);
            }
        }

        return $env;
    }

    /** Testing / long-running worker hook. */
    public static function reset(): void
    {
        self::$stat = null;
    }
}
