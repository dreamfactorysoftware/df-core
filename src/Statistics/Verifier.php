<?php

namespace DreamFactory\Core\Statistics;

use Illuminate\Database\Connection;

/**
 * Checks the closed daily records: each day's digest recomputed from its stored rows, adjustments, inventory, facts
 * and quality; the chain linkage; the MAC; the journal copy; exported files and acknowledgements. Also restores
 * missing or damaged days from the journal.
 *
 * What the checks can and cannot show: an edit by someone who also recomputes the digests and the chain is only
 * visible against a chain head held outside the instance (an attestation line or acknowledgement), and the MAC only
 * shows edits by someone without APP_KEY.
 */
final class Verifier
{
    /**
     * The document the digest of a closed day is computed over, rebuilt from the stored rows.
     */
    public static function document(Connection $c, array $chain): array
    {
        $day = Dims::int($chain['day']);
        $rows = [];
        $lastId = 0;
        do {
            $batch = $c->table('stat_day')->where('day', $day)->where('id', '>', $lastId)->orderBy('id')->limit(5000)
                ->get()->all();
            foreach ($batch as $r) {
                $r = (array)$r;
                $lastId = Dims::int($r['id']);
                $rows[] = $r;
            }
        } while (count($batch) === 5000);
        $adjust = array_map(fn($r) => (array)$r,
            $c->table('stat_adjust')->where('closed_in_day', $day)->orderBy('id')->get()->all());
        $snapDigest = (string)($chain['snapshot_digest'] ?? '');
        if ($snapDigest !== '') {
            $doc = $c->table('stat_snapshot')->where('day', $day)->value('doc');
            if ($doc !== null && $doc !== '') {
                $snapDigest = hash('sha256', (string)$doc);
            }
        }
        $facts = json_decode((string)($chain['day_facts'] ?? ''), true);
        $quality = json_decode((string)($chain['quality'] ?? ''), true);
        $envId = Keys::envFor($c, $day);

        return Canonical::dayDocument($envId, $day, Canonical::rows($rows), Canonical::adjustRows($adjust),
            $snapDigest === '' ? null : $snapDigest, is_array($facts) ? $facts : [], is_array($quality) ? $quality : []);
    }

    /**
     * Verifies the chain for days in [from, to] (all when not given). Options: 'from', 'to', 'journal' (compare with
     * the journal, default on when the journal is enabled).
     *
     * @return array status ok|mismatch, days, first_day, last_day, head, problems [day, code], warnings [day, code]
     */
    public static function verify(Connection $c, array $opts = []): array
    {
        $from = isset($opts['from']) ? (int)$opts['from'] : null;
        $to = isset($opts['to']) ? (int)$opts['to'] : null;
        $statKey = Keys::statKey();
        $keep = Report::keptFrom(time());   // older days no longer have their rows
        $problems = [];
        $warnings = [];
        $macOk = [];
        $prevHead = null;
        $prevDay = null;
        $first = null;
        $last = null;
        $head = null;
        $n = 0;
        foreach (self::chainRows($c, $to) as $row) {
            $day = Dims::int($row['day']);
            $inRange = $from === null || $day >= $from;
            // linkage is checked over the whole chain up to $to, digests only in range
            $expectPrev = $prevHead ?? Canonical::genesis(Keys::envFor($c, $day));
            if ($prevDay !== null && Sql::nextDay($prevDay) !== $day && $inRange) {
                $problems[] = ['day' => Sql::nextDay($prevDay), 'code' => 'day_missing'];
            }
            if ($inRange) {
                $n++;
                $first ??= $day;
                $last = $day;
                if ((string)$row['prev_head'] !== $expectPrev) {
                    $problems[] = ['day' => $day, 'code' => 'chain_broken'];
                }
                if (Canonical::head((string)$row['prev_head'], (string)$row['digest']) !== (string)$row['head']) {
                    $problems[] = ['day' => $day, 'code' => 'head_mismatch'];
                }
                if ($day >= $keep) {
                    $digest = Canonical::digest(self::document($c, $row));
                    if ($digest !== (string)$row['digest']) {
                        $problems[] = ['day' => $day, 'code' => 'digest_mismatch'];
                    }
                    $facts = hash('sha256', Canonical::encode(json_decode((string)$row['day_facts'], true) ?? []));
                    if ($facts !== (string)$row['facts_digest']) {
                        $problems[] = ['day' => $day, 'code' => 'facts_mismatch'];
                    }
                }
                $macOk[$day] = hash_equals(Canonical::mac((string)$row['head'], $statKey), (string)$row['mac']);
                $head = (string)$row['head'];
            }
            $prevHead = (string)$row['head'];
            $prevDay = $day;
        }
        // MAC: days closed before an APP_KEY change fail while later days pass; anything else is a mismatch
        if ($macOk !== []) {
            $days = array_keys($macOk);
            $firstPass = null;
            foreach ($days as $d) {
                if ($macOk[$d]) {
                    $firstPass = $d;
                    break;
                }
            }
            $suffixOk = $firstPass !== null;
            if ($suffixOk) {
                foreach ($days as $d) {
                    if ($d >= $firstPass && !$macOk[$d]) {
                        $suffixOk = false;
                    }
                }
            }
            if ($suffixOk && $firstPass !== $days[0]) {
                $warnings[] = ['day' => $firstPass, 'code' => 'mac_key_changed'];
            } elseif (!$suffixOk) {
                foreach ($macOk as $d => $ok) {
                    if (!$ok) {
                        $problems[] = ['day' => $d, 'code' => 'mac_mismatch'];
                    }
                }
            }
        }
        $journal = 'off';
        if ($opts['journal'] ?? Config::journal()) {
            $journal = (string)(Sql::state($c, Journal::STATUS) ?? 'on');
            $jp = Journal::compare($c, $from, $to);
            if ($jp !== []) {
                $journal = 'mismatch';
                foreach ($jp as $p) {
                    $problems[] = $p;
                }
            } elseif ($journal === 'mismatch') {
                $journal = 'on';
            }
        }
        usort($problems, fn($a, $b) => [$a['day'], $a['code']] <=> [$b['day'], $b['code']]);

        return [
            'status'    => $problems === [] ? 'ok' : 'mismatch',
            'days'      => $n,
            'first_day' => $first,
            'last_day'  => $last,
            'head'      => $head,
            'journal'   => $journal,
            'problems'  => $problems,
            'warnings'  => $warnings,
        ];
    }

    /** One-word summary of a verify result ('ok' or the first problem code). */
    public static function word(array $result): string
    {
        return $result['status'] === 'ok' ? 'ok' : (string)($result['problems'][0]['code'] ?? 'mismatch');
    }

    // ---- exported payloads ------------------------------------------------------------------------------------

    /**
     * Verifies an exported report (plaintext form): each day's digest recomputed from the day as exported, the
     * chain linkage inside the file, the summary, the attestation line's check characters and, when present and
     * ext-sodium is available, the signature with the install key the file names.
     */
    public static function verifyPayload(array $p): array
    {
        $problems = [];
        if (($p['payload'] ?? null) !== 'df-stat' || (int)($p['payload_version'] ?? 0) !== 1) {
            return ['status' => 'mismatch', 'problems' => [['day' => 0, 'code' => 'not_a_report']]];
        }
        $env = (string)($p['env_id'] ?? '');
        $prev = null;
        foreach ((array)($p['days'] ?? []) as $d) {
            $day = Dims::int($d['day'] ?? 0);
            $snapshot = $d['snapshot'] ?? null;
            $doc = Canonical::dayDocument((string)($d['env'] ?? $env), $day, (array)($d['rows'] ?? []), (array)($d['adjust'] ?? []),
                is_array($snapshot) ? hash('sha256', Canonical::encode($snapshot)) :
                    (is_string($d['snapshot_digest'] ?? null) ? $d['snapshot_digest'] : null),
                (array)($d['facts'] ?? []), (array)($d['quality'] ?? []));
            if (Canonical::digest($doc) !== ($d['digest'] ?? '')) {
                $problems[] = ['day' => $day, 'code' => 'digest_mismatch'];
            }
            if (Canonical::head((string)($d['prev_head'] ?? ''), (string)($d['digest'] ?? '')) !== ($d['head'] ?? '')) {
                $problems[] = ['day' => $day, 'code' => 'head_mismatch'];
            }
            if ($prev !== null && ($d['prev_head'] ?? '') !== $prev) {
                $problems[] = ['day' => $day, 'code' => 'chain_broken'];
            }
            $prev = (string)($d['head'] ?? '');
        }
        if (isset($p['summary']) && is_array($p['summary'])) {
            $sum = Report::summaryOfDays((array)($p['days'] ?? []));
            foreach ($sum as $k => $v) {
                if (array_key_exists($k, $p['summary']) && $p['summary'][$k] !== $v) {
                    $problems[] = ['day' => 0, 'code' => 'summary_mismatch:' . $k];
                }
            }
        }
        if (isset($p['attestation']) && is_string($p['attestation']) && $p['attestation'] !== '' &&
            !Report::attestationLineValid($p['attestation'])) {
            $problems[] = ['day' => 0, 'code' => 'attestation_check'];
        }
        $sig = 'absent';
        if (isset($p['signature']) && is_string($p['signature']) && $p['signature'] !== '') {
            if (!function_exists('sodium_crypto_sign_verify_detached')) {
                $sig = 'sodium_unavailable';
            } else {
                $pk = base64_decode((string)($p['install_pk'] ?? ''), true);
                $s = base64_decode($p['signature'], true);
                $ok = $pk !== false && $s !== false && strlen($pk) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES &&
                    strlen($s) === SODIUM_CRYPTO_SIGN_BYTES &&
                    sodium_crypto_sign_verify_detached($s, Report::signedMessage($p), $pk);
                $sig = $ok ? 'ok' : 'invalid';
                if (!$ok) {
                    $problems[] = ['day' => 0, 'code' => 'signature_invalid'];
                }
            }
        }

        return [
            'status'    => $problems === [] ? 'ok' : 'mismatch',
            'days'      => count((array)($p['days'] ?? [])),
            'head'      => $prev,
            'signature' => $sig,
            'problems'  => $problems,
        ];
    }

    // ---- acknowledgements -------------------------------------------------------------------------------------

    /**
     * Verifies an acknowledgement with the configured acknowledgement keys (kid => base64 Ed25519 public key).
     * Accepted forms: an array {env_id, ack_day, ack_head, plaintext_sha256?, server_time?, kid, sig} signed over the
     * canonical JSON without 'sig', or a line "DF-STAT-ACK v1 env=<id> day=<D> head=<hex64> kid=<kid> sig=<b64>"
     * signed over the text before " sig=".
     *
     * @return array|null ['env_id', 'ack_day', 'ack_head', ...] when the signature verifies
     */
    public static function verifyAck(array|string $ack, ?array $keys = null): ?array
    {
        $keys ??= Config::ackKeys();
        if (!function_exists('sodium_crypto_sign_verify_detached') || $keys === []) {
            return null;
        }
        if (is_string($ack)) {
            $line = trim($ack);
            if (!preg_match('/^(DF-STAT-ACK v1 env=([0-9a-f-]{36}) day=(\d{8}) head=([0-9a-f]{64}) kid=([A-Za-z0-9._-]{1,64}))' .
                ' sig=([A-Za-z0-9+\/=]+)$/', $line, $m)) {
                return null;
            }
            $data = ['env_id' => $m[2], 'ack_day' => (int)$m[3], 'ack_head' => $m[4], 'kid' => $m[5]];
            $msg = $m[1];
            $sig = base64_decode($m[6], true);
        } else {
            $sig = base64_decode((string)($ack['sig'] ?? ''), true);
            $data = $ack;
            unset($data['sig']);
            $msg = Canonical::encode($data);
        }
        $pk = base64_decode((string)($keys[$data['kid'] ?? ''] ?? ''), true);
        if ($sig === false || $pk === false || strlen($pk) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES ||
            strlen($sig) !== SODIUM_CRYPTO_SIGN_BYTES) {
            return null;
        }
        if (!sodium_crypto_sign_verify_detached($sig, $msg, $pk)) {
            return null;
        }
        if (!preg_match('/^[0-9a-f]{64}$/', (string)($data['ack_head'] ?? '')) || Dims::int($data['ack_day'] ?? 0) <= 0) {
            return null;
        }

        return $data;
    }

    /** Chain rows up to $to, oldest first, read 100 at a time. */
    private static function chainRows(Connection $c, ?int $to): \Generator
    {
        $after = 0;
        do {
            $q = $c->table('stat_chain')->where('day', '>', $after)->orderBy('day')->limit(100);
            if ($to !== null) {
                $q->where('day', '<=', $to);
            }
            $batch = $q->get()->all();
            foreach ($batch as $row) {
                $row = (array)$row;
                $after = Dims::int($row['day']);
                yield $row;
            }
        } while (count($batch) === 100);
    }

    // ---- rebuild ----------------------------------------------------------------------------------------------

    /**
     * Restores missing or damaged closed days from the journal. A day whose stored rows verify is never changed.
     * A journal line is used only when it is consistent in itself (digest and head) and links to the previous day.
     *
     * @return array report: restored_chain, restored_rows, restored_snapshots, skipped [day => reason], dry_run
     */
    public static function rebuild(Lease $lease, bool $dryRun = false, ?int $now = null): array
    {
        $now ??= time();
        $c = $lease->connection();
        $rep = ['restored_chain' => [], 'restored_rows' => [], 'restored_snapshots' => [], 'skipped' => [],
            'dry_run' => $dryRun];
        $prevHead = null;
        foreach (self::journalEntries() as $day => $e) {
            $doc = $e['doc'] ?? null;
            if (!is_array($doc) || ($doc['env'] ?? null) !== Keys::envFor($c, $day) ||
                Canonical::digest($doc) !== ($e['digest'] ?? '') ||
                Canonical::head((string)($e['prev_head'] ?? ''), (string)$e['digest']) !== ($e['head'] ?? '')) {
                $rep['skipped'][$day] = 'journal_line_invalid';
                $prevHead = null;
                continue;
            }
            $prev = $c->table('stat_chain')->where('day', '<', $day)->orderBy('day', 'desc')->value('head');
            $expect = $prev === null ? Canonical::genesis(Keys::envFor($c, $day)) : (string)$prev;
            $chain = $c->table('stat_chain')->where('day', $day)->first();
            $chain = $chain === null ? null : (array)$chain;
            if ($chain !== null && (string)$chain['digest'] === $e['digest'] && (string)$chain['head'] === $e['head']) {
                // chain row matches: restore the rows only if they no longer verify
                if (Canonical::digest(self::document($c, $chain)) === $e['digest']) {
                    $prevHead = $e['head'];
                    continue;
                }
                if (!$dryRun) {
                    $lease->transaction(function (Connection $c) use ($day, $e) {
                        self::restoreRows($c, $day, $e);
                    }, $now);
                }
                $rep['restored_rows'][] = $day;
            } elseif ($chain === null) {
                if ($e['prev_head'] !== $expect) {
                    $rep['skipped'][$day] = 'does_not_link';
                    continue;
                }
                if (!$dryRun) {
                    $lease->transaction(function (Connection $c) use ($day, $e) {
                        self::restoreRows($c, $day, $e);
                        $c->table('stat_chain')->insert(self::chainRow($day, $e));
                    }, $now);
                }
                $rep['restored_chain'][] = $day;
            } else {
                // the chain row differs from the journal: replace it only when the stored day does not verify
                $stored = Canonical::digest(self::document($c, $chain));
                if ($stored === (string)$chain['digest'] &&
                    Canonical::head((string)$chain['prev_head'], $stored) === (string)$chain['head']) {
                    $rep['skipped'][$day] = 'stored_day_verifies';
                    continue;
                }
                if ($e['prev_head'] !== $expect) {
                    $rep['skipped'][$day] = 'does_not_link';
                    continue;
                }
                if (!$dryRun) {
                    $lease->transaction(function (Connection $c) use ($day, $e) {
                        self::restoreRows($c, $day, $e);
                        $c->table('stat_chain')->where('day', $day)->delete();
                        $c->table('stat_chain')->insert(self::chainRow($day, $e));
                    }, $now);
                }
                $rep['restored_chain'][] = $day;
            }
            if (is_array($e['snapshot_doc'] ?? null) &&
                !$c->table('stat_snapshot')->where('day', $day)->exists()) {
                $json = Canonical::encode($e['snapshot_doc']);
                if (hash('sha256', $json) === ($e['chain']['snapshot_digest'] ?? '')) {
                    if (!$dryRun) {
                        $lease->transaction(fn(Connection $c) => Sql::insertIgnore($c, 'stat_snapshot', [[
                            'day' => $day, 'doc' => $json, 'digest' => hash('sha256', $json), 'taken_at' => $now,
                        ]], ['day']), $now);
                    }
                    $rep['restored_snapshots'][] = $day;
                }
            }
            $prevHead = $e['head'];
        }

        return $rep;
    }

    /** Journal entries of every month, one month in memory at a time, oldest first. */
    private static function journalEntries(): \Generator
    {
        foreach (Journal::months() as $f) {
            if (!preg_match('/journal-(\d{6})\.jsonl$/', $f, $m)) {
                continue;
            }
            $ym = (int)$m[1];
            foreach (Journal::entries($ym * 100 + 1, $ym * 100 + 31) as $day => $e) {
                yield $day => $e;
            }
        }
    }

    private static function chainRow(int $day, array $e): array
    {
        $ch = (array)($e['chain'] ?? []);
        $doc = $e['doc'];

        return [
            'day'             => $day,
            'rows'            => Dims::int($ch['rows'] ?? count($doc['rows'] ?? [])),
            'entries'         => Dims::int($ch['entries'] ?? 0),
            'digest'          => (string)$e['digest'],
            'snapshot_digest' => (string)($ch['snapshot_digest'] ?? ($doc['snapshot'] ?? '')),
            'facts_digest'    => hash('sha256', Canonical::encode($doc['facts'] ?? [])),
            'adjust_digest'   => hash('sha256', Canonical::encode($doc['adjust'] ?? [])),
            'prev_head'       => (string)$e['prev_head'],
            'head'            => (string)$e['head'],
            'mac'             => (string)($e['mac'] ?? ''),
            'quality'         => Canonical::encode($doc['quality'] ?? []),
            'day_facts'       => Canonical::encode($doc['facts'] ?? []),
            'version'         => substr((string)($ch['version'] ?? ''), 0, 32),
            'closed_at'       => Dims::int($ch['closed_at'] ?? 0),
        ];
    }

    /**
     * Replaces the daily rows and the adjustments closed in $day with the journal's export form. Restored rows carry
     * the export dimensions only (no service ids, names, app or role ids).
     */
    private static function restoreRows(Connection $c, int $day, array $e): void
    {
        $doc = $e['doc'];
        $c->table('stat_day')->where('day', $day)->delete();
        $c->table('stat_adjust')->where('closed_in_day', $day)->delete();
        $rows = [];
        foreach ((array)($doc['rows'] ?? []) as $r) {
            $rows[] = ['day' => $day] + self::fromCanonical($r, 0);
        }
        Sql::insert($c, 'stat_day', $rows);
        $adj = [];
        foreach ((array)($doc['adjust'] ?? []) as $r) {
            $adj[] = ['day' => Dims::int($r[0]), 'closed_in_day' => $day, 'reason' => 'restored'] +
                self::fromCanonical($r, 1) + ['created_at' => time()];
        }
        Sql::insert($c, 'stat_adjust', $adj);
    }

    /** stat_day / stat_adjust columns of one canonical row (export dims then measures, from $offset). */
    public static function fromCanonical(array $r, int $offset): array
    {
        $out = [];
        $i = $offset;
        foreach (Canonical::EXPORT_DIMS as $k => $type) {
            $v = $r[$i++] ?? null;
            $out[$k] = $type === 'i' ? Dims::int($v) : (string)$v;
        }
        foreach (Dims::MEASURES as $m) {
            $out[$m] = Dims::int($r[$i++] ?? 0);
        }
        $local = Dims::normalize([
            'kind'         => $out['kind'],
            'channel'      => $out['channel'],
            'origin'       => $out['origin'],
            'service_type' => str_starts_with($out['type_x'], 'custom:') ? '' : $out['type_x'],
            'verb'         => $out['verb'],
            'status'       => $out['status'],
            'stop'         => $out['stop'],
            'cache_hit'    => $out['cache_hit'],
            'requestor'    => $out['requestor'],
            'admin'        => $out['admin'],
            'agent'        => $out['agent'],
            'mcp_method'   => $out['mcp_method'],
            'outcome'      => $out['outcome'],
            'flags'        => $out['flags'],
        ]);
        $exportDims = array_slice($r, $offset, count(Canonical::EXPORT_DIMS));

        return array_merge($local, $out, [
            'service_group' => str_starts_with($out['group_x'], 'custom:') ? '' : substr($out['group_x'], 0, 24),
            // restored rows lose their local ids, so the key is taken over the export dimensions
            'dims_key'      => md5('restored:' . Canonical::encode($exportDims)),
        ]);
    }
}
