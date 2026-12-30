<?php

namespace DreamFactory\Core\Components;

use DreamFactory\Core\Models\App;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * API keys that were replaced and go on working for a while beside the new key of their app (app_key_overlap).
 *
 * Both keys lead to the same app, so role, limits, lookups and the switch of the app are the same for both. Of the old
 * key only a SHA-256 digest is kept. app.old_key_until says until when an old key of the app works; it is part of the
 * cached app info, so a call with a current key costs nothing extra.
 *
 * All times are UTC, "Y-m-d H:i:s".
 */
class KeyOverlap
{
    const TABLE = 'app_key_overlap';

    /** Longest overlap, in hours. */
    const MAX_HOURS = 168;

    /** Overlaps are listed for this long after their end. */
    const KEEP_DAYS = 90;

    /** The time of the last call is written at most once in this many seconds. */
    const CALL_SECONDS = 10;

    /** The migration has run. */
    public static function available(): bool
    {
        return Schema::hasTable(static::TABLE) && Schema::hasColumn('app', 'old_key_until');
    }

    public static function now(int $plusSeconds = 0): string
    {
        return gmdate('Y-m-d H:i:s', now()->getTimestamp() + $plusSeconds);
    }

    public static function isRunning($until): bool
    {
        return !empty($until) && static::time($until) > static::now();
    }

    /**
     * Whose old key this is, while it works.
     *
     * @return array{app_id: int, old_key_id: int}|null
     */
    public static function find(string $key): ?array
    {
        $found = Cache::get(static::cacheKey(static::digest($key)));

        return static::isUsable($found) ? ['app_id' => $found['app_id'], 'old_key_id' => $found['old_key_id']] : null;
    }

    /**
     * Whose key this is by the database, current or old, in one query: a current key and one that nobody has cost no
     * more than without overlaps.
     *
     * @return array{app_id: int, old_key_id: int|null}|null
     */
    public static function look(string $key): ?array
    {
        $digest = static::digest($key);
        $current = DB::table('app')->where('api_key', $key)
            ->select(['id as app_id', DB::raw('0 as id'), DB::raw('NULL as ends_at')]);
        try {
            $rows = (clone $current)->unionAll(
                DB::table(static::TABLE)->where('digest', $digest)->where('ends_at', '>', static::now())
                    ->select(['app_id', 'id', 'ends_at'])
            )->get();
        } catch (QueryException $e) {
            // the table arrives with a migration
            $rows = $current->get();
        }
        $row = $rows->firstWhere('id', 0) ?? $rows->first();
        if (null === $row) {
            return null;
        }
        if (0 === (int)$row->id) {
            return ['app_id' => (int)$row->app_id, 'old_key_id' => null];
        }
        $found = static::entry($row);
        // add: what was noted meanwhile stays
        Cache::add(static::cacheKey($digest), $found, static::ttl($found['ends_at']));

        return static::find($key);
    }

    /**
     * What app.old_key_until becomes when the key of the app is about to change, or null to leave it.
     */
    public static function untilAfterReplacing(App $app, int $hours): ?string
    {
        $until = $app->getAttributes()['old_key_until'] ?? null;
        if ($hours <= 0) {
            return static::isRunning($until) ? static::now() : null;
        }
        $others = static::isRunning($until)
            ? DB::table(static::TABLE)->where('app_id', $app->id)
                ->where('digest', '<>', static::digest((string)$app->api_key))->max('ends_at')
            : null;

        return max(static::now($hours * 3600), $others ? static::time($others) : '');
    }

    /**
     * The key of the app has changed. With hours, the old one goes on for so long, and so do earlier ones that still
     * work. Without, all of them end.
     */
    public static function replaced(App $app, string $oldKey, int $hours): void
    {
        // the key may be an old one that is taken into use again
        static::remove(DB::table(static::TABLE)->where('digest', static::digest((string)$app->api_key)));
        if ($hours <= 0) {
            static::end($app->id);

            return;
        }

        DB::table(static::TABLE)->where('ends_at', '<', static::now(-86400 * static::KEEP_DAYS))->delete();
        $digest = static::digest($oldKey);
        DB::table(static::TABLE)->updateOrInsert(['digest' => $digest], [
            'app_id'                => $app->id,
            'replaced_at'           => static::now(),
            'ends_at'               => static::now($hours * 3600),
            'last_call_at'          => null,
            'last_call_from'        => null,
            'new_key_first_call_at' => null,
        ]);
        static::settle(fn() => static::renewCache($digest));
        Cache::forget(static::newKeyFlag($app->id));
    }

    /**
     * Changes when the old keys of an app that still work end; 0 hours is now. Counts from now.
     *
     * @param int|null $id only this one
     *
     * @return int number of keys it was changed for
     */
    public static function endIn(App $app, int $hours, ?int $id = null): int
    {
        if ($hours <= 0) {
            $changed = static::end($app->id, $id);
        } else {
            $digests = static::running($app->id, $id)->pluck('digest', 'id');
            $changed = $digests->count();
            DB::table(static::TABLE)->whereIn('id', $digests->keys())->update(['ends_at' => static::now($hours * 3600)]);
            static::settle(fn() => $digests->each(fn($digest) => static::renewCache($digest)));
        }
        if ($changed) {
            $until = static::running($app->id)->max('ends_at');
            $app->old_key_until = $until ? static::time($until) : static::now();
            $app->save();
        }

        return $changed;
    }

    /** The app is gone. */
    public static function forgetApp(int $appId): void
    {
        static::remove(DB::table(static::TABLE)->where('app_id', $appId));
    }

    /** Whether an app other than this new one still has this key as an old one that works. */
    public static function isTaken(string $key): bool
    {
        return Schema::hasTable(static::TABLE) &&
            DB::table(static::TABLE)->where('digest', static::digest($key))->where('ends_at', '>', static::now())->exists();
    }

    /**
     * Notes a call with an old key, or the first one with the new key while an old one still works. Runs after the
     * response is sent.
     */
    public static function called(int $appId, ?int $oldKeyId, ?string $address): void
    {
        if ($oldKeyId) {
            if (Cache::add('app_key_overlap:called:' . $oldKeyId, 1, static::CALL_SECONDS)) {
                DB::table(static::TABLE)->where('id', $oldKeyId)
                    ->update(['last_call_at' => static::now(), 'last_call_from' => $address]);
            }
        } elseif (Cache::add(static::newKeyFlag($appId), 1, 3600)) {
            DB::table(static::TABLE)->where('app_id', $appId)->whereNull('new_key_first_call_at')
                ->update(['new_key_first_call_at' => static::now()]);
        }
    }

    /**
     * Old keys that work or have worked beside a new one, the latest first.
     *
     * @param int|null $appId null for all apps
     */
    public static function listed(?int $appId = null): array
    {
        if (!static::available()) {
            return [];
        }
        $rows = DB::table(static::TABLE)->join('app', 'app.id', '=', static::TABLE . '.app_id')
            ->when($appId, fn($q) => $q->where('app_id', $appId))
            ->orderByDesc('replaced_at')->orderByDesc(static::TABLE . '.id')
            ->get([static::TABLE . '.*', 'app.name', 'app.is_active']);

        return $rows->map(fn($row) => [
            'id'                    => (int)$row->id,
            'app_id'                => (int)$row->app_id,
            'app_name'              => $row->name,
            // a stopped app is stopped for both keys
            'works'                 => static::isRunning($row->ends_at) && $row->is_active,
            'ended'                 => !static::isRunning($row->ends_at),
            'replaced_at'           => static::time($row->replaced_at),
            'ends_at'               => static::time($row->ends_at),
            'last_call_at'          => static::time($row->last_call_at),
            'last_call_from'        => $row->last_call_from,
            'new_key_first_call_at' => static::time($row->new_key_first_call_at),
        ])->all();
    }

    private static function end(int $appId, ?int $id = null): int
    {
        $digests = static::running($appId, $id)->pluck('digest', 'id');
        if ($digests->isNotEmpty()) {
            DB::table(static::TABLE)->whereIn('id', $digests->keys())->update(['ends_at' => static::now()]);
            static::settle(fn() => $digests->each(fn($digest) => static::closeCache($digest)));
        }

        return $digests->count();
    }

    private static function running(int $appId, ?int $id = null)
    {
        return DB::table(static::TABLE)->where('app_id', $appId)->where('ends_at', '>', static::now())
            ->when($id, fn($q) => $q->where('id', $id));
    }

    private static function remove($rows): void
    {
        $digests = (clone $rows)->pluck('digest');
        if ($digests->isNotEmpty()) {
            $rows->delete();
            static::settle(fn() => $digests->each(fn($digest) => static::closeCache($digest)));
        }
    }

    /** Now, for this request, and again when a transaction around it is through. */
    private static function settle(\Closure $cache): void
    {
        $cache();
        if (DB::transactionLevel() > 0) {
            DB::afterCommit($cache);
        }
    }

    private static function renewCache(string $digest): void
    {
        if ($row = DB::table(static::TABLE)->where('digest', $digest)->first(['id', 'app_id', 'ends_at'])) {
            $found = static::entry($row);
            Cache::put(static::cacheKey($digest), $found, static::ttl($found['ends_at']));
        }
    }

    /** Notes the end rather than forgetting the entry: a look-up that began before the end cannot bring it back. */
    private static function closeCache(string $digest): void
    {
        Cache::put(static::cacheKey($digest), ['ended' => true], 60);
    }

    private static function entry(object $row): array
    {
        return [
            'app_id'     => (int)$row->app_id,
            'old_key_id' => (int)$row->id,
            'ends_at'    => static::time($row->ends_at),
        ];
    }

    private static function isUsable($found): bool
    {
        return is_array($found) && static::isRunning($found['ends_at'] ?? null);
    }

    private static function ttl(string $endsAt): int
    {
        return max(1, min((int)config('df.default_cache_ttl'), strtotime($endsAt . ' UTC') - now()->getTimestamp()));
    }

    /** Some databases return fractions of a second. */
    private static function time($value): ?string
    {
        return empty($value) ? null : substr(str_replace('T', ' ', (string)$value), 0, 19);
    }

    private static function digest(string $key): string
    {
        return hash('sha256', $key);
    }

    private static function cacheKey(string $digest): string
    {
        return 'oldkey2appid:' . $digest;
    }

    private static function newKeyFlag(int $appId): string
    {
        return 'app_key_overlap:new:' . $appId;
    }
}
