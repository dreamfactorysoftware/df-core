<?php

use DreamFactory\Core\Components\KeyOverlap;
use DreamFactory\Core\Models\App;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A replaced API key goes on working for the hours given with the change, and leads to the same app as the new one.
 * The way over the API is covered in df-system (OldKeyTest).
 */
class KeyOverlapTest extends \DreamFactory\Core\Testing\TestCase
{
    protected string $old;

    protected string $new;

    public function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        DB::table(KeyOverlap::TABLE)->delete();
        App::where('name', 'like', 'kot_%')->delete();
        $this->old = bin2hex(random_bytes(32));
        $this->new = bin2hex(random_bytes(32));
    }

    public function tearDown(): void
    {
        Carbon::setTestNow();
        App::where('name', 'like', 'kot_%')->delete();
        DB::table(KeyOverlap::TABLE)->delete();
        // database services close their connection when they go, which needs the application
        $this->app->forgetInstance('df.service');
        \ServiceManager::clearResolvedInstance('df.service');
        gc_collect_cycles();
        parent::tearDown();
    }

    protected function replaced(int $hours): App
    {
        $app = App::create(['name' => 'kot_app', 'api_key' => $this->old, 'is_active' => true, 'type' => 0]);
        $this->assertSame($app->id, App::getAppIdByApiKey($this->old));
        $app->oldKeyHours = $hours;
        $app->api_key = $this->new;
        $app->save();

        return $app;
    }

    public function testWithoutHoursNothingIsKept()
    {
        $app = $this->replaced(0);

        $this->assertNull(App::resolveApiKey($this->old));
        $this->assertSame(['app_id' => $app->id, 'old_key_id' => null], App::resolveApiKey($this->new));
        $this->assertSame(0, DB::table(KeyOverlap::TABLE)->count());
        $this->assertNull(App::getCachedInfo($app->id, 'old_key_until'));
    }

    public function testBothKeysLeadToTheApp()
    {
        $app = $this->replaced(1);
        $id = (int)DB::table(KeyOverlap::TABLE)->value('id');

        $this->assertSame(['app_id' => $app->id, 'old_key_id' => $id], App::resolveApiKey($this->old));
        $this->assertSame(['app_id' => $app->id, 'old_key_id' => null], App::resolveApiKey($this->new));
        $this->assertTrue(KeyOverlap::isRunning(App::getCachedInfo($app->id, 'old_key_until')));

        // the same without the cache
        Cache::flush();
        $this->assertSame($id, App::resolveApiKey($this->old)['old_key_id']);
        Carbon::setTestNow(now()->addMinutes(61));
        $this->assertNull(App::resolveApiKey($this->old));
        $this->assertFalse(KeyOverlap::isRunning(App::getCachedInfo($app->id, 'old_key_until')));
    }

    public function testAnUnknownKeyNeedsOneQuery()
    {
        $this->replaced(24);
        $unknown = str_repeat('ab', 32);
        App::resolveApiKey($unknown);
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->assertNull(App::resolveApiKey($unknown));
        $this->assertCount(1, DB::getQueryLog());
        DB::disableQueryLog();
    }

    public function testTheHoursAreForOneChangeOnly()
    {
        $app = $this->replaced(1);
        $app->api_key = bin2hex(random_bytes(32));
        $app->save();

        $this->assertNull(App::resolveApiKey($this->old));
        $this->assertNull(App::resolveApiKey($this->new));
    }

    /** A look-up that began before the end and finishes after it must not bring the key back. */
    public function testALateLookUpDoesNotBringAKeyBack()
    {
        $app = $this->replaced(24);
        $entry = Cache::get('oldkey2appid:' . hash('sha256', $this->old));
        KeyOverlap::endIn($app, 0);

        $this->assertFalse(Cache::add('oldkey2appid:' . hash('sha256', $this->old), $entry, 60));
        $this->assertFalse(Cache::add('apikey2appid:' . $this->old, $app->id, 60));
        $this->assertNull(App::resolveApiKey($this->old));
    }

    public function testAChangeThatIsRolledBackKeepsTheKey()
    {
        $app = App::create(['name' => 'kot_app', 'api_key' => $this->old, 'is_active' => true, 'type' => 0]);
        DB::beginTransaction();
        $app->oldKeyHours = 24;
        $app->api_key = $this->new;
        $app->save();
        DB::rollBack();
        Cache::flush();

        $this->assertSame(['app_id' => $app->id, 'old_key_id' => null], App::resolveApiKey($this->old));
        $this->assertNull(App::resolveApiKey($this->new));
    }

    /** Another node, with a cache of its own, has seen neither key and has just looked for one that nobody has. */
    public function testTheOldKeyWorksOnANodeWithACacheOfItsOwn()
    {
        $app = App::create(['name' => 'kot_app', 'api_key' => $this->old, 'is_active' => true, 'type' => 0]);
        Cache::flush();
        $this->assertNull(App::resolveApiKey(str_repeat('ab', 32)));
        $elsewhere = Cache::getFacadeRoot();
        Cache::swap(new \Illuminate\Cache\Repository(new \Illuminate\Cache\ArrayStore()));
        try {
            $app->oldKeyHours = 1;
            $app->api_key = $this->new;
            $app->save();
        } finally {
            Cache::swap($elsewhere);
        }

        $this->assertNotNull(App::resolveApiKey($this->old)['old_key_id']);
        $this->assertSame(['app_id' => $app->id, 'old_key_id' => null], App::resolveApiKey($this->new));
    }

    public function testAnOldKeyCanBecomeTheKeyOfAnotherApp()
    {
        $this->replaced(24);
        $other = App::create(['name' => 'kot_other', 'api_key' => bin2hex(random_bytes(32)), 'is_active' => true, 'type' => 0]);
        $other->api_key = $this->old;
        $other->save();

        $this->assertSame(['app_id' => $other->id, 'old_key_id' => null], App::resolveApiKey($this->old));
        Cache::flush();
        $this->assertSame(['app_id' => $other->id, 'old_key_id' => null], App::resolveApiKey($this->old));
    }

    public function testAKeyIsFoundInOneQuery()
    {
        $this->replaced(24);
        foreach ([$this->old, $this->new] as $key) {
            Cache::flush();
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->assertNotNull(App::resolveApiKey($key));
            $this->assertCount(1, DB::getQueryLog());
            DB::disableQueryLog();
        }
    }

    /** Before the migration has run. */
    public function testWithoutTheTableKeysWorkAsBefore()
    {
        $app = App::create(['name' => 'kot_app', 'api_key' => $this->old, 'is_active' => true, 'type' => 0]);
        Schema::rename(KeyOverlap::TABLE, 'kot_away');
        try {
            Cache::flush();
            $this->assertSame(['app_id' => $app->id, 'old_key_id' => null], App::resolveApiKey($this->old));
            $this->assertNull(App::resolveApiKey($this->new));
            $app->api_key = $this->new;
            $app->save();
            $this->assertNull(App::resolveApiKey($this->old));
            $this->assertSame($app->id, App::getAppIdByApiKey($this->new));
            $app->delete();
        } finally {
            Schema::rename('kot_away', KeyOverlap::TABLE);
        }
    }
}
