<?php

namespace Tests\Users;

use Bonfire\Users\SearchProvider;
use CodeIgniter\Config\Factories;
use CodeIgniter\Test\DatabaseTestTrait;
use Tests\Support\TestCase;

/**
 * @internal
 */
final class SearchProviderTest extends TestCase
{
    use DatabaseTestTrait;

    protected $refresh = true;
    protected $namespace;
    private SearchProvider $provider;

    protected function setUp(): void
    {
        parent::setUp();

        $this->provider = new SearchProvider();
    }

    protected function tearDown(): void
    {
        Factories::reset('config');

        parent::tearDown();
    }

    public function testSearchNoUsers()
    {
        $result = $this->provider->search('foo');

        $this->assertIsArray($result);
        $this->assertEmpty($result);
    }

    public function testSearchMatchFirstName()
    {
        $this->createUser(['first_name' => 'John', 'last_name' => 'Stone', 'email' => 'john.stone@example.com']);
        $this->createUser(['first_name' => 'Fred', 'last_name' => 'Stone', 'email' => 'fred.stone@example.com']);

        $result = $this->provider->search('fre');

        $this->assertIsArray($result);
        $this->assertCount(1, $result);
    }

    public function testSearchMatchLastName()
    {
        $this->createUser(['first_name' => 'John', 'last_name' => 'Stone', 'email' => 'john.stone@example.com']);
        $this->createUser(['first_name' => 'Fred', 'last_name' => 'Rogers', 'email' => 'fred@example.com']);

        $result = $this->provider->search('rog');

        $this->assertCount(1, $result);
        $this->assertSame('Rogers', $result[0]->last_name);
    }

    public function testSearchMatchEmail()
    {
        $this->createUser(['first_name' => 'John', 'last_name' => 'Stone', 'email' => 'john.stone@example.com']);
        $this->createUser(['first_name' => 'Fred', 'last_name' => 'Stone', 'email' => 'fred.stone@example.com']);

        $result = $this->provider->search('exam');

        $this->assertIsArray($result);
        $this->assertCount(2, $result);
    }

    public function testSearchMatchesMetaFieldsListedInIncludeMetaFieldsInSearch()
    {
        setting('Users.includeMetaFieldsInSearch', ['blog']);
        setting('Users.includeMetaFieldsInSearech', null);
        $this->createUser(['first_name' => 'John', 'email' => 'john@example.com'])->saveMeta('blog', 'https://quokka.test');

        $this->assertCount(1, $this->provider->search('quokka'));
    }

    public function testSearchFallsBackToTheMisspelledSetting()
    {
        setting('Users.includeMetaFieldsInSearch', null);
        setting('Users.includeMetaFieldsInSearech', ['blog']);
        $this->createUser(['first_name' => 'John', 'email' => 'john@example.com'])->saveMeta('blog', 'https://quokka.test');

        $this->assertCount(1, $this->provider->search('quokka'));
    }

    public function testSearchMatchesACustomNameFieldAndSortsByIt(): void
    {
        config('Users')->nameFields  = ['display_name'];
        config('Users')->displayName = ['{display_name}'];
        $this->createUser(['display_name' => 'Countess Zoe', 'email' => 'zoe@example.com']);
        $this->createUser(['display_name' => 'Countess Abby', 'email' => 'abby@example.com']);
        $this->createUser(['display_name' => 'Duchess Ann', 'email' => 'ann@example.com']);

        $result = $this->provider->search('Count');

        $this->assertSame(['Countess Abby', 'Countess Zoe'], array_map(static fn ($user) => $user->displayName(), $result));
    }

    public function testResourceUrl()
    {
        $this->assertSame('admin/users', $this->provider->resourceUrl());
    }
}
