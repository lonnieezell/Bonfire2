<?php

namespace Tests\Users;

use Bonfire\Users\Models\UserModel;
use Bonfire\Users\User;
use Closure;
use CodeIgniter\Events\Events;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\TestCase;

/**
 * @internal
 */
final class UserEventsTest extends TestCase
{
    protected $refresh = true;
    private User $admin;

    /**
     * @var list<array{string, list<mixed>}>
     */
    private array $fired = [];

    /**
     * @var array<string, Closure>
     */
    private array $listeners = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = $this->createUser();
        $this->admin->addGroup('superadmin');

        foreach (['user.created', 'user.saved'] as $event) {
            $this->listeners[$event] = function (...$args) use ($event): void {
                $this->fired[] = [$event, $args];
            };
            Events::on($event, $this->listeners[$event]);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->listeners as $event => $listener) {
            Events::removeListener($event, $listener);
        }

        parent::tearDown();
    }

    public function testCreatingAUserFiresUserCreatedWithThatUser(): void
    {
        $this->actingAs($this->admin)->post('/admin/users/save', [
            'email'    => 'new@example.com',
            'username' => 'newbie',
            'groups'   => ['user'],
        ]);

        $this->seeInDatabase('users', ['username' => 'newbie']);
        $id = $this->grabFromDatabase('users', 'id', ['username' => 'newbie']);

        $this->assertCount(1, $this->fired);
        [$event, $args] = $this->fired[0];
        $this->assertSame('user.created', $event);
        $this->assertSame((int) $id, $args[0]->id);
    }

    public function testSavingAUserFiresUserSavedWithItsPreviousGroups(): void
    {
        $target = $this->createUser();
        $target->addGroup('user');

        $this->actingAs($this->admin)->post('/admin/users/' . $target->id . '/save', [
            'id'       => $target->id,
            'email'    => $target->email,
            'username' => $target->username,
            'groups'   => ['user', 'beta'],
        ]);

        $this->assertTrue(model(UserModel::class)->find($target->id)->inGroup('beta'));

        $this->assertCount(1, $this->fired);
        [$event, [$user, $previousGroups]] = $this->fired[0];
        $this->assertSame('user.saved', $event);
        $this->assertSame($target->id, $user->id);
        $this->assertSame(['user'], $previousGroups);
        $this->assertSame(['beta'], array_values(array_diff($user->getGroups(), $previousGroups)));
    }

    #[DataProvider('provideAFailedValidationFiresNoEvent')]
    public function testAFailedValidationFiresNoEvent(bool $existing): void
    {
        $url = $existing ? '/admin/users/' . $this->createUser()->id . '/save' : '/admin/users/save';

        $this->actingAs($this->admin)->post($url, ['email' => 'not-an-email', 'username' => 'someone', 'groups' => ['user']]);

        $this->assertArrayHasKey('email', session('errors'));
        $this->assertSame([], $this->fired);
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function provideAFailedValidationFiresNoEvent(): iterable
    {
        yield 'create' => [false];

        yield 'update' => [true];
    }
}
