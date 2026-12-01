<?php

namespace Tests\Users;

use Bonfire\Users\User;
use CodeIgniter\Config\Factories;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\TestCase;

/**
 * @internal
 */
final class UserAvatarTest extends TestCase
{
    protected $refresh = true;

    protected function setUp(): void
    {
        parent::setUp();

        setting('Users.useGravatar', false);
    }

    protected function tearDown(): void
    {
        Factories::reset('config');

        parent::tearDown();
    }

    public function testAvatarLinkUsesTheAvatarDirectory(): void
    {
        setting('Users.avatarDirectory', 'uploads/elsewhere');
        $user         = $this->createUser();
        $user->avatar = '1_abc.jpg';

        $this->assertSame(base_url('uploads/elsewhere/1_abc.jpg'), $user->avatarLink());
    }

    /**
     * @param array<string, mixed> $attributes
     */
    #[DataProvider('provideAvatarInitials')]
    public function testAvatarInitials(string $basis, array $attributes, string $expected): void
    {
        config('Users')->displayName = ['{display_name}', '{first_name} {last_name}', '{username}'];
        setting('Users.avatarNameBasis', $basis);
        $user = new User(['id' => 1, 'email' => 'abby@example.com', ...$attributes]);

        $this->assertSame($expected, trim(strip_tags($user->renderAvatar())));
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, string}>
     */
    public static function provideAvatarInitials(): iterable
    {
        yield 'username basis' => ['username', ['username' => 'zoe', 'first_name' => 'Ada', 'last_name' => 'Lovelace'], 'ZO'];

        yield 'username basis, NULL username' => ['username', ['username' => null, 'display_name' => 'Grace Hopper'], 'GH'];

        yield 'name basis, two words' => ['name', ['username' => 'zoe', 'first_name' => 'Ada', 'last_name' => 'Lovelace'], 'AL'];

        yield 'name basis, one word' => ['name', ['username' => 'zoe', 'display_name' => 'Grace'], 'GR'];

        yield 'name basis, more than two words' => ['name', ['display_name' => 'Mary Ann Evans'], 'MA'];

        yield 'no name at all' => ['name', [], 'AB'];
    }
}
