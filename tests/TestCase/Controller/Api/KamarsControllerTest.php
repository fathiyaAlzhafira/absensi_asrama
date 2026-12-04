<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller\Api;

use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;

class KamarsControllerTest extends TestCase
{
    use IntegrationTestTrait;

    public function testAdminCanManageRoomsAndSyncFloorsLinkedToBuilding(): void
    {
        $users = $this->fetchTable('Users');
        [$admin, $token] = $this->createAdminWithToken($users);
        $geometry = [
            'type' => 'Polygon',
            'coordinates' => [[[100.45, -0.92], [100.46, -0.92], [100.46, -0.91], [100.45, -0.91], [100.45, -0.92]]],
        ];
        $buildingId = null;
        $roomId = null;
        $floor3Id = null;

        try {
            $this->authorize($token);
            $this->post('/api/gedungs', [
                'nama' => 'Room test building',
                'geofence_geojson' => $geometry,
                'jumlah_lantai' => 2,
                'is_active' => true,
            ]);
            $this->assertResponseCode(201);
            $createdBuilding = json_decode((string)$this->_response->getBody(), true)['data'];
            $buildingId = $createdBuilding['id'];
            self::assertSame(2, $createdBuilding['jumlah_lantai']);

            $this->authorize($token);
            $this->post('/api/lantais', [
                'gedung_id' => $buildingId,
                'nomor_lantai' => 3,
                'nama' => 'Sayap Timur',
            ]);
            $this->assertResponseCode(201);
            $floor3 = json_decode((string)$this->_response->getBody(), true)['data'];
            $floor3Id = $floor3['id'];
            self::assertSame(3, $floor3['nomor_lantai']);

            $this->authorize($token);
            $this->post('/api/kamars', [
                'gedung_id' => $buildingId,
                'nomor_kamar' => 'R-101',
                'lantai' => 1,
                'kapasitas' => 4,
            ]);
            $this->assertResponseCode(201);
            $room = json_decode((string)$this->_response->getBody(), true)['data'];
            $roomId = $room['id'];
            self::assertSame($buildingId, $room['gedung_id']);
            self::assertSame('Room test building', $room['gedung_nama']);

            // Duplikasi nomor kamar di gedung yang sama harus ditolak
            $this->authorize($token);
            $this->post('/api/kamars', [
                'gedung_id' => $buildingId,
                'nomor_kamar' => 'R-101',
                'lantai' => 2,
                'kapasitas' => 4,
            ]);
            $this->assertResponseCode(422);

            // Ubah kamar ke lantai 4 otomatis menyinkronkan entri lantai 4 di tabel lantai
            $this->authorize($token);
            $this->put('/api/kamars/' . $roomId, [
                'gedung_id' => $buildingId,
                'nomor_kamar' => 'R-401',
                'lantai' => 4,
                'kapasitas' => 3,
            ]);
            $this->assertResponseCode(200);
            $updatedRoom = json_decode((string)$this->_response->getBody(), true)['data'];
            self::assertSame('R-401', $updatedRoom['nomor_kamar']);
            self::assertSame(4, $updatedRoom['lantai']);
            self::assertTrue($this->fetchTable('Lantais')->exists([
                'gedung_id' => $buildingId,
                'nomor_lantai' => 4,
            ]));

            $this->authorize($token);
            $this->delete('/api/lantais/' . $floor3Id);
            $this->assertResponseCode(200);
            $floor3Id = null;

            $this->authorize($token);
            $this->delete('/api/kamars/' . $roomId);
            $this->assertResponseCode(200);
            $roomId = null;

            $this->authorize($token);
            $this->delete('/api/gedungs/' . $buildingId);
            $this->assertResponseCode(200);
            $buildingId = null;
        } finally {
            if ($roomId !== null) {
                $this->fetchTable('Kamars')->deleteAll(['id' => $roomId]);
            }
            if ($floor3Id !== null) {
                $this->fetchTable('Lantais')->deleteAll(['id' => $floor3Id]);
            }
            if ($buildingId !== null) {
                $this->fetchTable('Kamars')->deleteAll(['gedung_id' => $buildingId]);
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
    private function createAdminWithToken($users): array
    {
        $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        $admin = $users->newEntity([
            'nama' => 'Admin Kamar Test',
            'nim' => 'AK-' . bin2hex(random_bytes(5)),
            'jekel' => 'L',
            'email' => bin2hex(random_bytes(5)) . '@example.test',
            'password' => password_hash('test-password', PASSWORD_DEFAULT),
            'role' => 'admin',
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        self::assertNotFalse($users->save($admin));

        $token = bin2hex(random_bytes(32));
        $tokenRecord = $this->fetchTable('AuthTokens')->newEntity([
            'user_id' => $admin->id,
            'token_hash' => hash('sha256', $token),
            'expires_at' => (new \DateTimeImmutable('+1 hour'))->format('Y-m-d H:i:s'),
            'created_at' => $now,
        ]);
        self::assertNotFalse($this->fetchTable('AuthTokens')->save($tokenRecord));

        return [$admin, $token];
    }

    private function authorize(string $token): void
    {
        $this->configRequest(['headers' => ['Authorization' => 'Bearer ' . $token]]);
    }
}
