<?php

namespace Tests\Users;

use Bonfire\Users\User;
use CodeIgniter\Events\Events;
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

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = $this->createUser();
        $this->admin->addGroup('superadmin');

        foreach (['user.created', 'user.saved'] as $event) {
            Events::on($event, function (...$args) use ($event): void {
                $this->fired[] = [$event, $args];
            });
        }
    }

    protected function tearDown(): void
    {
        Events::removeAllListeners('user.created');
        Events::removeAllListeners('user.saved');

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
}
