<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One row per signed-in session: the token id (jti) with its issue and expiry times. This is all
 * that is needed to end a user's sessions (password change, deactivation, ...), so the token itself
 * is not kept. Sessions listed in token_map by earlier versions are carried over, and stay signed in.
 *
 * token_map itself is left in place for earlier versions that share this database.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('token_record')) {
            Schema::create('token_record', function (Blueprint $t) {
                $t->increments('id');
                $t->integer('user_id')->unsigned()->index();
                $t->foreign('user_id')->references('id')->on('user')->onDelete('cascade');
                $t->string('jti', 64)->index();
                $t->integer('iat')->unsigned();
                $t->integer('exp')->unsigned()->index();
            });
        }

        if (Schema::hasTable('token_map')) {
            $this->moveTokenMap();
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('token_record');
    }

    /**
     * Copies the jti, issue and expiry time of every session in token_map that can still be used
     * or refreshed to token_record, and removes the rows it read from token_map. Sessions past
     * their refresh window are dropped, as the runtime clean-up does, and so are rows of users
     * that no longer exist. Rows written while this runs stay in token_map, where the runtime
     * still finds them.
     *
     * Each statement runs on its own, so sign-ins served meanwhile by earlier versions sharing
     * this database wait at most for one statement. token_map has no key. A token issued or
     * refreshed from now on expires at least jwt.ttl from now, so the rows read are removed in one
     * statement by expiry time, except those issued or refreshed in the last minute, which are
     * removed by their token once the table holds little else.
     *
     * @return int number of sessions carried over
     */
    public function moveTokenMap(): int
    {
        $now = time();
        $settled = $now + (int)config('jwt.ttl') * 60 - 60;
        $refreshableSince = $now - max(0, (int)config('jwt.refresh_ttl')) * 60;

        $rows = DB::table('token_map')
            ->leftJoin('user', 'user.id', '=', 'token_map.user_id')
            ->where(function ($q) use ($now, $refreshableSince) {
                $q->where('token_map.exp', '>=', $now)->orWhere('token_map.iat', '>=', $refreshableSince);
            })
            ->select(['token_map.user_id', 'token_map.token', 'token_map.iat', 'token_map.exp', 'user.id as known_user']);
        $records = [];
        $recent = [];
        foreach ($rows->cursor() as $row) {
            if ($row->exp >= $settled) {
                $recent[] = $row->token;
            }
            $jti = null === $row->known_user ? null : $this->jtiOf($row->token);
            if (null !== $jti) {
                $records[] = ['user_id' => $row->user_id, 'jti' => $jti, 'iat' => $row->iat, 'exp' => $row->exp];
            }
        }

        foreach (array_chunk($records, 500) as $chunk) {
            DB::table('token_record')->insert($chunk);
        }
        DB::table('token_map')->where('exp', '<', $settled)->delete();
        foreach (array_chunk(array_values(array_unique($recent)), 200) as $chunk) {
            DB::table('token_map')->whereIn('token', $chunk)->delete();
        }

        return count($records);
    }

    /**
     * Reads the jti claim of a stored token. The signature is not needed for that.
     *
     * @param mixed $token
     *
     * @return string|null
     */
    public function jtiOf($token): ?string
    {
        $parts = explode('.', (string)$token);
        if (3 !== count($parts)) {
            return null;
        }

        $claims = json_decode((string)base64_decode(strtr($parts[1], '-_', '+/')), true);
        $jti = is_array($claims) ? ($claims['jti'] ?? null) : null;

        return (is_string($jti) && '' !== $jti && strlen($jti) <= 64) ? $jti : null;
    }
};
