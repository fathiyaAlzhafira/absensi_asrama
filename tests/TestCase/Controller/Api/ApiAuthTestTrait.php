<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller\Api;

use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;

trait ApiAuthTestTrait
{
    /**
     * @return array{0: \App\Model\Entity\User, 1: string}
     */
    protected function createUserWithToken(
        string $role = 'penghuni',
        array $overrides = [],
        string $plainPassword = 'password123',
        string $expiry = '+1 hour'
    ): array {
        $users = $this->fetchTable('Users');
        $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        $suffix = bin2hex(random_bytes(4));
        $defaultEmail = $role === 'penghuni'
            ? "user.{$suffix}@student.unand.ac.id"
            : "user.{$suffix}@unand.ac.id";
        $defaultNim = str_pad((string)random_int(1000000000, 9999999999), 10, '0', STR_PAD_LEFT);

        $data = array_merge([
            'nama' => ucfirst($role) . ' Test ' . $suffix,
            'nim' => $role === 'admin' ? null : $defaultNim,
            'jekel' => 'L',
            'email' => $defaultEmail,
            'password' => password_hash($plainPassword, PASSWORD_DEFAULT),
            'role' => $role,
            'asal' => 'Padang',
            'no_hp' => '081234567890',
            'created_at' => $now,
            'updated_at' => $now,
        ], $overrides);

        $user = $users->newEntity($data);
        self::assertNotFalse($users->save($user));

        $token = bin2hex(random_bytes(32));
        $tokenEntity = $this->fetchTable('AuthTokens')->newEntity([
            'user_id' => $user->id,
            'token_hash' => hash('sha256', $token),
            'expires_at' => (new \DateTimeImmutable($expiry))->format('Y-m-d H:i:s'),
            'created_at' => $now,
        ]);
        self::assertNotFalse($this->fetchTable('AuthTokens')->save($tokenEntity));

        return [$user, $token];
    }

    /**
     * @return array{0: \App\Model\Entity\Gedung, 1: \App\Model\Entity\Kamar}
     */
    protected function createBuildingAndRoom(?int $fasilUserId = null): array
    {
        $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        $suffix = bin2hex(random_bytes(3));
        $gedungs = $this->fetchTable('Gedungs');
        $gedung = $gedungs->newEntity([
            'nama' => 'Gedung Test ' . $suffix,
            'id_user' => $fasilUserId,
            'radius_meter' => 100,
            'geofence_geojson' => json_encode([
                'type' => 'Polygon',
                'coordinates' => [[[100.45, -0.92], [100.46, -0.92], [100.46, -0.91], [100.45, -0.91], [100.45, -0.92]]],
            ]),
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        self::assertNotFalse($gedungs->save($gedung));

        $kamars = $this->fetchTable('Kamars');
        $kamar = $kamars->newEntity([
            'gedung_id' => $gedung->id,
            'nomor_kamar' => 'T-' . $suffix,
            'lantai' => 1,
            'kapasitas' => 4,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        self::assertNotFalse($kamars->save($kamar));

        return [$gedung, $kamar];
    }

    protected function authorize(string $token): void
    {
        $this->configRequest(['headers' => ['Authorization' => 'Bearer ' . $token]]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function decodeJson(): array
    {
        $decoded = json_decode((string)$this->_response->getBody(), true);
        self::assertIsArray($decoded);

        return $decoded;
    }
}
