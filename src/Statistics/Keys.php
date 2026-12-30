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
 *
 * The installation identity (env_id, name_salt, first_day) is created by the first rollup, not with the tables
 * (see ensureIdentity()).
 */
final class Keys
{
    public const INSTALL_SK = 'install_sk';
    public const INSTALL_PK = 'install_pk';
    /** The key change statement of the last rekey, until a report carrying it is acknowledged (see rekey()). */
    public const CHANGE = 'install_pk_change';
    /** The key that signed CHANGE (wrapped like INSTALL_SK), kept for a further rekey before the acknowledgement. */
    public const CHANGE_SK = 'install_sk_prev';
    /** Prefix of the signed key change message: prefix|env_id|parent_head|at|new_pk. */
    public const CHANGE_DOMAIN = 'df-stat-rekey-v2|';
    /** The members of the statement as reports carry it. */
    public const CHANGE_FIELDS = ['parent_pk', 'new_pk', 'env', 'parent_head', 'at', 'sig'];

    /** stat_state rows that make up the installation identity. */
    public const IDENTITY = ['env_id', 'name_salt', 'first_day'];

    /** Test hook: called inside the identity transaction just before the rows are inserted. */
    public static ?\Closure $beforeIdentityInsert = null;

    private static ?string $stat = null;

    /** Registration references read in this run, by connection name (see installRef()). */
    private static array $refs = [];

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
     * The registration reference (InstallRef::of() of the instance id), read through the statistics connection. The
     * instance_id row is never created here: it belongs to the first administrator account. Null when it does not
     * exist, cannot be read, or DF_STATS_LINK=false. A value found is kept for the rest of the run (newRun()).
     */
    public static function installRef(Connection $c): ?string
    {
        if (!InstallRef::enabled()) {
            return null;
        }
        $name = (string)$c->getName();
        if (isset(self::$refs[$name])) {
            return self::$refs[$name];
        }
        try {
            $read = fn() => $c->table('instance_id')->orderBy('id')->value('instance_id');
            // inside a transaction a failed read must not abort it (PostgreSQL): read under a savepoint
            $id = $c->transactionLevel() > 0 ? $c->transaction($read) : $read();
        } catch (LeaseLost|DeadlineReached $e) {
            throw $e;
        } catch (\Throwable $e) {
            return null;
        }
        $ref = InstallRef::of($id);
        if ($ref !== null) {
            self::$refs[$name] = $ref;
        }

        return $ref;
    }

    /** Drops the registration references read so far (start of a rollup run). */
    public static function newRun(): void
    {
        self::$refs = [];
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
        $salt = Sql::state($c, 'name_salt');
        if ($salt === null || $salt === '') {
            // no identity yet (it is created by the first rollup): a key wrapped now could not be opened later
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

    /** [private key, public key] of the stored install key, or null when there is none or it cannot be opened. */
    private static function storedPair(Connection $c): ?array
    {
        return self::unwrapPair($c, Sql::state($c, self::INSTALL_SK));
    }

    private static function unwrapPair(Connection $c, ?string $wrapped): ?array
    {
        if ($wrapped === null || $wrapped === '') {
            return null;
        }
        $sk = self::unwrap($c, $wrapped);

        return $sk === null ? null : [$sk, sodium_crypto_sign_publickey_from_secretkey($sk)];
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
     * Replaces the install key pair. When the previous key can be opened, it signs a key change statement for the
     * new key (stat_state 'install_pk_change'), which the next reports carry (changeStatement()) until one of them is
     * acknowledged (settleChange()):
     *   {parent_pk, new_pk, env, parent_head, at, sig}, sig = Ed25519(parent key,
     *   'df-stat-rekey-v2|' . env . '|' . parent_head . '|' . at . '|' . new_pk)
     * parent_head is the acknowledged head when it is a closed day of this env, else the head of the last closed day
     * (the genesis value of the env before the first close). A rekey
     * before that acknowledgement is signed again with the key that signed the pending statement, so the statement
     * always comes from the key the receiving side last saw. Without a previous key (lost, or never created) no
     * statement is made. Making the statement never stops the rekey.
     *
     * @param array|null $old [private key, public key] of the current key, when it was read before the salt changed
     * @return array ['public_key' => base64, 'previous' => base64|null, 'cross_signed' => bool]
     */
    public static function rekey(Connection $c, ?array $old = null): array
    {
        if (!self::sodium()) {
            throw new \RuntimeException('ext-sodium is not available.');
        }
        $old ??= self::storedPair($c);
        $signer = $old;
        try {
            $pending = self::storedChange($c);
            if ($pending !== null && $pending['new_pk'] === Sql::state($c, self::INSTALL_PK)) {
                $prev = self::unwrapPair($c, Sql::state($c, self::CHANGE_SK));
                if ($prev !== null && base64_encode($prev[1]) === $pending['parent_pk']) {
                    $signer = $prev;
                }
            }
        } catch (\Throwable $e) {
        }
        $kp = sodium_crypto_sign_keypair();
        $sk = sodium_crypto_sign_secretkey($kp);
        $pk = sodium_crypto_sign_publickey($kp);
        $change = null;
        try {
            $change = $signer === null ? null : self::makeChange($c, $signer, base64_encode($pk), time());
        } catch (\Throwable $e) {
            $change = null;
        }
        $c->transaction(function () use ($c, $sk, $pk, $change, $signer) {
            Sql::setState($c, self::INSTALL_SK, self::wrap($c, $sk));
            Sql::setState($c, self::INSTALL_PK, base64_encode($pk));
            if ($change !== null) {
                Sql::setState($c, self::CHANGE, Canonical::encode($change));
                Sql::setState($c, self::CHANGE_SK, self::wrap($c, $signer[0]));
            } else {
                $c->table('stat_state')->whereIn('name', [self::CHANGE, self::CHANGE_SK])->delete();
            }
        });

        return [
            'public_key'   => base64_encode($pk),
            'previous'     => $old === null ? null : base64_encode($old[1]),
            'cross_signed' => $change !== null,
        ];
    }

    /** The signed message of a key change statement. */
    public static function changeMessage(string $env, string $parentHead, int $at, string $newPk): string
    {
        return self::CHANGE_DOMAIN . $env . '|' . $parentHead . '|' . $at . '|' . $newPk;
    }

    /** A key change statement from $signer to $newPk, with the local 'parent_day' (not sent); null without an env. */
    private static function makeChange(Connection $c, array $signer, string $newPk, int $at): ?array
    {
        $env = (string)Sql::state($c, 'env_id');
        if ($env === '') {
            return null;
        }
        $last = $c->table('stat_chain')->orderBy('day', 'desc')->first(['day', 'head']);
        $last = $last === null ? null : (array)$last;
        $head = $last === null ? Canonical::genesis($env) : (string)$last['head'];
        // the acknowledged head, when it is a closed day of this env: DreamFactory holds it, while the days after it
        // may reach DreamFactory over several pages, the first of which need not contain the last closed day
        try {
            $ack = Report::ack($c);
            if ($ack !== null && $ack['ack_head'] !== $head && self::envFor($c, $ack['ack_day']) === $env &&
                $c->table('stat_chain')->where('day', $ack['ack_day'])->value('head') === $ack['ack_head']) {
                $head = $ack['ack_head'];
            }
        } catch (\Throwable $e) {
        }

        return [
            'parent_pk'   => base64_encode($signer[1]),
            'new_pk'      => $newPk,
            'env'         => $env,
            'parent_head' => $head,
            'at'          => $at,
            'sig'         => base64_encode(sodium_crypto_sign_detached(self::changeMessage($env, $head, $at, $newPk),
                $signer[0])),
            'parent_day'  => $last === null ? 0 : Dims::int($last['day']),
        ];
    }

    /** The stored statement (with parent_day), or null when there is none or it is not of this form. */
    private static function storedChange(Connection $c): ?array
    {
        $ch = json_decode((string)Sql::state($c, self::CHANGE), true);
        if (!is_array($ch)) {
            return null;
        }
        foreach (self::CHANGE_FIELDS as $f) {
            if (!isset($ch[$f]) || ($f === 'at' ? !is_int($ch[$f]) : !is_string($ch[$f]))) {
                return null;   // missing, or the earlier form {old, new, at, sig}
            }
        }

        return $ch;
    }

    /**
     * The key change statement a report carries now: the stored one when it hands over to the current install key of
     * the current env, else null. Never throws.
     */
    public static function changeStatement(Connection $c): ?array
    {
        try {
            $ch = self::storedChange($c);
            if ($ch === null || $ch['new_pk'] !== Sql::state($c, self::INSTALL_PK) ||
                $ch['env'] !== Sql::state($c, 'env_id')) {
                return null;
            }
            $out = [];
            foreach (self::CHANGE_FIELDS as $f) {
                $out[$f] = $ch[$f];
            }

            return $out;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Drops the pending statement and its signing key once the receiving side has seen a report carrying it: a report
     * that carried it was acknowledged ($carried), or an acknowledgement covers a day closed after the rekey (every
     * report with such a day carried it). Never throws.
     */
    public static function settleChange(Connection $c, int $ackDay, bool $carried = false): void
    {
        try {
            $ch = self::storedChange($c);
            if ($ch === null && Sql::state($c, self::CHANGE_SK) === null) {
                return;
            }
            if ($ch === null || $carried || $ackDay > Dims::int($ch['parent_day'] ?? 0)) {
                $c->table('stat_state')->whereIn('name', [self::CHANGE, self::CHANGE_SK])->delete();
            }
        } catch (\Throwable $e) {
        }
    }

    /**
     * Starts a new environment id for a deliberate copy of an instance (for example production copied to staging, or
     * an instance started from an image whose database already had an identity): the old id becomes the parent and a
     * new install key pair is made.
     *
     * While no day has been closed, the name salt is replaced as well (with the inventory snapshots and node facts
     * computed with the old one), so instances started from one image do not share it. Once a day has been closed the
     * salt is kept: the closed days' keyed names depend on it.
     *
     * Without an identity yet, this creates one.
     *
     * @return array ['env_id' => new id, 'parent_env_id' => old id or null, 'name_salt' => 'rotated'|'kept']
     */
    public static function newEnv(Connection $c, ?int $now = null): array
    {
        $now ??= time();
        $old = (string)Sql::state($c, 'env_id');
        $new = self::uuid4();
        $closed = $c->table('stat_chain')->exists();
        $rotate = !$closed;
        // the install key is wrapped with a key derived from the salt: read it before the salt changes
        $pair = ($rotate && self::sodium()) ? self::storedPair($c) : null;
        $last = $c->table('stat_chain')->max('day');
        $first = Dims::int(Sql::state($c, 'first_day'));
        $since = $last === null ? $first : Sql::nextDay(Dims::int($last));
        $history = self::envHistory($c);
        if ($old !== '') {
            if ($history === []) {
                $history[] = ['env' => $old, 'from' => 0];
            }
            $history[] = ['env' => $new, 'from' => $since];
        }
        $c->transaction(function () use ($c, $old, $new, $history, $rotate, $first, $now) {
            if ($old !== '') {
                Sql::setState($c, 'parent_env_id', $old, $now);
                Sql::setState($c, 'env_history', Canonical::encode($history), $now);
            }
            Sql::setState($c, 'env_id', $new, $now);
            if ($first <= 0) {
                Sql::setState($c, 'first_day', gmdate('Ymd', $now), $now);
            }
            if ($rotate) {
                Sql::setState($c, 'name_salt', base64_encode(random_bytes(32)), $now);
                // documents keyed with the old salt: the snapshot of today is taken again at the next rollup
                $c->table('stat_snapshot')->delete();
            }
        });
        if ($rotate) {
            try {
                // node facts hold keyed values too; each node computes them again within the hour
                $c->table('stat_node')->update(['env' => null]);
            } catch (\Throwable $e) {
            }
        }
        if (self::sodium()) {
            self::rekey($c, $pair);
        }

        return ['env_id' => $new, 'parent_env_id' => $old === '' ? null : $old,
                'name_salt' => $rotate ? 'rotated' : 'kept'];
    }

    /**
     * Creates the installation identity rows that are missing: env_id (a random UUID), name_salt (32 random bytes)
     * and first_day (today). Run by the rollup under its lease, in a short transaction of its own before anything is
     * folded. Rows that exist are never replaced (the first writer wins), and once a day has been closed nothing is
     * created any more: a new id or salt would not match the closed days (see Report::dayClose()).
     *
     * @return string[] names of the rows created
     */
    public static function ensureIdentity(Connection $c, int $now, ?Lease $lease = null): array
    {
        $missing = self::missingIdentity($c);
        if ($missing === [] || $c->table('stat_chain')->exists()) {
            return [];
        }
        $values = [
            'env_id'    => self::uuid4(),
            'name_salt' => base64_encode(random_bytes(32)),
            'first_day' => gmdate('Ymd', $now),
        ];
        $write = function (Connection $c) use ($missing, $values, $now) {
            if (self::$beforeIdentityInsert !== null) {
                (self::$beforeIdentityInsert)($c);
            }
            $rows = [];
            foreach ($missing as $name) {
                // an existing row without a value is filled in, never one that has a value
                $c->table('stat_state')->where('name', $name)->where(function ($q) {
                    $q->whereNull('value')->orWhere('value', '');
                })->update(['value' => $values[$name], 'updated_at' => $now]);
                $rows[] = ['name' => $name, 'value' => $values[$name], 'updated_at' => $now];
            }
            Sql::insertIgnore($c, 'stat_state', $rows, ['name']);
        };
        if ($lease !== null) {
            $lease->transaction($write, $now);
        } else {
            $c->transaction(fn() => $write($c));
        }
        $created = [];
        foreach ($missing as $name) {
            if (Sql::state($c, $name) === $values[$name]) {
                $created[] = $name;
            }
        }

        return $created;
    }

    /** Identity rows that are missing or empty. */
    public static function missingIdentity(Connection $c): array
    {
        $have = [];
        foreach ($c->table('stat_state')->whereIn('name', self::IDENTITY)->get(['name', 'value']) as $r) {
            $r = (array)$r;
            if ($r['value'] !== null && (string)$r['value'] !== '') {
                $have[(string)$r['name']] = true;
            }
        }

        return array_values(array_filter(self::IDENTITY, fn($n) => !isset($have[$n])));
    }

    /** True once the installation has its id and name salt. */
    public static function hasIdentity(Connection $c): bool
    {
        return array_intersect(self::missingIdentity($c), ['env_id', 'name_salt']) === [];
    }

    public static function uuid4(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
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
        self::$beforeIdentityInsert = null;
        self::$refs = [];
    }
}
