<?php

namespace Tests\Commands;

use Bonfire\Commands\Install;
use Bonfire\Users\Models\UserModel;
use CodeIgniter\CLI\CLI;
use CodeIgniter\Config\Factories;
use CodeIgniter\Shield\Entities\User;
use CodeIgniter\Test\Mock\MockInputOutput;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\TestCase;

/**
 * The initial user `bf:install --continue` creates. The step is called on
 * its own: the rest of `--continue` migrates and edits the app's composer.json.
 *
 * @internal
 */
final class InstallCreateUserTest extends TestCase
{
    protected $refresh = true;

    protected function tearDown(): void
    {
        CLI::resetInputOutput();
        Factories::reset('config');

        parent::tearDown();
    }

    /**
     * @param list<string>         $nameFields
     * @param list<string>         $inputs
     * @param array<string, mixed> $expected
     */
    #[DataProvider('provideWithPasswordsUnmanagedItAsksForEachNameFieldAndCreatesASuperadmin')]
    public function testWithPasswordsUnmanagedItAsksForEachNameFieldAndCreatesASuperadmin(array $nameFields, array $inputs, array $expected): void
    {
        config('Users')->managePasswords = false;
        config('Users')->nameFields      = $nameFields;

        $io = new MockInputOutput();
        // Email, then each name field. One more prompt would find no input and throw.
        $io->setInputs(['ada@example.com', ...$inputs]);
        CLI::setInputOutput($io);

        $this->getPrivateMethodInvoker(new Install(service('logger'), service('commands')), 'createUser')();

        $this->seeInDatabase('users', $expected);
        $user = model(UserModel::class)->findByCredentials(['email' => 'ada@example.com']);
        $this->assertInstanceOf(User::class, $user);
        $this->assertTrue($user->inGroup('superadmin'));
        $this->assertNotEmpty($user->getEmailIdentity()->secret2);
    }

    /**
     * @return iterable<string, array{list<string>, list<string>, array<string, mixed>}>
     */
    public static function provideWithPasswordsUnmanagedItAsksForEachNameFieldAndCreatesASuperadmin(): iterable
    {
        yield 'default fields' => [
            ['username', 'first_name', 'last_name'],
            ['ada', 'Ada', 'Lovelace'],
            ['username' => 'ada', 'first_name' => 'Ada', 'last_name' => 'Lovelace'],
        ];

        yield 'custom field' => [
            ['display_name'],
            ['Countess Ada'],
            ['display_name' => 'Countess Ada', 'username' => null],
        ];
    }
}
