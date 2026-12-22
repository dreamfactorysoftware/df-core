<?php

namespace DreamFactory\Core\Tests\Statistics;

require_once __DIR__ . '/StatsTestCase.php';

use DreamFactory\Core\Statistics\Classifier;
use DreamFactory\Core\Statistics\Recorder;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class ClassifierTest extends StatsTestCase
{
    /** One case per row of the channel table. */
    public function testChannelTable()
    {
        $c = fn($action, $svc = null, $path = 'x', $routed = true, $method = 'GET', $name = null) =>
            Classifier::classify($method, $action, $name, $routed, $svc, $path);

        $rest = 'DreamFactory\\Core\\Http\\Controllers\\RestController';
        $this->assertSame(['api', 'db'], $c($rest, 'db', 'api/v2/db/_table/t'));
        $this->assertSame([null, ''], $c($rest, null, 'api/v2'), 'service listing');
        $this->assertSame(['ai_gw', ''], $c('DreamFactory\\Core\\AI\\Http\\Controllers\\OpenAiCompatController'));
        $this->assertSame(['agent', ''], $c('DreamFactory\\Core\\Agents\\Http\\Controllers\\AgentSelfServiceController'));
        $this->assertSame(['agent', ''], $c('DreamFactory\\Core\\Agents\\Http\\Controllers\\SomethingNew'));
        $this->assertSame(['mcp', 'tools'], $c('DreamFactory\\Core\\McpServer\\Http\\Controllers\\McpStreamController', 'tools'));
        $this->assertSame([null, ''], $c('DreamFactory\\Core\\McpServer\\Http\\Controllers\\McpOAuthController', 'tools'));
        $this->assertSame(['graphql', ''], $c('DreamFactory\\Core\\GraphQL\\Http\\Controllers\\GraphQLController'));
        $this->assertSame(['storage', 'files'], $c('DreamFactory\\Core\\File\\Http\\Controllers\\StorageController', 'files'));
        $this->assertSame([null, ''], $c('DreamFactory\\Core\\Http\\Controllers\\StatusController', null, 'status'));
        foreach (['status', 'up', '/', 'setup', 'setup_db', 'metrics', '_internal/ai/usage', '_internal/stats/tick',
                     'aauth/token', '.well-known/aauth-agent.json'] as $p) {
            $this->assertSame([null, ''], $c('App\\Http\\Controllers\\Whatever', null, $p), $p);
        }
        $this->assertSame([null, ''], $c(null, null, 'storage/x.txt', true, 'GET', 'storage.local'));
        $this->assertSame([null, ''], $c($rest, 'db', 'api/v2/db', true, 'OPTIONS'), 'OPTIONS');
        $this->assertSame(['other', ''], $c('App\\Http\\Controllers\\Whatever', null, 'some/page'));
        // no route: global middleware or not found
        $this->assertSame(['mcp', 'tools'], $c(null, null, 'mcp/tools', false));
        $this->assertSame([null, ''], $c(null, null, 'mcp/tools/token', false));
        $this->assertSame([null, ''], $c(null, null, 'mcp/tools/.well-known/oauth-protected-resource', false));
        $this->assertSame([null, ''], $c(null, null, '.well-known/oauth-authorization-server/mcp/tools', false));
        $this->assertSame(['other', ''], $c(null, null, 'mcp/tools/unknown', false));
        $this->assertSame(['other', ''], $c(null, null, 'nothing/here', false));
        $this->assertSame([null, ''], $c(null, null, 'status', false));
    }

    public function testBootExitsOnlyForExactCanonicalPaths()
    {
        $b = fn($uri, $script = '/index.php', $m = 'GET') => Classifier::bootExcluded($m, $uri, $script);
        foreach (['/', '/status', '/up', '/setup', '/setup_db', '/_internal/stats/tick', '/aauth/x',
                     '/index.php/status', '/index.php', '/status?x=1'] as $u) {
            $this->assertTrue($b($u), $u);
        }
        $this->assertTrue($b('/df/public/status', '/df/public/index.php'), 'subdirectory install');
        $this->assertTrue($b('/anything', '/index.php', 'OPTIONS'));
        foreach (['/api/v2/db/_table/t', '/index.php/api/v2/db', '//status', '/status/', '/%73tatus', '/statusx',
                     '/mcp/tools', '/_internalx', '/df/public/api/v2/db'] as $u) {
            $this->assertFalse($b($u), $u);
        }
        $this->assertFalse($b('/df/public/api/v2/db', '/df/public/index.php'));
    }

    private function classifyUri(string $uri, array $server = [], string $method = 'GET'): ?string
    {
        $server += ['SCRIPT_NAME' => '/index.php', 'SCRIPT_FILENAME' => '/opt/dreamfactory/public/index.php',
            'PHP_SELF' => '/index.php'];
        $req = Request::create($uri, $method, [], [], [], $server);
        try {
            $route = app('router')->getRoutes()->match($req);
            $req->setRouteResolver(fn() => $route);
        } catch (\Throwable $e) {
            // not found: no route
        }
        $cap = Recorder::capture($req, new Response('ok', 200));

        return $cap['channel'] === null ? null : $cap['channel'] . ':' . $cap['path_svc'];
    }

    public function testUrlFormsOfTheSameApiCallAllClassifyAsApi()
    {
        $this->assertSame('api:db', $this->classifyUri('/api/v2/db/_table/t'));
        $this->assertSame('api:db', $this->classifyUri('/index.php/api/v2/db/_table/t'));
        $this->assertSame('api:db', $this->classifyUri('/%61pi/v2/db/_table/t'));
        $this->assertSame('api:db', $this->classifyUri('/api/db/_table/t'), 'unversioned route');
        $this->assertSame('api:db', $this->classifyUri('/df/public/api/v2/db/_table/t', [
            'SCRIPT_NAME' => '/df/public/index.php', 'SCRIPT_FILENAME' => '/srv/df/public/index.php',
            'PHP_SELF' => '/df/public/index.php',
        ]), 'subdirectory install');
        $double = $this->classifyUri('//api/v2/db/_table/t');
        // a doubled slash is recorded, never excluded; the channel follows whatever route Laravel actually ran
        // (here the public file route, which is recorded as "other" unless a file service resolves)
        $this->assertNotNull($double);
        $this->assertMatchesRegularExpression('/^(api:db|storage:.*|other:)$/', $double);
    }

    public function testExcludedRoutesAreNotRecorded()
    {
        $this->assertNull($this->classifyUri('/status'));
        $this->assertNull($this->classifyUri('/index.php/status'));
        $this->assertNull($this->classifyUri('/api/v2'));
        $this->assertNull($this->classifyUri('/api/v2/db/_table/t', [], 'OPTIONS'));
        $this->assertMatchesRegularExpression('/^(storage:no|other:)$/', $this->classifyUri('/no/such/page/here/at/all'));
    }
}
