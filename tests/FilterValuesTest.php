<?php

use DreamFactory\Core\Enums\DbComparisonOperators;
use DreamFactory\Core\Enums\Verbs;
use DreamFactory\Core\Enums\VerbsMask;
use DreamFactory\Core\Exceptions\ForbiddenException;
use DreamFactory\Core\Models\BaseSystemLookup;
use DreamFactory\Core\Utility\FilterValues;
use DreamFactory\Core\Utility\Session;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Record filters of a role with a value of whoever calls: a caller without the value gets 403 and a sentence that says
 * what is needed. Filters without such a value are applied as they are.
 */
class FilterValuesTest extends \DreamFactory\Core\Testing\TestCase
{
    const NAME = 'fvt_region';
    const GUID = '{6F9619FF-8B86-D011-B42D-00CF4FC964FF}';

    protected $lookup;

    public function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:' . base64_encode(str_repeat('k', 32))]);
        BaseSystemLookup::where('name', 'like', 'fvt%')->delete();
        Session::flush();
        Session::put('app.id', 5);
    }

    public function tearDown(): void
    {
        BaseSystemLookup::where('name', 'like', 'fvt%')->delete();
        Session::flush();
        // services close their connection when they go, which needs the application
        $this->app->forgetInstance('df.service');
        \ServiceManager::clearResolvedInstance('df.service');
        gc_collect_cycles();
        parent::tearDown();
    }

    protected function role(array ...$filters): void
    {
        Session::put('role.id', 3);
        Session::put('role.services', [[
            'service'        => 'shop',
            'component'      => '_table/orders/*',
            'verb_mask'      => VerbsMask::toNumeric(Verbs::GET) | VerbsMask::toNumeric(Verbs::DELETE),
            'requestor_mask' => 3,
            'filters'        => $filters,
            'filter_op'      => 'OR',
        ]]);
    }

    protected function filter(string $operator, $value): array
    {
        return ['name' => 'owner', 'operator' => $operator, 'value' => $value];
    }

    protected function person(array $more = []): void
    {
        foreach ($more + ['id' => 7, 'email' => 'a@example.com', 'name' => 'Alex', 'is_sys_admin' => false] as $name => $value) {
            Session::put("user.$name", $value);
        }
    }

    protected function refusal(string $verb = Verbs::GET): ?string
    {
        try {
            $this->assertNotEmpty(Session::getServiceFilters($verb, 'shop', '_table/orders'));

            return null;
        } catch (ForbiddenException $e) {
            $this->assertSame(403, $e->getStatusCode());

            return $e->getMessage();
        }
    }

    public static function operators(): array
    {
        $with = [];
        foreach (DbComparisonOperators::getServerSideFilterOperators() as $operator) {
            if (!DbComparisonOperators::requiresNoValue($operator)) {
                $with[$operator] = [$operator];
                $with[strtolower($operator) . ' '] = [strtolower($operator)];
            }
        }

        return $with;
    }

    #[DataProvider('operators')]
    public function testAFilterNeedsItsValue(string $operator): void
    {
        $value = str_contains(strtoupper($operator), 'IN') ? '(1,{user.id})' : '{user.id}';
        $this->role($this->filter($operator, $value));

        $this->assertStringEndsWith(FilterValues::NEEDS_PERSON, (string)$this->refusal());
        $this->assertStringEndsWith(FilterValues::NEEDS_PERSON, (string)$this->refusal(Verbs::DELETE));

        $this->person();
        $this->assertNull($this->refusal());
    }

    public function testOperatorsWithoutAValueNeedNone(): void
    {
        $this->role($this->filter('is null', '{user.id}'), $this->filter('IS NOT NULL', '{user.id}'));

        $this->assertNull($this->refusal());
    }

    public function testAPersonWithoutTheValueIsToldSo(): void
    {
        $this->role($this->filter('=', '{user.ldap_username}'));
        $this->person(['ldap_username' => null]);
        $message = $this->refusal();

        $this->assertStringEndsWith(FilterValues::NO_VALUE, (string)$message);
        $this->assertStringStartsWith('Access to shop/_table/orders ', (string)$message);
        $this->assertStringNotContainsString('ldap_username', (string)$message);

        $this->person(['ldap_username' => '  ']);
        $this->assertStringEndsWith(FilterValues::NO_VALUE, (string)$this->refusal());

        $this->person(['ldap_username' => '0']);
        $this->assertNull($this->refusal());
    }

    public function testEachConditionNeedsItsValue(): void
    {
        $this->role($this->filter('=', 'north'), $this->filter('=', '{app.id}'), $this->filter('=', '{strtolower(user.email)}'));
        $this->assertStringEndsWith(FilterValues::NEEDS_PERSON, (string)$this->refusal());

        $this->person();
        $this->assertNull($this->refusal());
    }

    public function testLookupKeys(): void
    {
        $this->role($this->filter('=', '{' . self::NAME . '}'));
        // of the server, an app or a role: signing in does not help
        $this->assertStringEndsWith(FilterValues::NO_VALUE, (string)$this->refusal());

        // a person has one
        \DB::table('user')->where('email', 'fvt@example.com')->delete();
        $user = \DB::table('user')->insertGetId(['name' => 'fvt', 'email' => 'fvt@example.com']);
        $lookup = new BaseSystemLookup(['user_id' => $user, 'name' => self::NAME, 'value' => 'north']);
        $lookup->save();
        $this->assertStringEndsWith(FilterValues::NEEDS_PERSON, (string)$this->refusal());
        $this->person();
        $this->assertStringEndsWith(FilterValues::NO_VALUE, (string)$this->refusal());

        Session::put('lookup', [self::NAME => '']);
        $this->assertStringEndsWith(FilterValues::NO_VALUE, (string)$this->refusal());
        Session::put('lookup', [self::NAME => 'north']);
        $this->assertNull($this->refusal());

        // private lookup keys are not available to filters
        Session::put('lookup', []);
        Session::put('lookup_secret', [self::NAME => 'north']);
        $this->assertNotNull($this->refusal());
        \DB::table('user')->where('id', $user)->delete();
    }

    public static function namesWithAHyphen(): array
    {
        return [
            ['{user.e-mail}', 'user.e-mail'],
            ['{user.lookup-x}', 'user.lookup-x'],
            ['{strtolower(trim(user.e-mail))}', 'user.e-mail'],
            ['{fvt-my-key}', 'fvt-my-key'],
            ['{strtolower(fvt-my-key)}', 'fvt-my-key'],
        ];
    }

    #[DataProvider('namesWithAHyphen')]
    public function testNamesWithAHyphenAreNotAvailable(string $value, string $name): void
    {
        (new BaseSystemLookup(['name' => 'fvt-my-key', 'value' => 'north']))->save();
        Session::put('lookup', ['fvt-my-key' => 'north']);
        $filter = $this->filter('=', $value);
        $this->role($filter);

        $this->assertSame([$name], FilterValues::missing([$filter]));
        $this->assertStringEndsWith(FilterValues::NO_VALUE, (string)$this->refusal());
        $this->person();
        $this->assertStringEndsWith(FilterValues::NO_VALUE, (string)$this->refusal());
    }

    public function testFalseIsAValue(): void
    {
        $this->role($this->filter('=', '{user.is_sys_admin}'));
        $this->assertStringEndsWith(FilterValues::NEEDS_PERSON, (string)$this->refusal());

        $this->person();
        $this->assertNull($this->refusal());
    }

    public static function plainValues(): array
    {
        return [['north'], ["'north'"], ['7'], [7], [null], [''], ['(1,2)'], ['a}b{c'], ['{}'], ['{a b}'], ['{fvt-other-key}'], [self::GUID], ["'" . self::GUID . "'"]];
    }

    #[DataProvider('plainValues')]
    public function testOtherValuesAreAppliedAsTheyAre($value): void
    {
        $this->role($this->filter('!=', $value));

        $this->assertSame(
            ['filters' => [$this->filter('!=', $value)], 'filter_op' => 'OR'],
            Session::getServiceFilters(Verbs::GET, 'shop', '_table/orders')
        );
    }

    public function testAskingWhetherThereAreFilters(): void
    {
        $this->role($this->filter('=', '{user.id}'));

        $this->assertNotEmpty(Session::getServiceFilters(Verbs::GET, 'shop', '_table/orders', apply: false));
    }

    public function testWhatTheRoleDoesNotCoverHasNoFilters(): void
    {
        $this->role($this->filter('=', '{user.id}'));

        $this->assertNull(Session::getServiceFilters(Verbs::POST, 'shop', '_table/orders'));
        $this->assertNull(Session::getServiceFilters(Verbs::GET, 'shop', '_table/customers'));
    }
}
