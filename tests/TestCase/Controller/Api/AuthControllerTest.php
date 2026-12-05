<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller\Api;

use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;

class AuthControllerTest extends TestCase
{
    use IntegrationTestTrait;

    public function testResidentCanLoginWithEmailAndNim(): void
    {
        $users = $this->fetchTable('Users');
        $nim = '231152' . random_int(1000, 9999);
        $email = 'resident.' . bin2hex(random_bytes(4)) . '@student.unand.ac.id';
        [$resident] = $this->createUserWithToken($users, 'penghuni', 'SecretPass123', [
            'email' => $email,
            'nim' => $nim,
        ]);

        try {
            // Login menggunakan email
            $this->post('/api/auth/login', [
                'email' => $email,
                'password' => 'SecretPass123',
            ]);
            $this->assertResponseCode(200);
            $emailBody = json_decode((string)$this->_response->getBody(), true);
            self::assertSame('success', $emailBody['status'] ?? null);
            self::assertSame('penghuni', $emailBody['data']['role'] ?? null);
            self::assertNotEmpty($emailBody['data']['token'] ?? null);

            // Login menggunakan NIM
            $this->post('/api/auth/login', [
                'email' => $nim,
                'password' => 'SecretPass123',
            ]);
            $this->assertResponseCode(200);
            $nimBody = json_decode((string)$this->_response->getBody(), true);
            self::assertSame('success', $nimBody['status'] ?? null);
            self::assertSame($resident->id, $nimBody['data']['id'] ?? null);
            self::assertNotEmpty($nimBody['data']['token'] ?? null);
        } finally {
            $this->fetchTable('AuthTokens')->deleteAll(['user_id' => $resident->id]);
            $users->delete($resident);
        }
    }

    public function testFacilitatorAndAdminCanLoginWithValidCredentials(): void
    {
        $users = $this->fetchTable('Users');
        $fasilEmail = 'fasil.' . bin2hex(random_bytes(4)) . '@unand.ac.id';
        $adminEmail = 'admin.' . bin2hex(random_bytes(4)) . '@unand.ac.id';
        [$fasil] = $this->createUserWithToken($users, 'fasil', 'FasilPass123', ['email' => $fasilEmail]);
        [$admin] = $this->createUserWithToken($users, 'admin', 'AdminPass123', ['email' => $adminEmail]);

        try {
            $this->post('/api/auth/login', [
                'email' => $fasilEmail,
                'password' => 'FasilPass123',
            ]);
            $this->assertResponseCode(200);
            $fasilBody = json_decode((string)$this->_response->getBody(), true);
            self::assertSame('fasil', $fasilBody['data']['role'] ?? null);
            self::assertNotEmpty($fasilBody['data']['token'] ?? null);

            $this->post('/api/auth/login', [
                'email' => $adminEmail,
                'password' => 'AdminPass123',
            ]);
            $this->assertResponseCode(200);
            $adminBody = json_decode((string)$this->_response->getBody(), true);
            self::assertSame('admin', $adminBody['data']['role'] ?? null);
            self::assertNotEmpty($adminBody['data']['token'] ?? null);
        } finally {
            $this->fetchTable('AuthTokens')->deleteAll(['user_id IN' => [$fasil->id, $admin->id]]);
            $users->delete($fasil);
            $users->delete($admin);
        }
    }

    public function testLoginRejectsInvalidPasswordAndUnknownAccount(): void
    {
        $users = $this->fetchTable('Users');
        $email = 'wrongpass.' . bin2hex(random_bytes(4)) . '@student.unand.ac.id';
        [$user] = $this->createUserWithToken($users, 'penghuni', 'ValidPass123', ['email' => $email]);

        try {
            $this->post('/api/auth/login', [
                'email' => $email,
                'password' => 'WrongPassword123',
            ]);
            $this->assertResponseCode(401);

            $this->post('/api/auth/login', [
                'email' => 'tidak.terdaftar.' . bin2hex(random_bytes(4)) . '@student.unand.ac.id',
                'password' => 'ValidPass123',
            ]);
            $this->assertResponseCode(401);
        } finally {
            $this->fetchTable('AuthTokens')->deleteAll(['user_id' => $user->id]);
            $users->delete($user);
        }
    }

    public function testProfileRequiresValidTokenAndSupportsContactUpdate(): void
    {
        $users = $this->fetchTable('Users');
        [$user, $token] = $this->createUserWithToken($users, 'penghuni');

        try {
            // Tanpa token ditolak HTTP 401
            $this->get('/api/auth/profile');
            $this->assertResponseCode(401);

            // Dengan token valid berhasil HTTP 200
            $this->authorize($token);
            $this->get('/api/auth/profile');
            $this->assertResponseCode(200);
            $profile = json_decode((string)$this->_response->getBody(), true);
            self::assertSame('success', $profile['status'] ?? null);
            self::assertSame($user->email, $profile['data']['email'] ?? null);

            // Update kontak profil berhasil HTTP 200
            $this->authorize($token);
            $this->put('/api/auth/profile', [
                'no_hp' => '081299887766',
                'asal' => 'Bukittinggi',
            ]);
            $this->assertResponseCode(200);
            $updated = json_decode((string)$this->_response->getBody(), true);
            self::assertSame('081299887766', $updated['data']['no_hp'] ?? null);
            self::assertSame('Bukittinggi', $updated['data']['asal'] ?? null);
        } finally {
            $this->fetchTable('AuthTokens')->deleteAll(['user_id' => $user->id]);
            $users->delete($user);
        }
    }

    public function testChangePasswordRejectsWrongOldPasswordAndInvalidatesOldPassword(): void
    {
        $users = $this->fetchTable('Users');
        $email = 'changepwd.' . bin2hex(random_bytes(4)) . '@student.unand.ac.id';
        [$user, $token] = $this->createUserWithToken($users, 'penghuni', 'password123', ['email' => $email]);

        try {
            // Kata sandi lama salah ditolak HTTP 422
            $this->authorize($token);
            $this->post('/api/auth/change-password', [
                'password_lama' => 'SalahPass123',
                'password_baru' => 'NewPass1234',
            ]);
            $this->assertResponseCode(422);

            // Kata sandi lama benar berhasil diubah HTTP 200
            $this->authorize($token);
            $this->post('/api/auth/change-password', [
                'password_lama' => 'password123',
                'password_baru' => 'NewPass1234',
            ]);
            $this->assertResponseCode(200);

            // Login dengan kata sandi lama (termasuk default password123) ditolak HTTP 401
            $this->post('/api/auth/login', [
                'email' => $email,
                'password' => 'password123',
            ]);
            $this->assertResponseCode(401);

            // Login dengan kata sandi baru berhasil HTTP 200
            $this->post('/api/auth/login', [
                'email' => $email,
                'password' => 'NewPass1234',
            ]);
            $this->assertResponseCode(200);
        } finally {
            $this->fetchTable('AuthTokens')->deleteAll(['user_id' => $user->id]);
            $users->delete($user);
        }
    }

    public function testLogoutRevokesActiveBearerToken(): void
    {
        $users = $this->fetchTable('Users');
        [$user, $token] = $this->createUserWithToken($users, 'penghuni');

        try {
            $this->authorize($token);
            $this->post('/api/auth/logout');
            $this->assertResponseCode(200);

            // Token yang sudah dicabut tidak dapat dipakai ulang
            $this->authorize($token);
            $this->get('/api/auth/profile');
            $this->assertResponseCode(401);
        } finally {
            $this->fetchTable('AuthTokens')->deleteAll(['user_id' => $user->id]);
            $users->delete($user);
        }
    }

    /**
     * @param \App\Model\Table\UsersTable $users
     * @param array<string, mixed> $overrides
     * @return array{0: \App\Model\Entity\User, 1: string}
     */
    private function createUserWithToken(
        $users,
        string $role = 'penghuni',
        string $plainPassword = 'test-password',
        array $overrides = [],
        string $expiry = '+1 hour',
    ): array {
        $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        $user = $users->newEntity(array_merge([
            'nama' => 'Auth Test ' . ucfirst($role),
            'nim' => 'AT-' . bin2hex(random_bytes(5)),
            'jekel' => 'L',
            'email' => bin2hex(random_bytes(5)) . '@example.test',
            'password' => password_hash($plainPassword, PASSWORD_DEFAULT),
            'role' => $role,
            'created_at' => $now,
            'updated_at' => $now,
        ], $overrides));
        self::assertNotFalse($users->save($user));

        $token = bin2hex(random_bytes(32));
        $tokenRecord = $this->fetchTable('AuthTokens')->newEntity([
            'user_id' => $user->id,
            'token_hash' => hash('sha256', $token),
            'expires_at' => (new \DateTimeImmutable($expiry))->format('Y-m-d H:i:s'),
            'created_at' => $now,
        ]);
        self::assertNotFalse($this->fetchTable('AuthTokens')->save($tokenRecord));

        return [$user, $token];
    }

    private function authorize(string $token): void
    {
        $this->configRequest(['headers' => ['Authorization' => 'Bearer ' . $token]]);
    }
}
