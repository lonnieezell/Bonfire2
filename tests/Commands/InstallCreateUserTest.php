<?php

namespace Tests\Commands;

use Bonfire\Commands\Install;
use Bonfire\Users\Models\UserModel;
use CodeIgniter\CLI\CLI;
use CodeIgniter\Config\Factories;
use CodeIgniter\Test\Mock\MockInputOutput;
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

    public function testWithPasswordsUnmanagedItCreatesASuperadminWithoutAskingForAPassword(): void
    {
        config('Users')->managePasswords = false;

        $io = new MockInputOutput();
        // Email, first name, last name, username. A fifth prompt would find no input and throw.
        $io->setInputs(['ada@example.com', 'Ada', 'Lovelace', 'ada']);
        CLI::setInputOutput($io);

        $this->getPrivateMethodInvoker(new Install(service('logger'), service('commands')), 'createUser')();

        $user = model(UserModel::class)->where('username', 'ada')->first();
        $this->assertNotNull($user);
        $this->assertTrue($user->inGroup('superadmin'));
        $identity = $user->getEmailIdentity();
        $this->assertSame('ada@example.com', $identity->secret);
        $this->assertNotEmpty($identity->secret2);
    }
}
