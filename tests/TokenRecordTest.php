<?php

use Carbon\Carbon;
use DreamFactory\Core\Utility\JWTUtilities;
use Tymon\JWTAuth\Blacklist;
use Tymon\JWTAuth\Claims\Factory as ClaimFactory;
use Tymon\JWTAuth\Contracts\Providers\Storage;
use Tymon\JWTAuth\Factory as PayloadFactory;
use Tymon\JWTAuth\Payload;
use Tymon\JWTAuth\Providers\JWT\Lcobucci;
use Tymon\JWTAuth\Validators\PayloadValidator;

/**
 * Sessions are recorded by token id (jti) with their issue and expiry times. Ending a session from
 * such a record must put the same entry on the blacklist as ending it with the token itself.
 */
class TokenRecordTest extends \PHPUnit\Framework\TestCase
{
    const REFRESH_TTL = 20160;

    const SIGNING_KEY = 'token-record-test-signing-key-0123456789ab';

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    protected function blacklist(): Blacklist
    {
        return (new Blacklist(new TokenRecordTestStorage()))->setRefreshTTL(static::REFRESH_TTL);
    }

    /**
     * The payload JWTAuth builds when it reads a session token.
     */
    protected function payload(array $claims, bool $refreshFlow = false): Payload
    {
        $validator = (new PayloadValidator())
            ->setRefreshTTL(static::REFRESH_TTL)
            ->setRequiredClaims(['iat', 'exp', 'sub', 'user_id', 'forever']);
        $factory = new PayloadFactory(new ClaimFactory(new \Illuminate\Http\Request()), $validator);

        return $factory->setRefreshFlow($refreshFlow)->customClaims($claims)->make(true);
    }

    protected function claims(int $iat, int $exp, string $jti = 'aBcD1234eFgH5678'): array
    {
        return [
            'sub'     => md5('user@example.com'),
            'iss'     => 'http://localhost/api/v2/user/session',
            'iat'     => $iat,
            'exp'     => $exp,
            'nbf'     => $iat,
            'jti'     => $jti,
            'user_id' => 7,
            'forever' => false,
        ];
    }

    protected function storage(Blacklist $blacklist): TokenRecordTestStorage
    {
        $property = new ReflectionProperty(Blacklist::class, 'storage');

        return $property->getValue($blacklist);
    }

    public function testRecordEndsTheSessionItWasMadeFor()
    {
        $now = time();
        $session = $this->payload($this->claims($now, $now + 3600));
        $other = $this->payload($this->claims($now, $now + 3600, 'zYxW9876vUtS5432'));
        $blacklist = $this->blacklist();

        $this->assertFalse($blacklist->has($session));
        $this->assertTrue(JWTUtilities::blacklistTokenRecord('aBcD1234eFgH5678', $now, $now + 3600, $blacklist));
        $this->assertTrue($blacklist->has($session));
        $this->assertFalse($blacklist->has($other));
    }

    public function testEntryMatchesTheOneMadeFromTheToken()
    {
        $now = time();
        Carbon::setTestNow(Carbon::createFromTimestampUTC($now));
        $fromToken = $this->blacklist();
        $fromToken->add($this->payload($this->claims($now - 60, $now + 3540)));
        $fromRecord = $this->blacklist();
        JWTUtilities::blacklistTokenRecord('aBcD1234eFgH5678', (string)($now - 60), (string)($now + 3540), $fromRecord);

        $this->assertSame($this->storage($fromToken)->items, $this->storage($fromRecord)->items);
        $this->assertSame(['aBcD1234eFgH5678'], array_keys($this->storage($fromRecord)->items));
    }

    public function testGracePeriodIsKept()
    {
        $now = time();
        $blacklist = $this->blacklist()->setGracePeriod(300);
        JWTUtilities::blacklistTokenRecord('aBcD1234eFgH5678', $now, $now + 3600, $blacklist);

        $this->assertFalse($blacklist->has($this->payload($this->claims($now, $now + 3600))));
        $this->assertNotEmpty($this->storage($blacklist)->items);
    }

    public function testExpiredSessionThatCanStillBeRefreshedIsEnded()
    {
        $now = time();
        $blacklist = $this->blacklist();

        $this->assertTrue(JWTUtilities::blacklistTokenRecord('aBcD1234eFgH5678', $now - 7200, $now - 3600, $blacklist));
        $this->assertTrue($blacklist->has($this->payload($this->claims($now - 7200, $now - 3600), true)));
    }

    public function testNothingIsAddedOnceTheRefreshPeriodIsOver()
    {
        $now = time();
        $iat = $now - static::REFRESH_TTL * 60 - 120;
        $blacklist = $this->blacklist();

        $this->assertFalse(JWTUtilities::blacklistTokenRecord('aBcD1234eFgH5678', $iat, $iat + 3600, $blacklist));
        $this->assertSame([], $this->storage($blacklist)->items);
    }

    public function testRecordWithoutJtiIsIgnored()
    {
        $now = time();
        $blacklist = $this->blacklist();

        $this->assertFalse(JWTUtilities::blacklistTokenRecord(null, $now, $now + 3600, $blacklist));
        $this->assertFalse(JWTUtilities::blacklistTokenRecord('', $now, $now + 3600, $blacklist));
        $this->assertSame([], $this->storage($blacklist)->items);
    }

    protected function migration()
    {
        return require __DIR__ . '/../database/migrations/2026_12_18_000000_create_token_record_table.php';
    }

    public function testMigrationReadsTheJtiOfStoredTokens()
    {
        $provider = new Lcobucci(static::SIGNING_KEY, 'HS256', []);
        $migration = $this->migration();
        $now = time();

        foreach (['aBcD1234eFgH5678', '~~~>>>???~~~>>>?', 'Ab3_-x'] as $jti) {
            $token = $provider->encode($this->claims($now, $now + 3600, $jti));
            $this->assertSame($jti, $migration->jtiOf($token));
        }
    }

    public function testMigrationSkipsValuesThatAreNotTokens()
    {
        $migration = $this->migration();
        $encode = function (array $claims) {
            return rtrim(strtr(base64_encode(json_encode($claims)), '+/', '-_'), '=');
        };

        $this->assertNull($migration->jtiOf(null));
        $this->assertNull($migration->jtiOf(''));
        $this->assertNull($migration->jtiOf('not-a-token'));
        $this->assertNull($migration->jtiOf('a.b'));
        $this->assertNull($migration->jtiOf('a.%%%.c'));
        $this->assertNull($migration->jtiOf('h.' . $encode(['user_id' => 1]) . '.s'));
        $this->assertNull($migration->jtiOf('h.' . $encode(['jti' => 12345]) . '.s'));
        $this->assertNull($migration->jtiOf('h.' . $encode(['jti' => str_repeat('x', 65)]) . '.s'));
        $this->assertSame('ok', $migration->jtiOf('h.' . $encode(['jti' => 'ok']) . '.s'));
    }
}

class TokenRecordTestStorage implements Storage
{
    public array $items = [];

    public function add($key, $value, $minutes)
    {
        $this->items[$key] = [$value, $minutes];
    }

    public function forever($key, $value)
    {
        $this->items[$key] = [$value, null];
    }

    public function get($key)
    {
        return isset($this->items[$key]) ? $this->items[$key][0] : null;
    }

    public function destroy($key)
    {
        unset($this->items[$key]);

        return true;
    }

    public function flush()
    {
        $this->items = [];
    }
}
