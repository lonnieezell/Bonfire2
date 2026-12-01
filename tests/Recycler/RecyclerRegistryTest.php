<?php

namespace Tests\Recycler;

use Bonfire\Recycler\Libraries\RecyclableResource;
use Bonfire\Recycler\Libraries\Recycler;
use Bonfire\Users\Models\UserModel;
use CodeIgniter\Config\Factories;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\TestCase;

/**
 * @internal
 */
final class RecyclerRegistryTest extends TestCase
{
    protected $refresh = true;

    protected function tearDown(): void
    {
        service('settings')->forget('Recycler.resources');
        service('settings')->forget('Recycler.defaultResource');

        parent::tearDown();
    }

    /**
     * @param list<string> $nameFields
     * @param list<string> $columns
     */
    #[DataProvider('provideUsersModuleRegistersUsersWithTheirNameFields')]
    public function testUsersModuleRegistersUsersWithTheirNameFields(array $nameFields, array $columns): void
    {
        $user = $this->createUser();
        $user->addGroup('superadmin');
        config('Users')->nameFields = $nameFields;

        try {
            // Modules register in initAdmin(), which runs while an admin page is served
            $this->actingAs($user)->get(route_to('recycler'));
        } finally {
            Factories::reset('config');
        }

        $users = service('recycler')->find('users');

        $this->assertNotNull($users);
        $this->assertSame($columns, $users->columns());
    }

    /**
     * @return iterable<string, array{list<string>, list<string>}>
     */
    public static function provideUsersModuleRegistersUsersWithTheirNameFields(): iterable
    {
        yield 'default' => [['username', 'first_name', 'last_name'], ['username', 'first_name', 'last_name', 'email']];

        yield 'custom' => [['display_name'], ['display_name', 'email']];
    }

    public function testRegisteredResourceCanBeFound()
    {
        $recycler = new Recycler();
        $recycler->register('users', 'Users', UserModel::class, ['username']);

        $this->assertSame(['users'], array_keys($recycler->resources()));
        $this->assertSame(['username'], $recycler->find('users')->columns());
    }

    public function testUnknownResourceIsNotFound()
    {
        $recycler = new Recycler();
        $recycler->register('users', 'Users', UserModel::class, ['username']);

        $this->assertNull($recycler->find('nothing'));
    }

    public function testNoAliasFindsTheDefaultResource()
    {
        $recycler = new Recycler();
        $recycler->register('users', 'Users', UserModel::class, ['username']);

        setting('Recycler.defaultResource', 'users');
        $this->assertSame('users', $recycler->find(null)->alias());
        $this->assertSame('users', $recycler->find('')->alias());
    }

    public function testNoAliasFindsTheFirstResourceWhenTheDefaultIsNotRegistered()
    {
        $recycler = new Recycler();
        $this->assertNull($recycler->find(null));

        $recycler->register('pages', 'Pages', UserModel::class, ['username']);
        setting('Recycler.defaultResource', 'users');

        $this->assertSame('pages', $recycler->find(null)->alias());
        $this->assertNull($recycler->find('users'));
    }

    public function testAppConfigChangingAResourceNobodyRegisteredIsSkipped()
    {
        $recycler = new Recycler();
        $recycler->register('pages', 'Pages', UserModel::class, ['username']);

        setting('Recycler.resources', ['users' => ['label' => 'People']]);

        $this->assertSame(['pages'], array_keys($recycler->resources()));
    }

    public function testAppConfigCanChangeOnlyPartOfAResource()
    {
        $recycler = new Recycler();
        $recycler->register('users', 'Users', UserModel::class, ['username']);

        setting('Recycler.resources', ['users' => ['label' => 'People']]);

        $users = $recycler->find('users');
        $this->assertInstanceOf(RecyclableResource::class, $users);

        $this->assertSame('People', $users->label());
        $this->assertSame(['username'], $users->columns());
    }

    public function testAppConfigStillAddsAndOverridesResources()
    {
        $recycler = new Recycler();
        $recycler->register('users', 'Users', UserModel::class, ['username']);

        setting('Recycler.resources', [
            'users'  => ['label' => 'People', 'model' => UserModel::class, 'columns' => ['email']],
            'others' => ['label' => 'Others', 'model' => UserModel::class, 'columns' => ['id']],
        ]);

        $this->assertSame(['users', 'others'], array_keys($recycler->resources()));
        $this->assertSame(['email'], $recycler->find('users')->columns());
    }
}
