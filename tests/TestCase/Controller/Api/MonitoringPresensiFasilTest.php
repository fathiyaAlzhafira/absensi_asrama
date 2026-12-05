<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller\Api;

use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;

class MonitoringPresensiFasilTest extends TestCase
{
    use IntegrationTestTrait;

    /**
     * Memastikan endpoint monitoring menolak request tanpa autentikasi
     * maupun token yang tidak valid.
     */
    public function testMonitoringRequiresAuthentication(): void
    {
        $this->get('/api/presensis/monitoring');
        $this->assertResponseCode(401);

        $this->configRequest([
            'headers' => [
                'Authorization' => 'Bearer invalid-token',
            ],
        ]);
        $this->get('/api/presensis/monitoring');
        $this->assertResponseCode(401);
    }

    /**
     * Memastikan endpoint monitoring hanya dapat diakses oleh fasilitator
     * dan admin, bukan penghuni.
     */
    public function testMonitoringRejectsUnauthorizedRoles(): void
    {
        $users = $this->fetchTable('Users');
        [$resident, $residentToken] = $this->createUserWithToken($users, 'penghuni');

        try {
            $this->authorize($residentToken);
            $this->get('/api/presensis/monitoring');

            $this->assertResponseCode(403);
        } finally {
            $this->cleanupTestData([$resident->id]);
        }
    }

    /**
     * Memastikan fasilitator tanpa gedung binaan tidak dapat
     * mengakses data monitoring.
     */
    public function testMonitoringRejectsUnassignedFasil(): void
    {
        $users = $this->fetchTable('Users');
        [$fasil, $token] = $this->createUserWithToken($users, 'fasil');

        try {
            $this->authorize($token);
            $this->get('/api/presensis/monitoring');

            $this->assertResponseCode(403);
        } finally {
            $this->cleanupTestData([$fasil->id]);
        }
    }

    /**
     * Memastikan fasilitator hanya memperoleh data presensi penghuni
     * pada gedung dan lantai binaannya, serta filter monitoring berjalan.
     */
    public function testMonitoringScopesDataByBuildingAndFloorWithFilters(): void
    {
        $users = $this->fetchTable('Users');
        $buildings = $this->fetchTable('Gedungs');
        $rooms = $this->fetchTable('Kamars');
        $presensis = $this->fetchTable('Presensis');

        [$fasil, $token] = $this->createUserWithToken($users, 'fasil');

        $buildingA = $this->createBuilding($buildings, 'Gedung Monitoring A');
        $buildingB = $this->createBuilding($buildings, 'Gedung Monitoring B');

        $fasil->gedung_id = $buildingA->id;
        $fasil->lantai = 1;
        self::assertNotFalse($users->save($fasil));

        $roomA1 = $this->createRoom($rooms, $buildingA->id, 'M-101', 1);
        $roomA2 = $this->createRoom($rooms, $buildingA->id, 'M-201', 2);
        $roomB1 = $this->createRoom($rooms, $buildingB->id, 'N-101', 1);

        [$residentA1] = $this->createUserWithToken($users, 'penghuni');
        [$residentA2] = $this->createUserWithToken($users, 'penghuni');
        [$residentB1] = $this->createUserWithToken($users, 'penghuni');

        $residentA1->nama = 'Rina Monitoring';
        $residentA1->kamar_id = $roomA1->id;
        $residentA2->nama = 'Dina Lantai Dua';
        $residentA2->kamar_id = $roomA2->id;
        $residentB1->nama = 'Sinta Gedung Lain';
        $residentB1->kamar_id = $roomB1->id;

        self::assertNotFalse($users->save($residentA1));
        self::assertNotFalse($users->save($residentA2));
        self::assertNotFalse($users->save($residentB1));

        $today = (new \DateTimeImmutable(
            'now',
            new \DateTimeZone('Asia/Jakarta')
        ))->format('Y-m-d');

        $this->createPresensi($presensis, $residentA1->id, $today, 'subuh', 'hadir');
        $this->createPresensi($presensis, $residentA1->id, $today, 'malam', 'terlambat');
        $this->createPresensi($presensis, $residentA2->id, $today, 'subuh', 'hadir');
        $this->createPresensi($presensis, $residentB1->id, $today, 'subuh', 'hadir');

        try {
            // Fasil hanya boleh melihat presensi penghuni lantai 1
            // pada gedung binaannya.
            $this->authorize($token);
            $this->get('/api/presensis/monitoring');

            $this->assertResponseCode(200);

            $payload = json_decode((string)$this->_response->getBody(), true);
            $data = $payload['data'] ?? [];

            self::assertSame('Gedung Monitoring A', $data['gedung']['nama'] ?? null);
            self::assertSame(2, $data['total'] ?? null);
            self::assertCount(2, $data['data'] ?? []);

            $residentIds = array_column($data['data'], 'user_id');

            self::assertContains($residentA1->id, $residentIds);
            self::assertNotContains($residentA2->id, $residentIds);
            self::assertNotContains($residentB1->id, $residentIds);

            // Memastikan filter sesi, status, kamar, dan pencarian bekerja.
            $query = http_build_query([
                'tanggal' => $today,
                'sesi' => 'Subuh',
                'status' => 'hadir',
                'kamar_id' => $roomA1->id,
                'search' => 'Rina Monitoring',
            ]);

            $this->authorize($token);
            $this->get('/api/presensis/monitoring?' . $query);

            $this->assertResponseCode(200);

            $filteredPayload = json_decode((string)$this->_response->getBody(), true);
            $filteredData = $filteredPayload['data'] ?? [];

            self::assertSame(1, $filteredData['total'] ?? null);
            self::assertCount(1, $filteredData['data'] ?? []);
            self::assertSame(
                'Rina Monitoring',
                $filteredData['data'][0]['nama'] ?? null
            );
            self::assertSame(
                'hadir',
                $filteredData['data'][0]['status'] ?? null
            );
            self::assertSame(
                'Subuh',
                $filteredData['data'][0]['sesi'] ?? null
            );
            self::assertSame(
                'M-101',
                $filteredData['data'][0]['kamar'] ?? null
            );
        } finally {
            $this->cleanupTestData(
                [$fasil->id, $residentA1->id, $residentA2->id, $residentB1->id],
                [$buildingA->id, $buildingB->id],
                [$roomA1->id, $roomA2->id, $roomB1->id]
            );
        }
    }

    /**
     * Memastikan fasilitator dapat melihat detail presensi penghuni
     * yang berada dalam gedung binaannya.
     */
    public function testMonitoringDetailAllowsOwnBuildingData(): void
    {
        $users = $this->fetchTable('Users');
        $buildings = $this->fetchTable('Gedungs');
        $rooms = $this->fetchTable('Kamars');
        $presensis = $this->fetchTable('Presensis');

        [$fasil, $token] = $this->createUserWithToken($users, 'fasil');
        $building = $this->createBuilding($buildings, 'Gedung Detail Fasil');

        $fasil->gedung_id = $building->id;
        $fasil->lantai = 1;
        self::assertNotFalse($users->save($fasil));

        $room = $this->createRoom($rooms, $building->id, 'D-101', 1);
        [$resident] = $this->createUserWithToken($users, 'penghuni');

        $resident->nama = 'Penghuni Detail';
        $resident->kamar_id = $room->id;
        self::assertNotFalse($users->save($resident));

        $today = (new \DateTimeImmutable(
            'now',
            new \DateTimeZone('Asia/Jakarta')
        ))->format('Y-m-d');

        $presensi = $this->createPresensi(
            $presensis,
            $resident->id,
            $today,
            'subuh',
            'hadir'
        );

        try {
            $this->authorize($token);
            $this->get('/api/presensis/monitoring/' . $presensi->id);

            $this->assertResponseCode(200);

            $payload = json_decode((string)$this->_response->getBody(), true);
            $data = $payload['data'] ?? [];

            self::assertSame($resident->id, $data['user_id'] ?? null);
            self::assertSame('Penghuni Detail', $data['nama'] ?? null);
            self::assertSame('D-101', $data['kamar'] ?? null);
            self::assertSame('hadir', $data['status'] ?? null);
        } finally {
            $this->cleanupTestData(
                [$fasil->id, $resident->id],
                [$building->id],
                [$room->id]
            );
        }
    }

    /**
     * Memastikan fasilitator tidak dapat melihat detail presensi
     * penghuni yang berada di luar gedung binaannya.
     */
    public function testMonitoringDetailRejectsOtherBuildingData(): void
    {
        $users = $this->fetchTable('Users');
        $buildings = $this->fetchTable('Gedungs');
        $rooms = $this->fetchTable('Kamars');
        $presensis = $this->fetchTable('Presensis');

        [$fasil, $token] = $this->createUserWithToken($users, 'fasil');

        $buildingA = $this->createBuilding($buildings, 'Gedung Fasil A');
        $buildingB = $this->createBuilding($buildings, 'Gedung Fasil B');

        $fasil->gedung_id = $buildingA->id;
        $fasil->lantai = 1;
        self::assertNotFalse($users->save($fasil));

        $roomB = $this->createRoom($rooms, $buildingB->id, 'X-101', 1);
        [$resident] = $this->createUserWithToken($users, 'penghuni');

        $resident->kamar_id = $roomB->id;
        self::assertNotFalse($users->save($resident));

        $today = (new \DateTimeImmutable(
            'now',
            new \DateTimeZone('Asia/Jakarta')
        ))->format('Y-m-d');

        $presensi = $this->createPresensi(
            $presensis,
            $resident->id,
            $today,
            'subuh',
            'hadir'
        );

        try {
            $this->authorize($token);
            $this->get('/api/presensis/monitoring/' . $presensi->id);

            $this->assertResponseCode(403);
        } finally {
            $this->cleanupTestData(
                [$fasil->id, $resident->id],
                [$buildingA->id, $buildingB->id],
                [$roomB->id]
            );
        }
    }

    /**
     * Memastikan endpoint detail memberikan HTTP 404
     * apabila ID presensi tidak ditemukan.
     */
    public function testMonitoringDetailReturnsNotFoundForMissingRecord(): void
    {
        $users = $this->fetchTable('Users');
        [$fasil, $token] = $this->createUserWithToken($users, 'fasil');

        try {
            $this->authorize($token);
            $this->get('/api/presensis/monitoring/999999999');

            $this->assertResponseCode(404);
        } finally {
            $this->cleanupTestData([$fasil->id]);
        }
    }

    /**
     * Membuat pengguna beserta token autentikasi.
     *
     * @return array{0: \App\Model\Entity\User, 1: string}
     */
    private function createUserWithToken(
        $users,
        string $role = 'penghuni',
        string $expiry = '+1 hour'
    ): array {
        $timezone = new \DateTimeZone(date_default_timezone_get());
        $now = new \DateTimeImmutable('now', $timezone);
        $nowString = $now->format('Y-m-d H:i:s');

        $user = $users->newEntity([
            'nama' => 'Monitoring Test',
            'nim' => 'MT-' . bin2hex(random_bytes(5)),
            'jekel' => 'L',
            'email' => bin2hex(random_bytes(5)) . '@example.test',
            'password' => password_hash('test-password', PASSWORD_DEFAULT),
            'role' => $role,
            'created_at' => $nowString,
            'updated_at' => $nowString,
        ]);

        self::assertNotFalse($users->save($user));

        $token = bin2hex(random_bytes(32));
        $expiresAt = $now->modify($expiry);

        $tokenRecord = $this->fetchTable('AuthTokens')->newEntity([
            'user_id' => $user->id,
            'token_hash' => hash('sha256', $token),
            'expires_at' => $expiresAt->format('Y-m-d H:i:s'),
            'created_at' => $nowString,
        ]);

        self::assertNotFalse(
            $this->fetchTable('AuthTokens')->save($tokenRecord)
        );

        return [$user, $token];
    }

    /**
     * Membuat data gedung untuk pengujian.
     */
    private function createBuilding($buildings, string $name)
    {
        $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');

        $building = $buildings->newEntity([
            'nama' => $name,
            'radius_meter' => 100,
            'geofence_geojson' => json_encode([
                'type' => 'Polygon',
                'coordinates' => [[
                    [100.45, -0.92],
                    [100.46, -0.92],
                    [100.46, -0.91],
                    [100.45, -0.91],
                    [100.45, -0.92],
                ]],
            ], JSON_THROW_ON_ERROR),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $building->is_active = true;

        self::assertNotFalse($buildings->save($building));

        return $building;
    }

    /**
     * Membuat data kamar untuk pengujian.
     */
    private function createRoom(
        $rooms,
        int $buildingId,
        string $roomNumber,
        int $floor
    ) {
        $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');

        $room = $rooms->newEntity([
            'gedung_id' => $buildingId,
            'nomor_kamar' => $roomNumber,
            'lantai' => $floor,
            'kapasitas' => 4,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        self::assertNotFalse($rooms->save($room));

        return $room;
    }

    /**
     * Membuat catatan presensi untuk pengujian.
     */
    private function createPresensi(
        $presensis,
        int $userId,
        string $date,
        string $session,
        string $status
    ) {
        $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');

        $presensi = $presensis->newEntity([
            'user_id' => $userId,
            'tanggal' => $date,
            'waktu' => $session === 'subuh' ? '04:45:00' : '18:45:00',
            'sesi' => $session,
            'status' => $status,
            'lat' => '-0.91450000',
            'long' => '100.45950000',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        self::assertNotFalse($presensis->save($presensi));

        return $presensi;
    }

    /**
     * Membersihkan data pengujian agar tidak mengganggu data lain.
     *
     * @param array<int> $userIds
     * @param array<int> $buildingIds
     * @param array<int> $roomIds
     */
    private function cleanupTestData(
        array $userIds,
        array $buildingIds = [],
        array $roomIds = []
    ): void {
        if (!empty($userIds)) {
            $this->fetchTable('Presensis')->deleteAll([
                'user_id IN' => $userIds,
            ]);

            $this->fetchTable('Izins')->deleteAll([
                'user_id IN' => $userIds,
            ]);

            $this->fetchTable('AuthTokens')->deleteAll([
                'user_id IN' => $userIds,
            ]);

            $users = $this->fetchTable('Users');
            $users->updateAll(
                ['kamar_id' => null, 'gedung_id' => null],
                ['id IN' => $userIds]
            );
            $users->deleteAll(['id IN' => $userIds]);
        }

        if (!empty($roomIds)) {
            $this->fetchTable('Kamars')->deleteAll([
                'id IN' => $roomIds,
            ]);
        }

        if (!empty($buildingIds)) {
            $this->fetchTable('Gedungs')->deleteAll([
                'id IN' => $buildingIds,
            ]);
        }
    }

    /**
     * Mengatur token Bearer untuk request pengujian.
     */
    private function authorize(string $token): void
    {
        $this->configRequest([
            'headers' => [
                'Authorization' => 'Bearer ' . $token,
            ],
        ]);
    }
}