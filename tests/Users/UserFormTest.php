<?php

namespace Tests\Users;

use Bonfire\Users\Models\UserModel;
use Bonfire\Users\User;
use CodeIgniter\Config\Factories;
use CodeIgniter\Exceptions\PageNotFoundException;
use CodeIgniter\HTTP\Exceptions\RedirectException;
use CodeIgniter\HTTP\Method;
use Config\Services;
use Exception;
use Tests\Support\TestCase;

/**
 * @internal
 */
final class UserFormTest extends TestCase
{
    protected $refresh = true;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = $this->createUser();
        $this->user->addGroup('superadmin');

        setting('Auth.actions', ['login' => null, 'register' => null]);
    }

    protected function tearDown(): void
    {
        Factories::reset('config');

        parent::tearDown();
    }

    /**
     * @throws Exception
     * @throws RedirectException
     */
    public function testCanSeeUserList()
    {
        $result = $this->actingAs($this->user)
            ->get('/admin/users');

        $result->assertSee($this->user->email);
    }

    public function testCanEditUser()
    {
        // Open the Edit User page
        $result = $this->actingAs($this->user)
            ->get('/admin/users/' . $this->user->id);

        $result->assertOK();
        $result->assertSee('Edit User');
        $result->assertSee($this->user->email);

        // Save the form
        $result = $this->actingAs($this->user)
            ->post("/admin/users/{$this->user->id}/save", [
                'id'         => $this->user->id,
                'email'      => $this->user->email,
                'username'   => 'Freddy',
                'first_name' => 'Fred',
                'last_name'  => 'Flintstone',
                'groups'     => ['beta'],
            ]);

        $result->assertRedirect();

        $this->seeInDatabase('users', [
            'id'         => $this->user->id,
            'first_name' => 'Fred',
            'last_name'  => 'Flintstone',
        ]);
    }

    public function testACustomNameFieldIsSavedAndTheUsernameLeftNull(): void
    {
        config('Users')->nameFields                 = ['display_name'];
        config('Users')->validation['display_name'] = ['label' => 'Display Name', 'rules' => 'required|string'];

        foreach (['sam@example.com', 'sam.other@example.com'] as $email) {
            $this->actingAs($this->user)
                ->post('/admin/users/save', [
                    'email'        => $email,
                    'display_name' => 'Sam',
                    // Not a name field, so it isn't saved.
                    'username'   => 'sneaky',
                    'first_name' => 'Sneaky',
                    'groups'     => ['beta'],
                ])
                ->assertRedirect();
        }

        $rows = $this->db->table('users')->where('display_name', 'Sam')->get()->getResultArray();
        $this->assertCount(2, $rows);
        $this->assertSame([null, null], array_column($rows, 'username'));
        $this->assertSame([null, null], array_column($rows, 'first_name'));
    }

    public function testIssue887AnAdminPostWithoutACsrfTokenIsRejected(): void
    {
        $this->actingAs($this->user)
            ->call(Method::POST, "/admin/users/{$this->user->id}/save", [
                'id'         => $this->user->id,
                'email'      => $this->user->email,
                'username'   => 'Freddy',
                'first_name' => 'Fred',
                'last_name'  => 'Flintstone',
                'groups'     => ['beta'],
            ]);

        $this->dontSeeInDatabase('users', ['id' => $this->user->id, 'first_name' => 'Fred']);
    }

    public function testCanChangePassword()
    {
        $result = $this->actingAs($this->user)
            ->post("/admin/users/{$this->user->id}/changePassword", [
                'password'     => 'a-Very-Long-Passw0rd-42!',
                'pass_confirm' => 'a-Very-Long-Passw0rd-42!',
            ]);

        $result->assertRedirectTo(site_url("admin/users/{$this->user->id}/security"));
    }

    public function testWithPasswordsUnmanagedChangePasswordIsNotFound(): void
    {
        $hash = $this->user->getEmailIdentity()->secret2;

        config('Users')->managePasswords = false;
        // The shared router keeps the routes it was built with.
        Services::resetSingle('routes');
        Services::resetSingle('router');

        try {
            $this->actingAs($this->user)
                ->post("/admin/users/{$this->user->id}/changePassword", [
                    'password'     => 'a-Very-Long-Passw0rd-42!',
                    'pass_confirm' => 'a-Very-Long-Passw0rd-42!',
                ]);
            $this->fail('Changing a password should 404 when passwords are unmanaged.');
        } catch (PageNotFoundException) {
            $this->assertSame($hash, model(UserModel::class)->find($this->user->id)->getEmailIdentity()->secret2);
        } finally {
            Factories::reset('config');
            Services::resetSingle('routes');
            Services::resetSingle('router');
        }
    }
}
