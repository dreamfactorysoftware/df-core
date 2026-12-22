<?php

use DreamFactory\Core\Models\User;
use DreamFactory\Core\Utility\JWTUtilities;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Tymon\JWTAuth\Facades\JWTAuth;

/**
 * Session records on the system database: what is stored at sign-in, and how sessions are ended.
 */
class TokenRecordSessionTest extends \DreamFactory\Core\Testing\TestCase
{
    const EMAIL = 'token-record@example.com';

    /** A user id that does not exist. */
    const ORPHAN = 987654;

    /** @var User */
    protected $user;

    public function setUp(): void
    {
        parent::setUp();

        if (empty(config('jwt.secret'))) {
            config(['jwt.secret' => 'token-record-session-test-key-0123456789ab']);
        }
        User::whereEmail(static::EMAIL)->delete();
        $this->user = User::create(['name' => 'Token Record', 'email' => static::EMAIL, 'is_active' => 1]);
    }

    public function tearDown(): void
    {
        DB::table('token_map')->where('user_id', static::ORPHAN)->delete();
        User::whereEmail(static::EMAIL)->delete();
        parent::tearDown();
    }

    protected function signIn(): string
    {
        return JWTUtilities::makeJWTByUser($this->user->id, $this->user->email);
    }

    /**
     * A token of the user issued $age seconds ago that expired $expiredFor seconds ago.
     */
    protected function issuedEarlier(int $age, int $expiredFor): string
    {
        $now = time();

        return JWTAuth::manager()->getJWTProvider()->encode([
            'sub'     => md5(static::EMAIL),
            'iss'     => 'http://localhost/api/v2/user/session',
            'iat'     => $now - $age,
            'exp'     => $now - $expiredFor,
            'nbf'     => $now - $age,
            'jti'     => Illuminate\Support\Str::random(16),
            'user_id' => $this->user->id,
            'forever' => false,
        ]);
    }

    /**
     * A token of the user issued $age seconds ago and refreshed just now: the refreshed token keeps
     * the original issue time and expires a full jwt.ttl from now.
     */
    protected function refreshedNow(int $age): string
    {
        $now = time();

        return JWTAuth::manager()->getJWTProvider()->encode([
            'sub'     => md5(static::EMAIL),
            'iss'     => 'http://localhost/api/v2/user/session',
            'iat'     => $now - $age,
            'exp'     => $now + (int)config('jwt.ttl') * 60,
            'nbf'     => $now - $age,
            'jti'     => Illuminate\Support\Str::random(16),
            'user_id' => $this->user->id,
            'forever' => false,
        ]);
    }

    protected function record(string $token): void
    {
        $claims = JWTAuth::manager()->getJWTProvider()->decode($token);
        DB::table('token_record')->insert(
            ['user_id' => $this->user->id, 'jti' => $claims['jti'], 'iat' => $claims['iat'], 'exp' => $claims['exp']]
        );
    }

    /**
     * Whether an expired token can still be refreshed into a new session. Does not refresh it.
     */
    protected function isRefreshable(string $token): bool
    {
        try {
            JWTAuth::manager()->setRefreshFlow()->decode(new Tymon\JWTAuth\Token($token));

            return true;
        } catch (Tymon\JWTAuth\Exceptions\JWTException $e) {
            return false;
        } finally {
            JWTAuth::manager()->setRefreshFlow(false);
        }
    }

    /**
     * Seconds after which a session can no longer be refreshed.
     */
    protected function refreshWindow(): int
    {
        return (int)config('jwt.refresh_ttl') * 60;
    }

    protected function jti(string $token): string
    {
        return JWTAuth::manager()->getJWTProvider()->decode($token)['jti'];
    }

    protected function isUsable(string $token): bool
    {
        $usable = JWTAuth::setToken($token)->check();
        JWTAuth::unsetToken();

        return $usable;
    }

    protected function records()
    {
        return DB::table('token_record')->where('user_id', $this->user->id)->get();
    }

    /**
     * Writes the session the way versions before token_record did.
     */
    protected function listInTokenMap(string $token): void
    {
        $claims = JWTAuth::manager()->getJWTProvider()->decode($token);
        DB::table('token_record')->where('jti', $claims['jti'])->delete();
        DB::table('token_map')->insert(
            ['user_id' => $this->user->id, 'token' => $token, 'iat' => $claims['iat'], 'exp' => $claims['exp']]
        );
    }

    public function testSignInRecordsTheSessionWithoutTheToken()
    {
        $token = $this->signIn();
        $records = $this->records();

        $this->assertCount(1, $records);
        $this->assertSame($this->jti($token), $records[0]->jti);
        $this->assertSame(['id', 'user_id', 'jti', 'iat', 'exp'], array_keys((array)$records[0]));
        $this->assertSame(0, DB::table('token_map')->where('user_id', $this->user->id)->count());
        $this->assertTrue($this->isUsable($token));
    }

    public function testEndingTheUsersSessionsUsesTheRecords()
    {
        $first = $this->signIn();
        $second = $this->signIn();

        $this->assertSame(2, JWTUtilities::invalidateTokenByUserId($this->user->id));
        $this->assertFalse($this->isUsable($first));
        $this->assertFalse($this->isUsable($second));
        $this->assertCount(0, $this->records());
    }

    public function testSigningOutEndsOnlyThatSession()
    {
        $first = $this->signIn();
        $second = $this->signIn();

        JWTUtilities::invalidate($first);

        $this->assertFalse($this->isUsable($first));
        $this->assertTrue($this->isUsable($second));
        $this->assertSame([$this->jti($second)], $this->records()->pluck('jti')->all());
    }

    public function testSessionsListedInTokenMapAreStillEnded()
    {
        $listed = $this->signIn();
        $this->listInTokenMap($listed);
        $other = $this->signIn();
        $this->listInTokenMap($other);

        JWTUtilities::invalidate($other);
        $this->assertSame(1, DB::table('token_map')->where('user_id', $this->user->id)->count());
        $this->assertTrue($this->isUsable($listed));

        JWTUtilities::invalidateTokenByUserId($this->user->id);
        $this->assertFalse($this->isUsable($listed));
        $this->assertSame(0, DB::table('token_map')->where('user_id', $this->user->id)->count());
    }

    public function testMigrationCarriesSessionsOverWithoutTheirTokens()
    {
        $token = $this->signIn();
        $this->listInTokenMap($token);
        $refreshable = $this->issuedEarlier(7200, 3600);
        $this->listInTokenMap($refreshable);
        $over = $this->issuedEarlier($this->refreshWindow() + 7200, $this->refreshWindow() + 3600);
        $this->listInTokenMap($over);
        DB::table('token_map')->insert(
            ['user_id' => $this->user->id, 'token' => 'not-a-token', 'iat' => time(), 'exp' => time() + 60]
        );
        Schema::withoutForeignKeyConstraints(function () use ($token) {
            DB::table('token_map')->insert(
                ['user_id' => static::ORPHAN, 'token' => $token . 'x', 'iat' => time(), 'exp' => time() + 60]
            );
        });

        $this->assertSame(2, $this->migration()->moveTokenMap());

        $this->assertSame(0, DB::table('token_map')->count());
        $this->assertEqualsCanonicalizing(
            [$this->jti($token), $this->jti($refreshable)],
            $this->records()->pluck('jti')->all()
        );
        $this->assertTrue($this->isUsable($token));
        $this->assertTrue($this->isRefreshable($refreshable));

        JWTUtilities::invalidateTokenByUserId($this->user->id);
        $this->assertFalse($this->isUsable($token));
        $this->assertFalse($this->isRefreshable($refreshable));
    }

    public function testMigrationLeavesRowsWrittenMeanwhile()
    {
        $this->listInTokenMap($this->signIn());
        $this->listInTokenMap($this->issuedEarlier(7200, 3600));
        $late = $this->signIn();
        DB::table('token_record')->where('jti', $this->jti($late))->delete();
        $refreshed = $this->refreshedNow(7200);

        // An earlier version signs the user in, and refreshes a session, while the migration writes its records.
        $written = false;
        DB::listen(function ($query) use (&$written, $late, $refreshed) {
            if (!$written && preg_match('/^insert into .token_record./', $query->sql)) {
                $written = true;
                foreach ([$late, $refreshed] as $token) {
                    $claims = JWTAuth::manager()->getJWTProvider()->decode($token);
                    DB::table('token_map')->insert([
                        'user_id' => $this->user->id,
                        'token'   => $token,
                        'iat'     => $claims['iat'],
                        'exp'     => $claims['exp'],
                    ]);
                }
            }
        });

        $this->assertSame(2, $this->migration()->moveTokenMap());
        $this->assertTrue($written);
        $this->assertEqualsCanonicalizing([$late, $refreshed], DB::table('token_map')->pluck('token')->all());

        JWTUtilities::invalidateTokenByUserId($this->user->id);
        $this->assertFalse($this->isUsable($late));
        $this->assertFalse($this->isUsable($refreshed));
        $this->assertSame(0, DB::table('token_map')->count());
    }

    public function testMigrationStatementsDoNotGrowWithTheNumberOfRows()
    {
        $now = time();
        $rows = [];
        for ($i = 0; $i < 1200; $i++) {
            $token = $this->issuedEarlier(3600, -3600);
            $rows[] = ['user_id' => $this->user->id, 'token' => $token, 'iat' => $now - 3600, 'exp' => $now + 3600];
        }
        foreach (array_chunk($rows, 100) as $chunk) {
            DB::table('token_map')->insert($chunk);
        }
        $this->listInTokenMap($this->signIn());

        $statements = [];
        DB::listen(function ($query) use (&$statements) {
            if (preg_match('/^(insert into|delete from) .(token_map|token_record)./', $query->sql, $m)) {
                $statements[] = $m[1] . ' ' . $m[2];
            }
        });

        $this->assertSame(1201, $this->migration()->moveTokenMap());

        $this->assertSame(0, DB::table('token_map')->count());
        $this->assertSame(1201, $this->records()->count());
        $this->assertSame(
            ['insert into token_record' => 3, 'delete from token_map' => 2],
            array_count_values($statements)
        );
    }

    public function testSignInWorksBeforeTheMigrationHasRun()
    {
        Cache::forget('jwt:token_record_missing_logged');
        $warnings = [];
        Log::listen(function ($event) use (&$warnings) {
            if ('warning' === $event->level && str_contains($event->message, 'token_record')) {
                $warnings[] = $event->message;
            }
        });
        Schema::rename('token_record', 'token_record_pending');
        try {
            $first = $this->signIn();
            // An earlier version sharing the database lists its sessions in token_map.
            $second = $this->signIn();
            $claims = JWTAuth::manager()->getJWTProvider()->decode($second);
            DB::table('token_map')->insert(
                ['user_id' => $this->user->id, 'token' => $second, 'iat' => $claims['iat'], 'exp' => $claims['exp']]
            );
            $this->assertTrue($this->isUsable($first));

            JWTUtilities::invalidate($first);
            $this->assertFalse($this->isUsable($first));
            $this->assertSame(0, JWTUtilities::clearAllExpiredTokenMaps());

            $this->assertSame(1, JWTUtilities::invalidateTokenByUserId($this->user->id));
            $this->assertFalse($this->isUsable($second));
        } finally {
            Schema::rename('token_record_pending', 'token_record');
        }

        $this->assertCount(1, $warnings);
        $this->assertCount(0, $this->records());

        $third = $this->signIn();
        $this->assertSame([$this->jti($third)], $this->records()->pluck('jti')->all());
    }

    public function testRecordsAreKeptWhileTheSessionCanBeRefreshed()
    {
        $live = $this->signIn();
        $refreshable = $this->issuedEarlier(7200, 3600);
        $this->record($refreshable);
        $over = $this->issuedEarlier($this->refreshWindow() + 7200, $this->refreshWindow() + 3600);
        $this->record($over);

        JWTUtilities::clearAllExpiredTokenMaps();

        $this->assertEqualsCanonicalizing(
            [$this->jti($live), $this->jti($refreshable)],
            $this->records()->pluck('jti')->all()
        );
        $this->assertTrue($this->isRefreshable($refreshable));

        JWTUtilities::invalidateTokenByUserId($this->user->id);
        $this->assertFalse($this->isUsable($live));
        $this->assertFalse($this->isRefreshable($refreshable));
    }

    public function testExpiredSessionsListedInTokenMapKeepARecordWhileRefreshable()
    {
        $live = $this->signIn();
        $this->listInTokenMap($live);
        $refreshable = $this->issuedEarlier(7200, 3600);
        $this->listInTokenMap($refreshable);
        $over = $this->issuedEarlier($this->refreshWindow() + 7200, $this->refreshWindow() + 3600);
        $this->listInTokenMap($over);
        DB::table('token_map')->insert(
            ['user_id' => $this->user->id, 'token' => 'x.y.z', 'iat' => time() - 7200, 'exp' => time() - 3600]
        );

        JWTUtilities::clearAllExpiredTokenMaps();

        $this->assertSame([$live], DB::table('token_map')->where('user_id', $this->user->id)->pluck('token')->all());
        $this->assertSame([$this->jti($refreshable)], $this->records()->pluck('jti')->all());

        JWTUtilities::invalidateTokenByUserId($this->user->id);
        $this->assertFalse($this->isUsable($live));
        $this->assertFalse($this->isRefreshable($refreshable));
    }

    protected function migration(): object
    {
        return require __DIR__ . '/../database/migrations/2026_12_18_000000_create_token_record_table.php';
    }
}
