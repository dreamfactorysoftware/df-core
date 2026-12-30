<?php

use DreamFactory\Core\Enums\ServiceRequestorTypes;
use DreamFactory\Core\Http\Middleware\TraceResponse;
use DreamFactory\Core\Models\User;
use DreamFactory\Core\Statistics\InternalHop;
use DreamFactory\Core\Utility\ServiceRequest;
use DreamFactory\Core\Utility\Session;
use DreamFactory\Core\Utility\TestMark;
use DreamFactory\Core\Utility\TraceId;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/** Tests made in the admin interface are recognised by a mark the server issues. */
class TestMarkTest extends \DreamFactory\Core\Testing\TestCase
{
    private int $admin;
    private string $mark;

    public function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:' . base64_encode(str_repeat('k', 32))]);
        $this->cleanUp();
        $this->admin = $this->person('one', true);
        $this->mark = TestMark::make($this->admin);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        $this->cleanUp();
        Session::flush();
        TraceId::reset();
        // database services close their connection when they go, which needs the application
        $this->app->forgetInstance('df.service');
        \ServiceManager::clearResolvedInstance('df.service');
        gc_collect_cycles();
        parent::tearDown();
    }

    private function cleanUp(): void
    {
        foreach (User::where('email', 'like', 'test-mark-%')->pluck('id') as $id) {
            Cache::forget('user:' . $id);
        }
        DB::table('user')->where('email', 'like', 'test-mark-%')->delete();
    }

    private function person(string $name, bool $admin): int
    {
        return (int)DB::table('user')->insertGetId([
            'name' => $name, 'email' => "test-mark-$name@example.com", 'is_active' => true, 'is_sys_admin' => $admin,
            'created_date' => now(), 'last_modified_date' => now(),
        ]);
    }

    private function request(array $headers = []): Request
    {
        TraceId::reset();
        $request = Request::create('/api/v2/db/_table/x');
        foreach ($headers as $name => $value) {
            $request->headers->set($name, $value);
            $request->server->set('HTTP_' . strtoupper(str_replace('-', '_', $name)), $value);
        }
        $this->app->instance('request', $request);
        \Illuminate\Support\Facades\Request::clearResolvedInstance('request');

        return $request;
    }

    private function isTest(array $headers): bool
    {
        return TestMark::isTest($this->request($headers));
    }

    public function testAMarkIsShortAndSaysWhoseItIs()
    {
        $this->assertMatchesRegularExpression('/^[0-9a-z]+\.[0-9a-z]{6}\.[A-Za-z0-9_-]{12}$/D', $this->mark);
        $this->assertLessThanOrEqual(28, strlen(TestMark::make(2147483647)));
        $this->assertSame((string)$this->admin, base_convert(explode('.', $this->mark)[0], 36, 10));
        $this->assertNull(TestMark::make(0));
    }

    public function testOnlyAValidMarkIsATest()
    {
        $this->assertTrue($this->isTest([TestMark::HEADER => $this->mark]));
        $this->assertTrue($this->isTest([TestMark::HEADER => " $this->mark "]));
        $this->assertFalse($this->isTest([]));
        [$user, $end, $signature] = explode('.', $this->mark);
        $other = $this->person('two', true);
        foreach ([
            '1', 'true', 'ask', 'x', '..', str_repeat('a', 5000), "$user.$end", "$user.$end." . str_repeat('A', 12),
            "$user.zzzzzz.$signature", base_convert((string)$other, 10, 36) . ".$end.$signature", strtoupper($this->mark), $this->mark . 'A',
            "0$this->mark",
        ] as $made) {
            $this->assertFalse($this->isTest([TestMark::HEADER => $made]), $made);
        }
    }

    public function testAMarkEnds()
    {
        Carbon::setTestNow(now()->addSeconds(TestMark::LIFETIME - 1));
        $this->assertTrue($this->isTest([TestMark::HEADER => $this->mark]));
        Carbon::setTestNow(now()->addSeconds(1));
        $this->assertFalse($this->isTest([TestMark::HEADER => $this->mark]));
        $this->assertFalse($this->isTest([TraceId::HEADER => "console-$this->mark-abcdefgh1234"]));
        $this->assertTrue($this->isTest([TestMark::HEADER => TestMark::make($this->admin)]));
    }

    public function testAMarkBelongsToTheApplicationKey()
    {
        config(['app.key' => 'base64:' . base64_encode(random_bytes(32))]);
        $this->assertFalse($this->isTest([TestMark::HEADER => $this->mark]));
        config(['app.key' => '']);
        $this->assertNull(TestMark::make($this->admin));
        $this->assertFalse($this->isTest([TestMark::HEADER => $this->mark]));
    }

    public function testAMarkOfTheServerItself()
    {
        $mark = TestMark::makeForServer();
        $this->assertStringStartsWith('0.', $mark);
        $request = $this->request([TestMark::HEADER => $mark]);
        $this->assertTrue(TestMark::isTest($request));
        $this->assertSame($mark, TestMark::ofServer($request));
        $this->assertSame('1', $request->headers->get(TestMark::HEADER));
        $this->assertFalse($request->headers->has(TraceId::HEADER), 'a call without a trace id stays one');
        $this->assertStringStartsWith(TestMark::TRACE, TraceId::get());

        $person = $this->request([TestMark::HEADER => $this->mark]);
        $this->assertNull(TestMark::ofServer($person));
        $this->assertNull(TestMark::ofServer($this->request()));

        [, $end, $signature] = explode('.', $this->mark);
        $this->assertFalse($this->isTest([TestMark::HEADER => "0.$end.$signature"]));
        $this->assertFalse($this->isTest([TestMark::HEADER => '0' . $mark]));
        Carbon::setTestNow(now()->addSeconds(TestMark::SERVER_LIFETIME - 1));
        $this->assertTrue($this->isTest([TestMark::HEADER => $mark]));
        Carbon::setTestNow(now()->addSeconds(1));
        $this->assertFalse($this->isTest([TestMark::HEADER => $mark]));
        config(['app.key' => '']);
        $this->assertNull(TestMark::makeForServer());
    }

    public function testAMarkEndsWithTheRightsOfThePerson()
    {
        $this->assertTrue($this->isTest([TestMark::HEADER => $this->mark]));
        $this->change(['is_sys_admin' => false]);
        $this->assertFalse($this->isTest([TestMark::HEADER => $this->mark]));
        $this->change(['is_sys_admin' => true]);
        $this->assertTrue($this->isTest([TestMark::HEADER => $this->mark]));
        $this->change(['is_active' => false]);
        $this->assertFalse($this->isTest([TestMark::HEADER => $this->mark]));
        $this->change(['is_active' => true]);
        User::find($this->admin)->delete();
        $this->assertFalse($this->isTest([TestMark::HEADER => $this->mark]));
        $this->assertFalse($this->isTest([TestMark::HEADER => TestMark::make($this->person('three', false))]));
    }

    private function change(array $to): void
    {
        $user = User::find($this->admin);
        foreach ($to as $name => $value) {
            $user->{$name} = $value;
        }
        $user->save();
    }

    public function testTheTraceIdIsKeptWithoutTheMark()
    {
        $request = $this->request([TraceId::HEADER => "console-$this->mark-abcdefgh1234"]);
        $this->assertSame('console-abcdefgh1234', TraceId::get());
        $this->assertTrue(TestMark::isTest());
        $this->assertSame('console-abcdefgh1234', $request->headers->get(TraceId::HEADER));
        $this->assertSame("console-$this->mark-abcdefgh1234", TraceId::forward());

        // the next hop
        $this->request([TraceId::HEADER => TraceId::forward()]);
        $this->assertSame('console-abcdefgh1234', TraceId::get());
        $this->assertTrue(TestMark::isTest());

        // the signature may hold the character between the parts
        $marks = [];
        for ($i = 0; $i < 200; $i++) {
            $marks[] = TestMark::make($this->admin + $i);
        }
        $this->assertNotEmpty(array_filter($marks, fn ($mark) => str_contains($mark, '-')));
        Carbon::setTestNow(now()->addMinutes(10));
        for ($i = 0; $i < 100; $i++) {
            Carbon::setTestNow(now()->addSecond());
            $mark = TestMark::make($this->admin);
            $this->request([TraceId::HEADER => "console-$mark-a-b_c.d--0123456789"]);
            $this->assertSame('console-a-b_c.d--0123456789', TraceId::get());
        }
    }

    public function testTheMarkInTheHeaderCountsForTheTraceId()
    {
        $id = 'console-preview-0123456789abcdef0123';
        $this->request([TraceId::HEADER => $id, TestMark::HEADER => $this->mark]);
        $this->assertSame($id, TraceId::get());
        $forward = TraceId::forward();
        $this->assertLessThanOrEqual(64, strlen($forward));
        $this->request([TraceId::HEADER => $forward]);
        $this->assertSame([$id, true], [TraceId::get(), TestMark::isTest()]);

        // longest: request logs keep 36 characters
        $this->request([TraceId::HEADER => 'console-' . str_repeat('x', 56), TestMark::HEADER => $this->mark]);
        $this->assertSame('console-' . str_repeat('x', 28), TraceId::get());

        // no trace id of a test
        $this->request([TraceId::HEADER => 'agent-run-0001', TestMark::HEADER => $this->mark]);
        $this->assertSame(['agent-run-0001', 'agent-run-0001', true], [TraceId::get(), TraceId::forward(), TestMark::isTest()]);
    }

    public function testATestWithoutATraceIdGetsOne()
    {
        $request = $this->request([TestMark::HEADER => $this->mark]);
        $id = TraceId::get();
        $this->assertMatchesRegularExpression('/^console-[0-9a-f]{28}$/D', $id);
        $this->assertFalse($request->headers->has(TraceId::HEADER));
        $this->request([TraceId::HEADER => TraceId::forward()]);
        $this->assertSame([$id, true], [TraceId::get(), TestMark::isTest()]);

        $this->request([TestMark::HEADER => '1']);
        $this->assertFalse(TestMark::isTestTrace(TraceId::get()));
    }

    public function testAMarkInAnotherPlaceOfTheTraceIdIsTakenOutToo()
    {
        $signature = explode('.', $this->mark)[2];
        foreach (["console-$this->mark", "console-$this->mark-", "console-preview-$this->mark-abcd", "console-$this->mark-$this->mark"] as $trace) {
            $this->request([TestMark::HEADER => $this->mark, TraceId::HEADER => $trace]);
            $this->assertMatchesRegularExpression('/^console-(preview-abcd|[0-9a-f]{28})$/D', TraceId::get());
            $this->assertStringNotContainsString($signature, TraceId::get());
        }
    }

    public function testATraceIdWithoutAMarkIsReplaced()
    {
        foreach (['console-0123456789ab', 'Console-0123456789ab', 'console-', 'console-1.zzzzzz.AAAAAAAAAAAA-0123456789ab', 'console-' . str_repeat('x', 90)] as $id) {
            $request = $this->request([TraceId::HEADER => $id]);
            $this->assertFalse(TestMark::isTest());
            $kept = TraceId::get();
            $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $kept);
            $this->assertSame([$kept, $kept], [TraceId::forward(), $request->headers->get(TraceId::HEADER)]);
            $this->request([TraceId::HEADER => $id]);
            $this->assertSame($kept, TraceId::get());
        }
        $this->request([TraceId::HEADER => 'my-console-0001']);
        $this->assertSame('my-console-0001', TraceId::get());
    }

    public function testNobodyBehindTheMiddlewareSeesTheMark()
    {
        $_SERVER['HTTP_X_DREAMFACTORY_CONSOLE'] = $this->mark;
        $_SERVER['HTTP_X_DREAMFACTORY_TRACE_ID'] = "console-$this->mark-abcdefgh1234";
        try {
            $request = $this->request([TestMark::HEADER => $this->mark, TraceId::HEADER => $_SERVER['HTTP_X_DREAMFACTORY_TRACE_ID']]);
            $response = (new TraceResponse())->handle($request, function (Request $request) {
                $seen = json_encode([$request->headers->all(), $request->server->all(), $_SERVER, (new ServiceRequest())->getHeaders()]);
                $this->assertStringNotContainsString(explode('.', $this->mark)[2], $seen);
                $this->assertSame('1', $request->headers->get(TestMark::HEADER));

                return response('ok');
            });
            $this->assertSame('console-abcdefgh1234', $response->headers->get(TraceId::HEADER));
            $this->assertStringNotContainsString(explode('.', $this->mark)[2], (string)$response);

            $request = $this->request([TestMark::HEADER => '1']);
            (new TraceResponse())->handle($request, function (Request $request) {
                $this->assertFalse($request->headers->has(TestMark::HEADER));

                return response('ok');
            });
        } finally {
            unset($_SERVER['HTTP_X_DREAMFACTORY_CONSOLE'], $_SERVER['HTTP_X_DREAMFACTORY_TRACE_ID']);
        }
    }

    /** The answer to a request of a signed-in person, or of nobody. */
    private function answer(?array $person, array $headers = [TestMark::HEADER => 'ask'], int $status = 200, ?callable $more = null)
    {
        Session::flush();
        Session::setRequestor(ServiceRequestorTypes::API);

        return (new TraceResponse())->handle($this->request($headers), function () use ($person, $status, $more) {
            if ($person) {
                Session::setUserInfo($person);
                Session::setSessionToken('token');
            }
            $more && $more();

            return response('ok', $status);
        });
    }

    public function testAnAdministratorGetsAMarkByAsking()
    {
        $admin = ['id' => $this->admin, 'email' => 'test-mark-one@example.com', 'is_sys_admin' => true];
        $response = $this->answer($admin);
        $this->assertTrue(TestMark::isValid($response->headers->get(TestMark::HEADER)));
        $this->assertSame('43200', $response->headers->get(TestMark::EXPIRES_HEADER));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertFalse(TestMark::isTest());

        $none = fn ($response) => $this->assertFalse($response->headers->has(TestMark::HEADER) || $response->headers->has(TestMark::EXPIRES_HEADER));
        $none($this->answer($admin, []));
        $none($this->answer($admin, [TestMark::HEADER => '1']));
        $none($this->answer($admin, [TestMark::HEADER => $this->mark]));
        $none($this->answer($admin, status: 401));
        $none($this->answer($admin, [TestMark::HEADER => 'ask', TraceId::HEADER => 'agent-run-0001']));
        $none($this->answer($admin, more: fn () => Session::setRequestor(ServiceRequestorTypes::SCRIPT)));
        $none($this->answer($admin, more: fn () => Session::setSessionToken(null)));
        $none($this->answer(['is_sys_admin' => false] + $admin));
        $none($this->answer(null));
    }

    public function testAnInternalCallOfATestIsStillKnownAsInternal()
    {
        $this->request([TraceId::HEADER => "console-$this->mark-abcdefgh1234"]);
        $hop = InternalHop::mint(TraceId::get(), 'mcp', 3, time() + 60);
        $next = $this->request([TraceId::HEADER => "console-$this->mark-abcdefgh1234", InternalHop::HEADER => $hop]);
        $this->assertSame(['mcp', 3], InternalHop::verify($next));
    }
}
