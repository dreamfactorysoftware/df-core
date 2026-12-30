<?php

use DreamFactory\Core\Enums\Verbs;
use DreamFactory\Core\Utility\LogContext;
use DreamFactory\Core\Utility\TraceId;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Log;

/** Every log line of an API call ends with the trace id the answer has in its header. */
class LogContextTest extends \DreamFactory\Core\Testing\TestCase
{
    protected string $file;

    public function setUp(): void
    {
        parent::setUp();
        TraceId::reset();
        Context::flush();
        $this->file = tempnam(sys_get_temp_dir(), 'log');
        config(['logging.channels.of_test' => ['driver' => 'single', 'path' => $this->file, 'level' => 'debug'], 'logging.default' => 'of_test']);
    }

    public function tearDown(): void
    {
        TraceId::reset();
        Context::flush();
        @unlink($this->file);
        parent::tearDown();
    }

    public function testLinesOfACallHaveTheIdOfItsAnswer(): void
    {
        $answer = $this->call(Verbs::GET, '/api/v2/system/environment', [], [], [], ['HTTP_X_DREAMFACTORY_TRACE_ID' => 'client-id-0001']);
        Log::warning('something');

        $this->assertSame('client-id-0001', $answer->headers->get(TraceId::HEADER));
        $this->assertStringContainsString('"' . LogContext::REQUEST . '":"client-id-0001"', (string)file_get_contents($this->file));
    }

    public function testAnIdThatIsNoneIsReplaced(): void
    {
        $answer = $this->call(Verbs::GET, '/api/v2/system/environment', [], [], [], ['HTTP_X_DREAMFACTORY_TRACE_ID' => 'a"}b']);
        $id = $answer->headers->get(TraceId::HEADER);

        $this->assertTrue(TraceId::isValid($id));
        $this->assertSame($id, Context::get(LogContext::REQUEST));
    }

    public function testLinesOutsideACallStayAsTheyAre(): void
    {
        Log::warning('something');

        $this->assertStringNotContainsString(LogContext::REQUEST, (string)file_get_contents($this->file));
    }
}
