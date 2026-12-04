<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller\Api;

use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;

class PresensisControllerTest extends TestCase
{
    use IntegrationTestTrait;

    public function testExpiredBearerTokenDoesNotAuthenticate(): void
    {
        $users = $this->fetchTable('Users');
        [$user, $token] = $this->createUserWithToken($users, 'penghuni', '-1 hour');

        try {
            $this->authorize($token);
            $this->get('/api/presensis/my-history');

            $this->assertResponseCode(401);
        } finally {
            $this->fetchTable('AuthTokens')->deleteAll(['user_id' => $user->id]);
            $users->delete($user);
        }
    }

    public function testAttendanceRejectsResidentWithoutAssignment(): void
    {
        $users = $this->fetchTable('Users');
        [$user, $token] = $this->createUserWithToken($users);

        try {
            $this->authorize($token);
            $this->post('/api/presensis', []);

            $this->assertResponseCode(422);
        } finally {
            $this->fetchTable('AuthTokens')->deleteAll(['user_id' => $user->id]);
            $users->delete($user);
        }
    }

    public function testAttendanceRejectsInactiveAssignedBuilding(): void
    {
        $users = $this->fetchTable('Users');
        [$user, $token] = $this->createUserWithToken($users);
        $buildings = $this->fetchTable('Gedungs');
        $rooms = $this->fetchTable('Kamars');
        $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');

        $building = $buildings->newEntity([
            'nama' => 'Inactive test building',
            'radius_meter' => 100,
            'geofence_geojson' => json_encode([
                'type' => 'Polygon',
                'coordinates' => [[[0, 0], [1, 0], [1, 1], [0, 1], [0, 0]]],
            ]),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $building->is_active = false;
        self::assertNotFalse($buildings->save($building));

        $room = $rooms->newEntity([
            'gedung_id' => $building->id,
            'nomor_kamar' => 'T-1',
            'lantai' => 1,
            'kapasitas' => 4,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        self::assertNotFalse($rooms->save($room));
        $user->kamar_id = $room->id;
        self::assertNotFalse($users->save($user));

        try {
            $this->authorize($token);
            $this->post('/api/presensis', []);

            $this->assertResponseCode(422);
        } finally {
            $this->fetchTable('AuthTokens')->deleteAll(['user_id' => $user->id]);
            $users->delete($user);
            $rooms->delete($room);
            $buildings->delete($building);
        }
    }

    public function testAttendanceValidationAndSuccessfulCameraCheckIn(): void
    {
        $tz = new \DateTimeZone('Asia/Jakarta');
        $now = new \DateTimeImmutable('now', $tz);
        $todayStr = $now->format('Y-m-d');
        $dbNow = $now->format('Y-m-d H:i:s');
        $minutes = ((int)$now->format('G') * 60) + (int)$now->format('i');

        if ($minutes < 1260) {
            $activeSession = 'subuh';
            $inactiveSession = 'malam';
            $subuhStartMin = max(0, $minutes - 30);
            $subuhEndMin = min(1319, $minutes + 60);
            $malamStartMin = 22 * 60 + 30;
            $malamEndMin = 23 * 60 + 59;
        } else {
            $activeSession = 'malam';
            $inactiveSession = 'subuh';
            $subuhStartMin = 4 * 60;
            $subuhEndMin = 6 * 60;
            $malamStartMin = max(1200, $minutes - 30);
            $malamEndMin = 23 * 60 + 59;
        }

        $fmtTime = static fn(int $totalMinutes): string => sprintf(
            '%02d:%02d:00',
            (int)floor($totalMinutes / 60),
            $totalMinutes % 60
        );

        $schedulesTable = $this->fetchTable('PengaturanPresensi');
        $previousSchedules = $schedulesTable->find()->all()->toArray();
        $schedulesTable->deleteAll([]);
        $schedule = $schedulesTable->newEntity([
            'jam_subuh_mulai' => $fmtTime($subuhStartMin),
            'jam_subuh_selesai' => $fmtTime($subuhEndMin),
            'jam_malam_mulai' => $fmtTime($malamStartMin),
            'jam_malam_selesai' => $fmtTime($malamEndMin),
            'lat_default' => '-0.91420000',
            'long_default' => '100.46190000',
            'radius_default_meter' => 100,
            'created_at' => $dbNow,
            'updated_at' => $dbNow,
        ]);
        self::assertNotFalse($schedulesTable->save($schedule));

        $users = $this->fetchTable('Users');
        $buildings = $this->fetchTable('Gedungs');
        $rooms = $this->fetchTable('Kamars');
        $izins = $this->fetchTable('Izins');
        $presensis = $this->fetchTable('Presensis');

        [$user, $token] = $this->createUserWithToken($users);
        $geometry = [
            'type' => 'Polygon',
            'coordinates' => [[
                [100.4590, -0.9150],
                [100.4600, -0.9150],
                [100.4600, -0.9140],
                [100.4590, -0.9140],
                [100.4590, -0.9150],
            ]],
        ];

        $building = $buildings->newEntity([
            'nama' => 'Asrama CheckIn Test',
            'radius_meter' => 100,
            'geofence_geojson' => json_encode($geometry, JSON_THROW_ON_ERROR),
            'created_at' => $dbNow,
            'updated_at' => $dbNow,
        ]);
        $building->is_active = true;
        self::assertNotFalse($buildings->save($building));

        $room = $rooms->newEntity([
            'gedung_id' => $building->id,
            'nomor_kamar' => 'C-101',
            'lantai' => 1,
            'kapasitas' => 4,
            'created_at' => $dbNow,
            'updated_at' => $dbNow,
        ]);
        self::assertNotFalse($rooms->save($room));

        $user->kamar_id = $room->id;
        $user->gedung_id = $building->id;
        $user->lantai = 1;
        self::assertNotFalse($users->save($user));

        $uploadedPhotoName = null;
        try {
            $validPhoto = $this->validJpegDataUri();

            // 1. Menolak sesi yang sedang tidak aktif
            $this->authorize($token);
            $this->post('/api/presensis', [
                'sesi' => $inactiveSession,
                'lat' => -0.9145,
                'long' => 100.4595,
                'foto_wajah' => $validPhoto,
            ]);
            $this->assertResponseCode(422);

            // 2. Menolak koordinat GPS di luar area gedung + toleransi 35 meter
            $this->authorize($token);
            $this->post('/api/presensis', [
                'sesi' => $activeSession,
                'lat' => -0.9200,
                'long' => 100.4700,
                'foto_wajah' => $validPhoto,
            ]);
            $this->assertResponseCode(422);

            // 3. Menolak foto non-JPEG meski memakai prefix data URL JPEG
            $this->authorize($token);
            $this->post('/api/presensis', [
                'sesi' => $activeSession,
                'lat' => -0.9145,
                'long' => 100.4595,
                'foto_wajah' => 'data:image/jpeg;base64,' . base64_encode('bukan-gambar-jpeg'),
            ]);
            $this->assertResponseCode(422);

            // 4. Membuat izin pending di sesi aktif; saat presensi berhasil, izin pending otomatis terhapus
            $pendingIzin = $izins->newEntity([
                'user_id' => $user->id,
                'jenis_izin' => 'pulang_kampung',
                'sesi' => $activeSession,
                'tanggal_mulai' => $todayStr,
                'tanggal_selesai' => $todayStr,
                'keterangan' => 'Uji pembatalan otomatis izin pending',
                'bukti_file' => 'uploads/izin/test-bukti.jpg',
                'status' => 'pending',
                'created_at' => $dbNow,
                'updated_at' => $dbNow,
            ]);
            self::assertNotFalse($izins->save($pendingIzin));

            // 5. Kirim presensi valid di dalam poligon dengan foto JPEG valid -> HTTP 201 & status hadir
            $this->authorize($token);
            $this->post('/api/presensis', [
                'sesi' => $activeSession,
                'lat' => -0.9145,
                'long' => 100.4595,
                'foto_wajah' => $validPhoto,
            ]);
            $this->assertResponseCode(201);
            $created = json_decode((string)$this->_response->getBody(), true);
            self::assertSame('success', $created['status'] ?? null);
            self::assertSame('hadir', $created['data']['status'] ?? null);
            self::assertSame($activeSession, $created['data']['sesi'] ?? null);
            $uploadedPhotoName = $created['data']['foto_wajah'] ?? null;
            self::assertNotEmpty($uploadedPhotoName);
            self::assertFalse($izins->exists(['id' => $pendingIzin->id]));

            // 6. Kirim presensi kedua di tanggal dan sesi yang sama -> ditolak HTTP 409
            $this->authorize($token);
            $this->post('/api/presensis', [
                'sesi' => $activeSession,
                'lat' => -0.9145,
                'long' => 100.4595,
                'foto_wajah' => $validPhoto,
            ]);
            $this->assertResponseCode(409);
        } finally {
            if (is_string($uploadedPhotoName) && $uploadedPhotoName !== '') {
                $photoFile = ROOT . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'presensi'
                    . DIRECTORY_SEPARATOR . $uploadedPhotoName;
                if (is_file($photoFile)) {
                    unlink($photoFile);
                }
            }
            $presensis->deleteAll(['user_id' => $user->id]);
            $izins->deleteAll(['user_id' => $user->id]);
            $this->fetchTable('AuthTokens')->deleteAll(['user_id' => $user->id]);
            $users->delete($user);
            $rooms->delete($room);
            $buildings->delete($building);
            $schedulesTable->deleteAll([]);
            foreach ($previousSchedules as $prev) {
                $schedulesTable->save($schedulesTable->newEntity([
                    'jam_subuh_mulai' => $prev->jam_subuh_mulai,
                    'jam_subuh_selesai' => $prev->jam_subuh_selesai,
                    'jam_malam_mulai' => $prev->jam_malam_mulai,
                    'jam_malam_selesai' => $prev->jam_malam_selesai,
                    'lat_default' => $prev->lat_default,
                    'long_default' => $prev->long_default,
                    'radius_default_meter' => $prev->radius_default_meter,
                    'created_at' => $prev->created_at,
                    'updated_at' => $prev->updated_at,
                ]));
            }
        }
    }

    public function testAdminCanFetchGlobalAttendanceReportWithFilters(): void
    {
        $now = new \DateTimeImmutable('now', new \DateTimeZone('Asia/Jakarta'));
        $todayStr = $now->format('Y-m-d');
        $dbNow = $now->format('Y-m-d H:i:s');

        $users = $this->fetchTable('Users');
        $buildings = $this->fetchTable('Gedungs');
        $rooms = $this->fetchTable('Kamars');
        $presensis = $this->fetchTable('Presensis');

        [$admin, $adminToken] = $this->createUserWithToken($users, 'admin');
        [$resident] = $this->createUserWithToken($users, 'penghuni');

        $geometry = [
            'type' => 'Polygon',
            'coordinates' => [[[100.45, -0.92], [100.46, -0.92], [100.46, -0.91], [100.45, -0.91], [100.45, -0.92]]],
        ];
        $building = $buildings->newEntity([
            'nama' => 'Asrama Laporan Test',
            'radius_meter' => 100,
            'geofence_geojson' => json_encode($geometry, JSON_THROW_ON_ERROR),
            'created_at' => $dbNow,
            'updated_at' => $dbNow,
        ]);
        $building->is_active = true;
        self::assertNotFalse($buildings->save($building));

        $room = $rooms->newEntity([
            'gedung_id' => $building->id,
            'nomor_kamar' => 'L-201',
            'lantai' => 2,
            'kapasitas' => 4,
            'created_at' => $dbNow,
            'updated_at' => $dbNow,
        ]);
        self::assertNotFalse($rooms->save($room));

        $resident->kamar_id = $room->id;
        $resident->gedung_id = $building->id;
        $resident->lantai = 2;
        self::assertNotFalse($users->save($resident));

        $hadirRecord = $presensis->newEntity([
            'user_id' => $resident->id,
            'tanggal' => $todayStr,
            'waktu' => '04:45:00',
            'sesi' => 'subuh',
            'status' => 'hadir',
            'created_at' => $dbNow,
            'updated_at' => $dbNow,
        ]);
        $alpaRecord = $presensis->newEntity([
            'user_id' => $resident->id,
            'tanggal' => $todayStr,
            'waktu' => '00:00:00',
            'sesi' => 'malam',
            'status' => 'alpa',
            'created_at' => $dbNow,
            'updated_at' => $dbNow,
        ]);
        self::assertNotFalse($presensis->save($hadirRecord));
        self::assertNotFalse($presensis->save($alpaRecord));

        try {
            $this->authorize($adminToken);
            $this->get('/api/presensis/laporan?gedung_id=' . $building->id . '&sesi=Semua');
            $this->assertResponseCode(200, (string)$this->_response->getBody());
            $payload = json_decode((string)$this->_response->getBody(), true);
            $data = $payload['data'] ?? [];

            self::assertArrayHasKey('ringkasan', $data);
            self::assertArrayHasKey('rekap_mahasiswa', $data);
            self::assertArrayHasKey('rekap_gedung', $data);
            self::assertArrayHasKey('data', $data);
            self::assertSame(2, $data['ringkasan']['total_presensi'] ?? null);
            self::assertSame(1, $data['ringkasan']['jumlah_hadir'] ?? null);
            self::assertSame(1, $data['ringkasan']['jumlah_tidak_hadir'] ?? null);
            self::assertSame('Asrama Laporan Test', $data['rekap_gedung'][0]['gedung'] ?? null);
            self::assertSame(50.0, (float)($data['rekap_mahasiswa'][0]['persentase_hadir'] ?? -1));
        } finally {
            $presensis->deleteAll(['user_id' => $resident->id]);
            $this->fetchTable('AuthTokens')->deleteAll(['user_id IN' => [$admin->id, $resident->id]]);
            $users->delete($resident);
            $users->delete($admin);
            $rooms->delete($room);
            $buildings->delete($building);
        }
    }

    /**
     * Hasilkan Data URI JPEG 1x1 piksel yang valid untuk pengujian upload kamera.
     */
    private function validJpegDataUri(): string
    {
        if (function_exists('imagecreatetruecolor') && function_exists('imagejpeg')) {
            $image = imagecreatetruecolor(1, 1);
            ob_start();
            imagejpeg($image, null, 85);
            $binary = (string)ob_get_clean();
            if ($binary !== '') {
                return 'data:image/jpeg;base64,' . base64_encode($binary);
            }
        }

        return 'data:image/jpeg;base64,/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wgALCAABAAEBAREA/8QAFBABAAAAAAAAAAAAAAAAAAAAAP/aAAgBAQABPxA=';
    }

    /**
     * @param \App\Model\Table\UsersTable $users
     * @return array{0: \App\Model\Entity\User, 1: string}
     */
    private function createUserWithToken($users, string $role = 'penghuni', string $expiry = '+1 hour'): array
    {
        $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        $user = $users->newEntity([
            'nama' => 'Resident Test',
            'nim' => 'PT-' . bin2hex(random_bytes(5)),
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
