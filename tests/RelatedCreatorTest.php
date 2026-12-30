<?php

use DreamFactory\Core\Models\App;
use DreamFactory\Core\Models\Role;
use DreamFactory\Core\Models\User;
use DreamFactory\Core\Utility\Session;

/**
 * A record that is made together with the one it belongs to has the same creator.
 */
class RelatedCreatorTest extends \DreamFactory\Core\Testing\TestCase
{
    private $user;

    public function setUp(): void
    {
        parent::setUp();
        $this->cleanUp();
        $this->user = User::create(['name' => 'Creator', 'email' => 'related-creator@example.com', 'is_active' => true]);
        Session::put('user.id', $this->user->id);
    }

    public function tearDown(): void
    {
        Session::forget('user.id');
        $this->cleanUp();
        parent::tearDown();
    }

    private function cleanUp()
    {
        App::where('name', 'like', 'creator_app%')->delete();
        Role::where('name', 'like', 'creator_role%')->delete();
        User::where('email', 'related-creator@example.com')->delete();
    }

    private function app(string $name): array
    {
        return ['name' => $name, 'api_key' => bin2hex(random_bytes(32)), 'is_active' => true, 'type' => 0];
    }

    public function testRecordsMadeWithAnotherHaveItsCreator()
    {
        $role = Role::create(['name' => 'creator_role', 'app_by_role_id' => [$this->app('creator_app_1')]]);
        $role->update(['app_by_role_id' => [$this->app('creator_app_2')]]);

        $this->assertEquals($this->user->id, $role->created_by_id);
        $this->assertEquals(
            ['creator_app_1' => $this->user->id, 'creator_app_2' => $this->user->id],
            App::where('role_id', $role->id)->pluck('created_by_id', 'name')->all()
        );
    }
}
