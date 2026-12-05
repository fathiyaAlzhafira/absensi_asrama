<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller\Api;

use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;

class FasilDashboardTest extends TestCase
{
    use IntegrationTestTrait;

    public function testFasilDashboardRequiresAuthentication(): void
    {
        $this->get('/api/presensis/fasil-dashboard');
        $this->assertResponseCode(401);

        $payload = json_decode((string)$this->_response->getBody(), true);
        self::assertSame('error', $payload['status'] ?? null);

        $this->configRequest([
            'headers' => [
                'Authorization' => 'Bearer ' . base64_encode('4:user@example.test:1'),
            ],
        ]);

        $this->get('/api/presensis/fasil-dashboard');
        $this->assertResponseCode(401);
    }

    public function testFasilDashboardRejectsExpiredToken(): void
    {
        $userIds = [];

        try {
            $users = $this->fetchTable('Users');
            [$fasil, $token] = $this->createUserWithToken(
                $users,
                'fasil',
                '-1 hour'
            );

            $userIds[] = (int)$fasil->id;

            $this->authorize($token);
            $this->get('/api/presensis/fasil-dashboard');

            $this->assertResponseCode(401);

            $payload = json_decode((string)$this->_response->getBody(), true);
            self::assertSame('error', $payload['status'] ?? null);
        } finally {
            $this->cleanupRecords($userIds, [], []);
        }
    }

    public function testFasilDashboardRejectsNonFasilRoles(): void
    {
        $userIds = [];

        try {
            $users = $this->fetchTable('Users');

            [$resident, $residentToken] = $this->createUserWithToken(
                $users,
                'penghuni'
            );
            $userIds[] = (int)$resident->id;

            [$admin, $adminToken] = $this->createUserWithToken(
                $users,
                'admin'
            );
            $userIds[] = (int)$admin->id;

            $this->authorize($residentToken);
            $this->get('/api/presensis/fasil-dashboard');

            $this->assertResponseCode(403);

            $residentPayload = json_decode(
                (string)$this->_response->getBody(),
                true
            );
            self::assertSame('error', $residentPayload['status'] ?? null);

            $this->authorize($adminToken);
            $this->get('/api/presensis/fasil-dashboard');

            $this->assertResponseCode(403);

            $adminPayload = json_decode(
                (string)$this->_response->getBody(),
                true
            );
            self::assertSame('error', $adminPayload['status'] ?? null);
        } finally {
            $this->cleanupRecords($userIds, [], []);
        }
    }

    public function testFasilDashboardRejectsUnassignedFasil(): void
    {
        $userIds = [];

        try {
            $users = $this->fetchTable('Users');
            [$fasil, $token] = $this->createUserWithToken($users, 'fasil');

            $userIds[] = (int)$fasil->id;

            $this->authorize($token);
            $this->get('/api/presensis/fasil-dashboard');

            $this->assertResponseCode(403);

            $payload = json_decode((string)$this->_response->getBody(), true);
            self::assertSame('error', $payload['status'] ?? null);
        } finally {
            $this->cleanupRecords($userIds, [], []);
        }
    }

    public function testFasilDashboardReturnsEmptyStatsWhenBuildingHasNoResidents(): void
    {
        $userIds = [];
        $roomIds = [];
        $buildingIds = [];

        try {
            $tz = new \DateTimeZone('Asia/Jakarta');
            $now = new \DateTimeImmutable('now', $tz);
            $todayStr = $now->format('Y-m-d');
            $dbNow = $now->format('Y-m-d H:i:s');

            $users = $this->fetchTable('Users');

            [$fasil, $token] = $this->createUserWithToken($users, 'fasil');
            $userIds[] = (int)$fasil->id;

            $building = $this->createBuilding(
                'Asrama Kosong ' . bin2hex(random_bytes(3)),
                $dbNow
            );
            $buildingIds[] = (int)$building->id;

            $room = $this->createRoom(
                (int)$building->id,
                'K-101',
                1,
                4,
                $dbNow
            );
            $roomIds[] = (int)$room->id;

            $fasil->gedung_id = $building->id;
            self::assertNotFalse($users->save($fasil));

            $this->authorize($token);
            $this->get('/api/presensis/fasil-dashboard');

            $this->assertResponseCode(
                200,
                (string)$this->_response->getBody()
            );

            $payload = json_decode(
                (string)$this->_response->getBody(),
                true
            );
            $data = $payload['data'] ?? [];

            self::assertSame('success', $payload['status'] ?? null);
            self::assertSame(
                (int)$building->id,
                $data['gedung']['id'] ?? null
            );
            self::assertSame(
                $building->nama,
                $data['gedung']['nama'] ?? null
            );
            self::assertSame(1, $data['gedung']['total_kamar'] ?? null);
            self::assertSame($todayStr, $data['tanggal'] ?? null);

            self::assertSame(
                0,
                $data['ringkasan']['total_penghuni'] ?? null
            );
            self::assertSame(
                1,
                $data['ringkasan']['total_kamar'] ?? null
            );
            self::assertSame(
                0,
                $data['ringkasan']['total_hadir_hari_ini'] ?? null
            );
            self::assertSame(
                0,
                $data['ringkasan']['total_belum_hari_ini'] ?? null
            );
            self::assertSame(
                0,
                $data['ringkasan']['total_izin_hari_ini'] ?? null
            );
            self::assertSame(
                0.0,
                (float)($data['ringkasan']['persentase_kehadiran'] ?? -1)
            );
            self::assertSame(
                0,
                $data['ringkasan']['total_izin_pending'] ?? null
            );

            self::assertSame(0, $data['subuh']['hadir'] ?? null);
            self::assertSame(0, $data['subuh']['terlambat'] ?? null);
            self::assertSame(0, $data['subuh']['izin'] ?? null);
            self::assertSame(0, $data['subuh']['belum_presensi'] ?? null);
            self::assertSame(
                0.0,
                (float)($data['subuh']['persentase'] ?? -1)
            );

            self::assertSame(0, $data['malam']['hadir'] ?? null);
            self::assertSame(0, $data['malam']['terlambat'] ?? null);
            self::assertSame(0, $data['malam']['izin'] ?? null);
            self::assertSame(0, $data['malam']['belum_presensi'] ?? null);
            self::assertSame(
                0.0,
                (float)($data['malam']['persentase'] ?? -1)
            );

            self::assertSame([], $data['pending_permits'] ?? null);
        } finally {
            $this->cleanupRecords($userIds, $roomIds, $buildingIds);
        }
    }

    public function testFasilDashboardAggregatesStatsAndScopesByBuilding(): void
    {
        $userIds = [];
        $roomIds = [];
        $buildingIds = [];

        try {
            $tz = new \DateTimeZone('Asia/Jakarta');
            $now = new \DateTimeImmutable('now', $tz);
            $todayStr = $now->format('Y-m-d');
            $dbNow = $now->format('Y-m-d H:i:s');

            $users = $this->fetchTable('Users');
            $presensis = $this->fetchTable('Presensis');
            $izins = $this->fetchTable('Izins');

            [$fasilA, $tokenA] = $this->createUserWithToken(
                $users,
                'fasil'
            );
            $userIds[] = (int)$fasilA->id;

            [$resA1] = $this->createUserWithToken($users, 'penghuni');
            $userIds[] = (int)$resA1->id;

            [$resA2] = $this->createUserWithToken($users, 'penghuni');
            $userIds[] = (int)$resA2->id;

            [$resA3] = $this->createUserWithToken($users, 'penghuni');
            $userIds[] = (int)$resA3->id;

            [$resA4Floor2] = $this->createUserWithToken(
                $users,
                'penghuni'
            );
            $userIds[] = (int)$resA4Floor2->id;

            [$resB1] = $this->createUserWithToken($users, 'penghuni');
            $userIds[] = (int)$resB1->id;

            $buildingA = $this->createBuilding(
                'Asrama Scope A ' . bin2hex(random_bytes(3)),
                $dbNow
            );
            $buildingIds[] = (int)$buildingA->id;

            $buildingB = $this->createBuilding(
                'Asrama Scope B ' . bin2hex(random_bytes(3)),
                $dbNow
            );
            $buildingIds[] = (int)$buildingB->id;

            $roomA1 = $this->createRoom(
                (int)$buildingA->id,
                'A-101',
                1,
                4,
                $dbNow
            );
            $roomIds[] = (int)$roomA1->id;

            $roomA2 = $this->createRoom(
                (int)$buildingA->id,
                'A-201',
                2,
                4,
                $dbNow
            );
            $roomIds[] = (int)$roomA2->id;

            $roomB1 = $this->createRoom(
                (int)$buildingB->id,
                'B-101',
                1,
                4,
                $dbNow
            );
            $roomIds[] = (int)$roomB1->id;

            // Fasil A hanya membina Gedung A Lantai 1.
            $fasilA->gedung_id = $buildingA->id;
            $fasilA->lantai = 1;
            self::assertNotFalse($users->save($fasilA));

            // Tiga penghuni di Gedung A Lantai 1.
            $resA1->kamar_id = $roomA1->id;
            $resA1->gedung_id = $buildingA->id;
            $resA1->lantai = 1;
            self::assertNotFalse($users->save($resA1));

            $resA2->kamar_id = $roomA1->id;
            $resA2->gedung_id = $buildingA->id;
            $resA2->lantai = 1;
            self::assertNotFalse($users->save($resA2));

            $resA3->kamar_id = $roomA1->id;
            $resA3->gedung_id = $buildingA->id;
            $resA3->lantai = 1;
            self::assertNotFalse($users->save($resA3));

            // Penghuni Gedung A Lantai 2 harus tersaring.
            $resA4Floor2->kamar_id = $roomA2->id;
            $resA4Floor2->gedung_id = $buildingA->id;
            $resA4Floor2->lantai = 2;
            self::assertNotFalse($users->save($resA4Floor2));

            // Penghuni Gedung B harus tersaring.
            $resB1->kamar_id = $roomB1->id;
            $resB1->gedung_id = $buildingB->id;
            $resB1->lantai = 1;
            self::assertNotFalse($users->save($resB1));

            // resA1: hadir Subuh dan Malam.
            $presensis->saveOrFail($presensis->newEntity([
                'user_id' => $resA1->id,
                'tanggal' => $todayStr,
                'waktu' => '04:30:00',
                'sesi' => 'subuh',
                'status' => 'hadir',
                'created_at' => $dbNow,
                'updated_at' => $dbNow,
            ]));

            $presensis->saveOrFail($presensis->newEntity([
                'user_id' => $resA1->id,
                'tanggal' => $todayStr,
                'waktu' => '18:30:00',
                'sesi' => 'malam',
                'status' => 'hadir',
                'created_at' => $dbNow,
                'updated_at' => $dbNow,
            ]));

            // resA2: terlambat Subuh.
            $presensis->saveOrFail($presensis->newEntity([
                'user_id' => $resA2->id,
                'tanggal' => $todayStr,
                'waktu' => '05:50:00',
                'sesi' => 'subuh',
                'status' => 'terlambat',
                'created_at' => $dbNow,
                'updated_at' => $dbNow,
            ]));

            // Presensi penghuni di luar cakupan fasil.
            $presensis->saveOrFail($presensis->newEntity([
                'user_id' => $resA4Floor2->id,
                'tanggal' => $todayStr,
                'waktu' => '04:40:00',
                'sesi' => 'subuh',
                'status' => 'hadir',
                'created_at' => $dbNow,
                'updated_at' => $dbNow,
            ]));

            $presensis->saveOrFail($presensis->newEntity([
                'user_id' => $resB1->id,
                'tanggal' => $todayStr,
                'waktu' => '04:40:00',
                'sesi' => 'subuh',
                'status' => 'hadir',
                'created_at' => $dbNow,
                'updated_at' => $dbNow,
            ]));

            // Satu izin disetujui yang aktif hari ini untuk resA3.
            $izins->saveOrFail($izins->newEntity([
                'user_id' => $resA3->id,
                'jenis_izin' => 'sakit',
                'sesi' => 'semua',
                'tanggal_mulai' => $todayStr,
                'tanggal_selesai' => $todayStr,
                'keterangan' => 'Sakit demam',
                'bukti_file' => 'uploads/izin/test-sakit.jpg',
                'status' => 'disetujui',
                'created_at' => $dbNow,
                'updated_at' => $dbNow,
            ]));

            // Enam izin pending untuk menguji jumlah dan batas lima data.
            for ($i = 1; $i <= 6; $i++) {
                $createdStr = sprintf(
                    '%s 08:0%d:00',
                    $todayStr,
                    $i
                );

                $izins->saveOrFail($izins->newEntity([
                    'user_id' => $resA3->id,
                    'jenis_izin' => 'pulang_kampung',
                    'sesi' => 'semua',
                    'tanggal_mulai' => $todayStr,
                    'tanggal_selesai' => $todayStr,
                    'keterangan' => 'Pending izin #' . $i,
                    'bukti_file' => 'uploads/izin/test-pending-' . $i . '.jpg',
                    'status' => 'pending',
                    'created_at' => $createdStr,
                    'updated_at' => $createdStr,
                ]));
            }

            // Izin pending penghuni di luar cakupan fasil.
            $izins->saveOrFail($izins->newEntity([
                'user_id' => $resA4Floor2->id,
                'jenis_izin' => 'sakit',
                'sesi' => 'semua',
                'tanggal_mulai' => $todayStr,
                'tanggal_selesai' => $todayStr,
                'keterangan' => 'Izin lantai 2',
                'bukti_file' => 'uploads/izin/test-lt2.jpg',
                'status' => 'pending',
                'created_at' => $dbNow,
                'updated_at' => $dbNow,
            ]));

            $izins->saveOrFail($izins->newEntity([
                'user_id' => $resB1->id,
                'jenis_izin' => 'sakit',
                'sesi' => 'semua',
                'tanggal_mulai' => $todayStr,
                'tanggal_selesai' => $todayStr,
                'keterangan' => 'Izin gedung B',
                'bukti_file' => 'uploads/izin/test-gb.jpg',
                'status' => 'pending',
                'created_at' => $dbNow,
                'updated_at' => $dbNow,
            ]));

            $this->authorize($tokenA);
            $this->get('/api/presensis/fasil-dashboard');

            $this->assertResponseCode(
                200,
                (string)$this->_response->getBody()
            );

            $payload = json_decode(
                (string)$this->_response->getBody(),
                true
            );
            $data = $payload['data'] ?? [];

            self::assertSame('success', $payload['status'] ?? null);
            self::assertSame(
                (int)$buildingA->id,
                $data['gedung']['id'] ?? null
            );
            self::assertSame(1, $data['gedung']['total_kamar'] ?? null);
            self::assertSame($todayStr, $data['tanggal'] ?? null);

            self::assertSame(
                3,
                $data['ringkasan']['total_penghuni'] ?? null
            );
            self::assertSame(
                1,
                $data['ringkasan']['total_kamar'] ?? null
            );
            self::assertSame(
                2,
                $data['ringkasan']['total_hadir_hari_ini'] ?? null
            );
            self::assertSame(
                1,
                $data['ringkasan']['total_izin_hari_ini'] ?? null
            );
            self::assertSame(
                0,
                $data['ringkasan']['total_belum_hari_ini'] ?? null
            );
            self::assertSame(
                66.7,
                (float)($data['ringkasan']['persentase_kehadiran'] ?? -1)
            );
            self::assertSame(
                6,
                $data['ringkasan']['total_izin_pending'] ?? null
            );

            self::assertSame(2, $data['subuh']['hadir'] ?? null);
            self::assertSame(1, $data['subuh']['terlambat'] ?? null);
            self::assertSame(1, $data['subuh']['izin'] ?? null);
            self::assertSame(0, $data['subuh']['belum_presensi'] ?? null);
            self::assertSame(
                66.7,
                (float)($data['subuh']['persentase'] ?? -1)
            );

            self::assertSame(1, $data['malam']['hadir'] ?? null);
            self::assertSame(0, $data['malam']['terlambat'] ?? null);
            self::assertSame(1, $data['malam']['izin'] ?? null);
            self::assertSame(1, $data['malam']['belum_presensi'] ?? null);
            self::assertSame(
                33.3,
                (float)($data['malam']['persentase'] ?? -1)
            );

            self::assertCount(5, $data['pending_permits'] ?? []);
            self::assertSame(
                'Pending izin #1',
                $data['pending_permits'][0]['alasan'] ?? null
            );
            self::assertSame(
                'A-101',
                $data['pending_permits'][0]['kamar'] ?? null
            );
        } finally {
            $this->cleanupRecords($userIds, $roomIds, $buildingIds);
        }
    }

    public function testFasilDashboardResolvesBuildingViaGedungsIdUserFallback(): void
    {
        $userIds = [];
        $roomIds = [];
        $buildingIds = [];

        try {
            $tz = new \DateTimeZone('Asia/Jakarta');
            $now = new \DateTimeImmutable('now', $tz);
            $todayStr = $now->format('Y-m-d');
            $dbNow = $now->format('Y-m-d H:i:s');

            $users = $this->fetchTable('Users');
            $presensis = $this->fetchTable('Presensis');

            [$fasil, $token] = $this->createUserWithToken(
                $users,
                'fasil'
            );
            $userIds[] = (int)$fasil->id;

            [$resident] = $this->createUserWithToken(
                $users,
                'penghuni'
            );
            $userIds[] = (int)$resident->id;

            // Fasil hanya terdaftar melalui gedungs.id_user.
            $building = $this->createBuilding(
                'Asrama Fallback ' . bin2hex(random_bytes(3)),
                $dbNow,
                (int)$fasil->id
            );
            $buildingIds[] = (int)$building->id;

            $roomFloor1 = $this->createRoom(
                (int)$building->id,
                'F-101',
                1,
                4,
                $dbNow
            );
            $roomIds[] = (int)$roomFloor1->id;

            $roomFloor2 = $this->createRoom(
                (int)$building->id,
                'F-201',
                2,
                4,
                $dbNow
            );
            $roomIds[] = (int)$roomFloor2->id;

            $resident->kamar_id = $roomFloor2->id;
            $resident->gedung_id = $building->id;
            $resident->lantai = 2;
            self::assertNotFalse($users->save($resident));

            $presensis->saveOrFail($presensis->newEntity([
                'user_id' => $resident->id,
                'tanggal' => $todayStr,
                'waktu' => '04:50:00',
                'sesi' => 'subuh',
                'status' => 'hadir',
                'created_at' => $dbNow,
                'updated_at' => $dbNow,
            ]));

            $this->authorize($token);
            $this->get('/api/presensis/fasil-dashboard');

            $this->assertResponseCode(
                200,
                (string)$this->_response->getBody()
            );

            $payload = json_decode(
                (string)$this->_response->getBody(),
                true
            );
            $data = $payload['data'] ?? [];

            self::assertSame('success', $payload['status'] ?? null);
            self::assertSame(
                (int)$building->id,
                $data['gedung']['id'] ?? null
            );
            self::assertSame(
                $building->nama,
                $data['gedung']['nama'] ?? null
            );
            self::assertSame(2, $data['gedung']['total_kamar'] ?? null);
            self::assertSame(
                1,
                $data['ringkasan']['total_penghuni'] ?? null
            );
            self::assertSame(
                1,
                $data['ringkasan']['total_hadir_hari_ini'] ?? null
            );
            self::assertSame(
                100.0,
                (float)($data['ringkasan']['persentase_kehadiran'] ?? -1)
            );
        } finally {
            $this->cleanupRecords($userIds, $roomIds, $buildingIds);
        }
    }

    /**
     * Membuat pengguna beserta token autentikasi untuk kebutuhan pengujian.
     *
     * @param \App\Model\Table\UsersTable $users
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
            'nama' => 'Dashboard Test ' . ucfirst($role),
            'nim' => 'FD-' . bin2hex(random_bytes(5)),
            'jekel' => 'L',
            'email' => bin2hex(random_bytes(5)) . '@example.test',
            'password' => password_hash('test-password', PASSWORD_DEFAULT),
            'role' => $role,
            'created_at' => $nowString,
            'updated_at' => $nowString,
        ]);

        self::assertNotFalse($users->save($user));

        try {
            $token = bin2hex(random_bytes(32));

            $expiryDate = new \DateTimeImmutable($expiry, $timezone);

            $tokenRecord = $this->fetchTable('AuthTokens')->newEntity([
                'user_id' => $user->id,
                'token_hash' => hash('sha256', $token),
                'expires_at' => $expiryDate->format('Y-m-d H:i:s'),
                'created_at' => $nowString,
            ]);

            self::assertNotFalse(
                $this->fetchTable('AuthTokens')->save($tokenRecord)
            );

            return [$user, $token];
        } catch (\Throwable $exception) {
    // Bersihkan token jika sempat tersimpan.
    $this->fetchTable('AuthTokens')->deleteAll([
        'user_id' => $user->id,
    ]);

    // Bersihkan pengguna yang sudah dibuat.
    $users->delete($user);

    throw $exception;
}
    }

    /**
     * Membuat data gedung untuk pengujian.
     */
    private function createBuilding(
        string $nama,
        string $timestamp,
        ?int $idUser = null
    ) {
        $buildings = $this->fetchTable('Gedungs');

        $geometry = [
            'type' => 'Polygon',
            'coordinates' => [[
                [100.45, -0.92],
                [100.46, -0.92],
                [100.46, -0.91],
                [100.45, -0.91],
                [100.45, -0.92],
            ]],
        ];

        $building = $buildings->newEntity([
            'nama' => $nama,
            'id_user' => $idUser,
            'radius_meter' => 100,
            'geofence_geojson' => json_encode(
                $geometry,
                JSON_THROW_ON_ERROR
            ),
            'created_at' => $timestamp,
            'updated_at' => $timestamp,
        ]);

        $building->is_active = true;

        self::assertNotFalse($buildings->save($building));

        return $building;
    }

    /**
     * Membuat data kamar untuk pengujian.
     */
    private function createRoom(
        int $gedungId,
        string $nomorKamar,
        int $lantai,
        int $kapasitas,
        string $timestamp
    ) {
        $rooms = $this->fetchTable('Kamars');

        $room = $rooms->newEntity([
            'gedung_id' => $gedungId,
            'nomor_kamar' => $nomorKamar,
            'lantai' => $lantai,
            'kapasitas' => $kapasitas,
            'created_at' => $timestamp,
            'updated_at' => $timestamp,
        ]);

        self::assertNotFalse($rooms->save($room));

        return $room;
    }

    /**
     * Membersihkan seluruh data yang dibuat oleh satu test.
     *
     * Urutan:
     * 1. Hapus presensi dan izin.
     * 2. Hapus token autentikasi.
     * 3. Kosongkan relasi pengguna ke kamar dan gedung.
     * 4. Hapus kamar.
     * 5. Hapus gedung.
     * 6. Hapus pengguna.
     *
     * @param array<int> $userIds
     * @param array<int> $roomIds
     * @param array<int> $buildingIds
     */
    private function cleanupRecords(
        array $userIds,
        array $roomIds,
        array $buildingIds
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

            // Lepaskan foreign key dari pengguna ke kamar/gedung.
            // Ini dilakukan sebelum kamar dan gedung dihapus.
            $this->fetchTable('Users')->updateAll(
                [
                    'kamar_id' => null,
                    'gedung_id' => null,
                ],
                [
                    'id IN' => $userIds,
                ]
            );
        }

        if (!empty($roomIds)) {
            $this->fetchTable('Kamars')->deleteAll([
                'id IN' => $roomIds,
            ]);
        }

        // Gedung dihapus sebelum pengguna karena gedungs.id_user
        // mungkin menjadi foreign key yang mengarah ke Users.id.
        if (!empty($buildingIds)) {
            $this->fetchTable('Gedungs')->deleteAll([
                'id IN' => $buildingIds,
            ]);
        }

        if (!empty($userIds)) {
            $this->fetchTable('Users')->deleteAll([
                'id IN' => $userIds,
            ]);
        }
    }

    /**
     * Mengatur token Bearer untuk request API.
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