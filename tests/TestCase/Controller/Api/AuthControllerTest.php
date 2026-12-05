<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller\Api;

use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;

class AuthControllerTest extends TestCase
{
    use IntegrationTestTrait;
    use ApiAuthTestTrait;

    public function testResidentCanLoginViaEmailAndNim(): void
    {
        $nim = '2311529901';
        $email = 'resident.login@student.unand.ac.id';
        [$user] = $this->createUserWithToken('penghuni', [
            'email' => $email,
            'nim' => $nim,
        ], 'secretPass123');

        // Login via Email
        $this->post('/api/auth/login', [
            'email' => $email,
            'password' => 'secretPass123',
        ]);
        $this->assertResponseCode(200);
        $bodyEmail = $this->decodeJson();
        self::assertSame('success', $bodyEmail['status']);
        self::assertNotEmpty($bodyEmail['data']['token']);
        self::assertSame('penghuni', $bodyEmail['data']['role']);

        // Login via NIM
        $this->post('/api/auth/login', [
            'email' => $nim,
            'password' => 'secretPass123',
        ]);
        $this->assertResponseCode(200);
        $bodyNim = $this->decodeJson();
        self::assertSame('success', $bodyNim['status']);
        self::assertNotEmpty($bodyNim['data']['token']);
        self::assertSame($user->id, $bodyNim['data']['id']);

        $this->fetchTable('AuthTokens')->deleteAll(['user_id' => $user->id]);
        $this->fetchTable('Users')->delete($user);
    }

    public function testFasilAndAdminCanLoginWithValidCredentials(): void
    {
        [$fasil] = $this->createUserWithToken('fasil', [
            'email' => 'fasil.login@unand.ac.id',
        ], 'fasilPass123');
        [$admin] = $this->createUserWithToken('admin', [
            'email' => 'admin.login@unand.ac.id',
        ], 'adminPass123');

        $this->post('/api/auth/login', [
            'email' => 'fasil.login@unand.ac.id',
            'password' => 'fasilPass123',
        ]);
        $this->assertResponseCode(200);
        $fasilBody = $this->decodeJson();
        self::assertSame('fasil', $fasilBody['data']['role']);
        self::assertNotEmpty($fasilBody['data']['token']);

        $this->post('/api/auth/login', [
            'email' => 'admin.login@unand.ac.id',
            'password' => 'adminPass123',
        ]);
        $this->assertResponseCode(200);
        $adminBody = $this->decodeJson();
        self::assertSame('admin', $adminBody['data']['role']);
        self::assertNotEmpty($adminBody['data']['token']);

        $this->fetchTable('AuthTokens')->deleteAll(['user_id IN' => [$fasil->id, $admin->id]]);
        $this->fetchTable('Users')->deleteAll(['id IN' => [$fasil->id, $admin->id]]);
    }

    public function testLoginWithInvalidPasswordOrUnknownUserReturns401(): void
    {
        [$user] = $this->createUserWithToken('penghuni', [
            'email' => 'wrongpass@student.unand.ac.id',
        ], 'validPass123');

        $this->post('/api/auth/login', [
            'email' => 'wrongpass@student.unand.ac.id',
            'password' => 'wrongPassword',
        ]);
        $this->assertResponseCode(401);

        $this->post('/api/auth/login', [
            'email' => 'notregistered@student.unand.ac.id',
            'password' => 'validPass123',
        ]);
        $this->assertResponseCode(401);

        $this->fetchTable('AuthTokens')->deleteAll(['user_id' => $user->id]);
        $this->fetchTable('Users')->delete($user);
    }

    public function testProfileAccessRequiresValidTokenAndSupportsUpdate(): void
    {
        $this->get('/api/auth/profile');
        $this->assertResponseCode(401);

        [$user, $token] = $this->createUserWithToken('penghuni');
        $this->authorize($token);
        $this->get('/api/auth/profile');
        $this->assertResponseCode(200);
        $profile = $this->decodeJson();
        self::assertSame($user->email, $profile['data']['email']);

        $this->authorize($token);
        $this->put('/api/auth/profile', [
            'no_hp' => '081299887766',
            'asal' => 'Bukittinggi',
        ]);
        $this->assertResponseCode(200);
        $updated = $this->decodeJson();
        self::assertSame('081299887766', $updated['data']['no_hp']);
        self::assertSame('Bukittinggi', $updated['data']['asal']);

        $this->fetchTable('AuthTokens')->deleteAll(['user_id' => $user->id]);
        $this->fetchTable('Users')->delete($user);
    }

    public function testChangePasswordRejectsWrongOldPasswordAndInvalidatesOldPassword(): void
    {
        [$user, $token] = $this->createUserWithToken('penghuni', [
            'email' => 'changepwd@student.unand.ac.id',
        ], 'OldPass123');

        // Wrong old password -> 422
        $this->authorize($token);
        $this->post('/api/auth/change-password', [
            'password_lama' => 'SalahPass123',
            'password_baru' => 'NewPass1234',
        ]);
        $this->assertResponseCode(422);

        // Correct old password -> 200
        $this->authorize($token);
        $this->post('/api/auth/change-password', [
            'password_lama' => 'OldPass123',
            'password_baru' => 'NewPass1234',
        ]);
        $this->assertResponseCode(200);

        // Old password must no longer work
        $this->post('/api/auth/login', [
            'email' => 'changepwd@student.unand.ac.id',
            'password' => 'OldPass123',
        ]);
        $this->assertResponseCode(401);

        // New password must work
        $this->post('/api/auth/login', [
            'email' => 'changepwd@student.unand.ac.id',
            'password' => 'NewPass1234',
        ]);
        $this->assertResponseCode(200);

        $this->fetchTable('AuthTokens')->deleteAll(['user_id' => $user->id]);
        $this->fetchTable('Users')->delete($user);
    }

    public function testLogoutRevokesToken(): void
    {
        [$user, $token] = $this->createUserWithToken('penghuni');

        $this->authorize($token);
        $this->post('/api/auth/logout');
        $this->assertResponseCode(200);

        $this->authorize($token);
        $this->get('/api/auth/profile');
        $this->assertResponseCode(401);

        $this->fetchTable('AuthTokens')->deleteAll(['user_id' => $user->id]);
        $this->fetchTable('Users')->delete($user);
    }
}
