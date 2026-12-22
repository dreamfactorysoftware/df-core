<?php

use DreamFactory\Core\Enums\ServiceRequestorTypes;
use DreamFactory\Core\Http\Middleware\AuthCheck;
use DreamFactory\Core\Utility\Session;
use DreamFactory\Core\Utility\TraceId;
use Illuminate\Http\Request;

/**
 * A script's call back into the platform keeps its own trace id: a trace id carried in the script token does not
 * replace it (clients and audit logs see one id per request, as before).
 */
class ScriptTokenTraceTest extends \DreamFactory\Core\Testing\TestCase
{
    protected function tearDown(): void
    {
        TraceId::reset();
        parent::tearDown();
    }

    public function testScriptTokenTraceDoesNotReplaceTheRequestTraceId()
    {
        Session::setRequestor(ServiceRequestorTypes::API);
        TraceId::reset();
        Cache::put('script-token:tracetoken', ['app_id' => 1, 'user_id' => 1, 'trace' => 'parent-trace-0001'], 60);
        $request = Request::create('/api/v2/samples_mysql/_table/products', 'GET', ['script_token' => 'tracetoken']);
        $own = TraceId::get();

        @(new AuthCheck())->handle($request, fn($req) => 'passthrough');

        $this->assertSame(ServiceRequestorTypes::SCRIPT, Session::getRequestor());
        $this->assertSame($own, TraceId::get());
        $this->assertNotSame('parent-trace-0001', TraceId::get());
        $this->assertFalse(method_exists(TraceId::class, 'adopt'));
    }
}
