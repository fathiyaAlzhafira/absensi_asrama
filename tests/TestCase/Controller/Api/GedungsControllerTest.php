<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller\Api;

use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;

class GedungsControllerTest extends TestCase
{
    use IntegrationTestTrait;

    public function testBuildingListRequiresAuthentication(): void
    {
        $this->get('/api/gedungs');

        $this->assertResponseCode(401);
    }

    public function testUnsignedBearerTokenDoesNotAuthenticate(): void
    {
        $this->configRequest([
            'headers' => ['Authorization' => 'Bearer ' . base64_encode('4:user@example.test:1')],
        ]);
        $this->get('/api/gedungs');

        $this->assertResponseCode(401);
    }

    public function testAuthenticatedNonAdminCannotCreateBuildings(): void
    {
        $users = $this->fetchTable('Users');
        [$user, $token] = $this->createUserWithToken($users);

        try {
            $this->authorize($token);
            $this->post('/api/gedungs', []);

            $this->assertResponseCode(403);
        } finally {
            $this->fetchTable('AuthTokens')->deleteAll(['user_id' => $user->id]);
            $users->delete($user);
        }
    }

    public function testAdminCanCreateUpdateDeactivateAndDeleteEmptyBuilding(): void
    {
        $users = $this->fetchTable('Users');
        [$admin, $token] = $this->createUserWithToken($users, 'admin');
        $geometry = [
            'type' => 'Polygon',
            'coordinates' => [[[100.45, -0.92], [100.46, -0.92], [100.46, -0.91], [100.45, -0.91], [100.45, -0.92]]],
        ];
        $buildingId = null;

        try {
            $this->authorize($token);
            $this->post('/api/gedungs', [
                'nama' => 'CRUD test building',
                'geofence_geojson' => $geometry,
                'is_active' => true,
            ]);
            $this->assertResponseCode(201);
            $created = json_decode((string)$this->_response->getBody(), true);
            $buildingId = $created['data']['id'];
            self::assertSame($geometry, $created['data']['geofence_geojson']);

            $this->authorize($token);
            $this->put('/api/gedungs/' . $buildingId, [
                'nama' => 'Updated test building',
                'geofence_geojson' => $geometry,
            ]);
            $this->assertResponseCode(200);
            $updated = json_decode((string)$this->_response->getBody(), true);
            self::assertSame('Updated test building', $updated['data']['nama']);

            $this->authorize($token);
            $this->patch('/api/gedungs/' . $buildingId . '/status', ['is_active' => false]);
            $this->assertResponseCode(200);
            $inactive = json_decode((string)$this->_response->getBody(), true);
            self::assertFalse($inactive['data']['is_active']);

            $this->authorize($token);
            $this->delete('/api/gedungs/' . $buildingId);
            $this->assertResponseCode(200);
            $buildingId = null;
        } finally {
            if ($buildingId !== null) {
                $this->fetchTable('Lantais')->deleteAll(['gedung_id' => $buildingId]);
                $this->fetchTable('Gedungs')->deleteAll(['id' => $buildingId]);
            }
            $this->fetchTable('AuthTokens')->deleteAll(['user_id' => $admin->id]);
            $users->delete($admin);
        }
    }

    /**
     * @param \App\Model\Table\UsersTable $users
     * @return array{0: \App\Model\Entity\User, 1: string}
     */
    private function createUserWithToken($users, string $role = 'penghuni', string $expiry = '+1 hour'): array
    {
        $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        $user = $users->newEntity([
            'nama' => 'Gedung Test User',
            'nim' => 'GT-' . bin2hex(random_bytes(5)),
            'jekel' => 'L',
            'email' => bin2hex(random_bytes(5)) . '@example.test',
            'password' => password_hash('test-password', PASSWORD_DEFAULT),
            'role' => $role,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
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
