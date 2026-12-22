<?php

namespace DreamFactory\Core\Utility;

use Carbon\Carbon;
use DreamFactory\Core\Exceptions\UnauthorizedException;
use DreamFactory\Core\Models\User;
use DreamFactory\Core\Models\UserAppRole;
use Tymon\JWTAuth\Blacklist;
use Tymon\JWTAuth\Claims\Collection as ClaimCollection;
use Tymon\JWTAuth\Claims\Custom;
use Tymon\JWTAuth\Exceptions\JWTException;
use Tymon\JWTAuth\Exceptions\TokenExpiredException;
use Tymon\JWTAuth\Exceptions\TokenInvalidException;
use Tymon\JWTAuth\Token;
use Tymon\JWTAuth\Payload;
use Tymon\JWTAuth\Validators\PayloadValidator;
use DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use JWTAuth;
use JWTFactory;

class JWTUtilities
{
    /**
     * @param      $userId
     * @param      $email
     * @param bool $forever
     *
     * @return string
     */
    public static function makeJWTByUser($userId, $email, $forever = false)
    {
        if (\Config::get('df.allow_forever_sessions') === false) {
            $forever = false;
        }
        $customClaims = ['user_id' => $userId, 'forever' => $forever];
        $customClaimFields = config('jwt.custom_claims');
        if (!empty($customClaimFields)) {
            /** @var User $user */
            $user = User::find($userId);
            if (!empty($user)) {
                $user = $user->toArray();
                foreach ($customClaimFields as $ccf) {
                    $value = array_get($user, $ccf);
                    if (!empty($value)) {
                        $customClaims[$ccf] = $value;
                    }
                }
            }
        }

        /** @type Payload $payload */
        /** @noinspection PhpUndefinedMethodInspection */
        $payload = JWTFactory::sub(md5($email))->customClaims($customClaims)->make();
        /** @type Token $token */
        $token = JWTAuth::manager()->encode($payload);
        $tokenValue = $token->get();
        static::addTokenRecord($payload);

        return $tokenValue;
    }

    /**
     * Verifies JWT user.
     *
     * @param Payload $payload
     *
     * @return bool
     * @throws TokenInvalidException
     */
    public static function verifyUser($payload)
    {
        $userId = $payload->get('user_id');
        $userKey = $payload->get('sub');
        $userInfo = ($userId) ? User::getCachedInfo($userId) : null;

        if (!empty($userInfo) && $userKey === md5($userInfo['email'])) {
            return true;
        } else {
            throw new TokenInvalidException('User verification failed.');
        }
    }

    /**
     * Refreshes a JWT token.
     * Re-issues new JWT token if the original token is marked as 'forever'
     *
     * NOTE: No tokens (including forever tokens) can ever be
     * refreshed after refresh TTL has passed.
     *
     * @return string
     * @throws \DreamFactory\Core\Exceptions\UnauthorizedException
     */
    public static function refreshToken()
    {
        $token = Session::getSessionToken();
        //-----------------------------------------------------------------
        // This will avoid TokenExpiredException error as long as we are
        // still in the refresh TTL window. Will still allow throwing
        // TokenExpiredException after refresh TTL has passed.
        //
        // NOTE: No tokens (including forever tokens) can ever be
        // refreshed after refresh TTL has passed.
        JWTAuth::manager()->setRefreshFlow();
        //-----------------------------------------------------------------

        try {
            JWTAuth::setToken($token);

            // Checks for token validity - Expired TTL, Expired Refresh TTL, Blacklisted.
            JWTAuth::checkOrFail();

            // Retrieve the 'forever' flag (remember_me flag set to true during login.)
            $payloadArray = JWTAuth::manager()->getJWTProvider()->decode($token);
            $forever = boolval(array_get($payloadArray, 'forever'));
            // Retrieve the user associated with the token
            $userId = array_get($payloadArray, 'user_id');
            /** @var User $user */
            $user = User::find($userId);

            // If token is marked forever then re-issue a new token (not refresh)
            // in order to bump up the refresh TTL for the new token.
            if ($forever) {
                // Clear any existing claims. We will be re-issuing a new token with new claims
                // based on the same user of the original token.
                JWTFactory::claims([]);
                // Re-issue new token.
                Session::setUserInfoWithJWT($user, $forever);
            } else {
                $newToken = JWTAuth::refresh(true);
                JWTAuth::setToken($newToken);
                $payload = JWTAuth::getPayload();
                // Record the new token
                static::addTokenRecord($payload);
                Session::setSessionToken($newToken);
                $userInfo = $user->toArray();
                $userInfo['is_sys_admin'] = $user->is_sys_admin;
                Session::setUserInfo($userInfo);
            }
            // Invalidate and remove from our token mapping
            static::invalidate($token);
        } catch (JWTException $e) {
            throw new UnauthorizedException('Token refresh failed. ' . $e->getMessage());
        }

        return Session::getSessionToken();
    }

    public static function isForever($token)
    {
        $payloadArray = JWTAuth::manager()->getJWTProvider()->decode($token);
        $forever = boolval(array_get($payloadArray, 'forever'));

        return $forever;
    }

    /**
     * @param $token
     */
    public static function invalidate($token)
    {
        JWTAuth::setToken($token);
        $payload = JWTAuth::manager()->getJWTProvider()->decode($token);
        static::removeTokenRecord($payload, $token);
        try {
            JWTAuth::invalidate();
        } catch (TokenExpiredException $e) {
            //If the token is expired already then do nothing here. The token record is already removed above.
        }
    }

    /**
     * Clears the records of sessions that can neither be used nor refreshed any more. A session
     * that has expired but can still be refreshed keeps its record, so ending the user's sessions
     * covers it too. Expired sessions that earlier versions listed in token_map leave that table;
     * those that can still be refreshed get a record in token_record.
     *
     * @return int
     */
    public static function clearAllExpiredTokenMaps()
    {
        $now = (int)Carbon::now()->format('U');
        $refreshableSince = $now - static::refreshWindow();

        if (!static::hasTokenRecordTable()) {
            return DB::table('token_map')->where('exp', '<', $now)->delete();
        }

        $cleared = DB::table('token_record')
            ->where('exp', '<', $now)
            ->where('iat', '<', $refreshableSince)
            ->delete();

        $expired = DB::table('token_map')->where('exp', '<', $now);
        $refreshable = (clone $expired)->where('iat', '>=', $refreshableSince)->get(['user_id', 'token']);
        foreach ($refreshable as $row) {
            try {
                $claims = JWTAuth::manager()->getJWTProvider()->decode($row->token);
            } catch (JWTException $e) {
                continue; // A token that does not decode with the current key cannot be refreshed either.
            }
            if (!empty($claims['jti'])) {
                DB::table('token_record')->insert([
                    'user_id' => $row->user_id,
                    'jti'     => (string)$claims['jti'],
                    'iat'     => (int)array_get($claims, 'iat'),
                    'exp'     => (int)array_get($claims, 'exp'),
                ]);
            }
        }

        return $cleared + $expired->delete();
    }

    /**
     * Seconds after its issue time during which an expired session can still be refreshed
     * (jwt.refresh_ttl, in minutes). When that is not a positive number, a session ends when it
     * expires, as it does for the JWT blacklist.
     *
     * @return int
     */
    protected static function refreshWindow()
    {
        return max(0, (int)config('jwt.refresh_ttl')) * 60;
    }

    /**
     * Ends every session of the user.
     *
     * @param $userId
     *
     * @return int
     */
    public static function invalidateTokenByUserId($userId)
    {
        if (!static::hasTokenRecordTable()) {
            return static::invalidateTokenMapByUserId($userId);
        }

        $records = DB::table('token_record')->where('user_id', $userId)->get(['id', 'jti', 'iat', 'exp']);
        foreach ($records as $record) {
            static::blacklistTokenRecord($record->jti, $record->iat, $record->exp);
        }

        $removed = 0;
        if ($records->isNotEmpty()) {
            // Sessions started meanwhile have higher ids and stay recorded.
            $removed = DB::table('token_record')
                ->where('user_id', $userId)
                ->where('id', '<=', $records->max('id'))
                ->delete();
        }

        return $removed + static::invalidateTokenMapByUserId($userId);
    }

    public static function invalidateTokenByRoleId($roleId)
    {
        $userAppRole = UserAppRole::whereRoleId($roleId)->get(['user_id']);

        if (!empty($userAppRole) && is_array($userAppRole)) {
            foreach ($userAppRole as $uar) {
                static::invalidateTokenByUserId($uar->user_id);
            }
        }
    }

    public static function invalidateTokenByAppId($appId)
    {
        $userAppRole = UserAppRole::whereAppId($appId)->get(['user_id']);

        if (!empty($userAppRole) && is_array($userAppRole)) {
            foreach ($userAppRole as $uar) {
                static::invalidateTokenByUserId($uar->user_id);
            }
        }
    }

    /**
     * Adds a session to the blacklist from its token id (jti), issue time and expiry time, so a
     * session can be ended without its token. Nothing is added once the session can neither be
     * used nor refreshed any more.
     *
     * @param string         $jti
     * @param int            $iat
     * @param int            $exp
     * @param Blacklist|null $blacklist defaults to the blacklist JWTAuth checks
     *
     * @return bool true when the session is on the blacklist
     */
    public static function blacklistTokenRecord($jti, $iat, $exp, ?Blacklist $blacklist = null)
    {
        $blacklist = $blacklist ?: JWTAuth::manager()->getBlacklist();
        $usableUntil = max((int)$exp, (int)$iat + (int)$blacklist->getRefreshTTL() * 60);
        if (!is_string($jti) || '' === $jti || $usableUntil < time()) {
            return false;
        }

        // The blacklist keys the entry on the jti and keeps it as long as iat and exp require.
        $claims = new ClaimCollection([
            new Custom('jti', $jti),
            new Custom('iat', (int)$iat),
            new Custom('exp', (int)$exp),
        ]);
        $validator = (new PayloadValidator())->setRequiredClaims([])->setRefreshTTL(null);

        return $blacklist->add(new Payload($claims, $validator, true));
    }

    /**
     * Ends the user's sessions listed in token_map, where versions before token_record kept them.
     *
     * @param $userId
     *
     * @return int
     */
    protected static function invalidateTokenMapByUserId($userId)
    {
        $rows = DB::table('token_map')->where('user_id', $userId)->get(['token']);
        if ($rows->isEmpty()) {
            return 0;
        }

        foreach ($rows as $row) {
            try {
                $claims = JWTAuth::manager()->getJWTProvider()->decode($row->token);
                static::blacklistTokenRecord(
                    array_get($claims, 'jti'),
                    array_get($claims, 'iat'),
                    array_get($claims, 'exp')
                );
            } catch (JWTException $e) {
                // A token that does not decode with the current key cannot be used either.
            }
        }

        return DB::table('token_map')->where('user_id', $userId)->delete();
    }

    /**
     * @param array  $claims claims of the token being ended
     * @param string $token
     *
     * @return int
     */
    protected static function removeTokenRecord($claims, $token)
    {
        $removed = 0;
        if (static::hasTokenRecordTable()) {
            $removed = DB::table('token_record')->where('jti', (string)array_get($claims, 'jti'))->delete();
        }

        // An earlier version may have listed the same token in token_map.
        return $removed + DB::table('token_map')
                ->where('user_id', array_get($claims, 'user_id'))
                ->where('token', (string)$token)
                ->delete();
    }

    /**
     * Records the token id (jti) with its issue and expiry times, which is what ending the
     * session later needs. The token itself is not stored.
     *
     * @param Payload $payload
     *
     * @return bool
     */
    protected static function addTokenRecord($payload)
    {
        if (!static::hasTokenRecordTable()) {
            return false;
        }

        return DB::table('token_record')->insert([
            'user_id' => $payload->get('user_id'),
            'jti'     => $payload->get('jti'),
            'iat'     => $payload->get('iat'),
            'exp'     => $payload->get('exp'),
        ]);
    }

    /**
     * Whether the token_record table is there. php artisan migrate adds it; until then sign-in and
     * refresh work without recording the session, and ending a user's sessions covers only those
     * listed in token_map. A warning is logged at most once an hour meanwhile.
     *
     * @return bool
     */
    protected static function hasTokenRecordTable()
    {
        if (Schema::hasTable('token_record')) {
            return true;
        }

        if (Cache::add('jwt:token_record_missing_logged', true, 3600)) {
            Log::warning(
                'Table token_record not found: run "php artisan migrate". Sessions are not recorded until then.'
            );
        }

        return false;
    }
}
