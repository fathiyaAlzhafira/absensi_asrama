<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller\Api;

use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;

class LaporanPresensiFasilTest extends TestCase
{
    use IntegrationTestTrait;

    private $Gedungs;
    private $Kamars;
    private $Users;
    private $Presensis;
    private $AuthTokens;

    private array $createdUserIds = [];
    private array $createdBuildingIds = [];
    private array $createdRoomIds = [];

    private object $gedungA;
    private object $gedungB;
    private object $gedungKosong;

    private object $kamarA1;
    private object $kamarA2;
    private object $kamarB1;

    private object $fasil;
    private string $fasilToken;

    private object $penghuniA1;
    private object $penghuniA2;
    private object $penghuniB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->Gedungs = $this->fetchTable('Gedungs');
        $this->Kamars = $this->fetchTable('Kamars');
        $this->Users = $this->fetchTable('Users');
        $this->Presensis = $this->fetchTable('Presensis');
        $this->AuthTokens = $this->fetchTable('AuthTokens');

        // Gedung A dan B serta satu gedung tanpa penghuni.
        $this->gedungA = $this->createBuilding('Gedung Laporan A');
        $this->gedungB = $this->createBuilding('Gedung Laporan B');
        $this->gedungKosong = $this->createBuilding('Gedung Laporan Kosong');

        // Kamar pada beberapa lantai.
        $this->kamarA1 = $this->createRoom(
            (int)$this->gedungA->id,
            '101',
            1
        );

        $this->kamarA2 = $this->createRoom(
            (int)$this->gedungA->id,
            '201',
            2
        );

        $this->kamarB1 = $this->createRoom(
            (int)$this->gedungB->id,
            '101',
            1
        );

        // Fasil Gedung A berada di lantai 1.
        // Ia tetap harus dapat melihat seluruh lantai Gedung A.
        [$this->fasil, $this->fasilToken] = $this->createUserWithToken(
            'fasil',
            'fasil-laporan-a',
            [
                'lantai' => 1,
                'gedung_id' => (int)$this->gedungA->id,
            ]
        );

        // Penghuni Gedung A lantai 1.
        [$this->penghuniA1] = $this->createUserWithToken(
            'penghuni',
            'penghuni-laporan-a1',
            [
                'nama' => 'Mahasiswa Laporan Satu',
                'nim' => '241000001',
                'kamar_id' => (int)$this->kamarA1->id,
            ]
        );

        // Penghuni Gedung A lantai 2.
        [$this->penghuniA2] = $this->createUserWithToken(
            'penghuni',
            'penghuni-laporan-a2',
            [
                'nama' => 'Mahasiswa Laporan Dua',
                'nim' => '241000002',
                'kamar_id' => (int)$this->kamarA2->id,
            ]
        );

        // Penghuni Gedung B.
        [$this->penghuniB] = $this->createUserWithToken(
            'penghuni',
            'penghuni-laporan-b1',
            [
                'nama' => 'Mahasiswa Gedung B',
                'nim' => '241000003',
                'kamar_id' => (int)$this->kamarB1->id,
            ]
        );
    }

    protected function tearDown(): void
    {
        if (!empty($this->createdUserIds)) {
            $userIds = $this->createdUserIds;

            $this->Presensis->deleteAll([
                'user_id IN' => $userIds,
            ]);

            $this->AuthTokens->deleteAll([
                'user_id IN' => $userIds,
            ]);

            // Lepaskan relasi kamar sebelum menghapus pengguna.
            $this->Users->updateAll(
                ['kamar_id' => null],
                ['id IN' => $userIds]
            );

            $this->Users->deleteAll([
                'id IN' => $userIds,
            ]);
        }

        if (!empty($this->createdRoomIds)) {
            $this->Kamars->deleteAll([
                'id IN' => $this->createdRoomIds,
            ]);
        }

        if (!empty($this->createdBuildingIds)) {
            $this->Gedungs->deleteAll([
                'id IN' => $this->createdBuildingIds,
            ]);
        }

        parent::tearDown();
    }

    /**
     * 1. Endpoint laporan membutuhkan autentikasi.
     */
    public function testLaporanRequiresAuthentication(): void
    {
        // Tanpa token.
        $this->get('/api/presensis/laporan');
        $this->assertResponseCode(401);

        // Token tidak valid.
        $this->configRequest([
            'headers' => [
                'Authorization' => 'Bearer token-tidak-valid',
            ],
        ]);

        $this->get('/api/presensis/laporan');
        $this->assertResponseCode(401);

        // Token kedaluwarsa.
        $tokenKedaluwarsa = bin2hex(random_bytes(32));

        $this->AuthTokens->saveOrFail(
            $this->AuthTokens->newEntity([
                'user_id' => $this->fasil->id,
                'token_hash' => hash('sha256', $tokenKedaluwarsa),
                'expires_at' => date(
                    'Y-m-d H:i:s',
                    strtotime('-1 day')
                ),
                'created_at' => date('Y-m-d H:i:s'),
            ])
        );

        $this->authorize($tokenKedaluwarsa);
        $this->get('/api/presensis/laporan');

        $this->assertResponseCode(401);
    }

    /**
     * 2. Role penghuni tidak boleh mengakses laporan fasilitator.
     */
    public function testLaporanRejectsResidentRole(): void
    {
        [, $token] = $this->createUserWithToken(
            'penghuni',
            'penghuni-akses-laporan'
        );

        $this->authorize($token);
        $this->get('/api/presensis/laporan');

        $this->assertResponseCode(403);
    }

    /**
     * 3. Fasil tanpa gedung penugasan harus ditolak.
     */
    public function testLaporanRejectsUnassignedFasil(): void
    {
        [$fasilTanpaGedung, $token] = $this->createUserWithToken(
            'fasil',
            'fasil-tanpa-gedung'
        );

        $this->authorize($token);
        $this->get('/api/presensis/laporan');

        $this->assertResponseCode(403);
    }

    /**
     * 4. Gedung tanpa penghuni menghasilkan laporan kosong.
     */
    public function testLaporanReturnsEmptyStatsWhenBuildingHasNoResidents(): void
    {
        [$fasilKosong, $token] = $this->createUserWithToken(
            'fasil',
            'fasil-gedung-kosong',
            [
                'gedung_id' => (int)$this->gedungKosong->id,
            ]
        );

        $this->authorize($token);
        $this->get('/api/presensis/laporan');

        $this->assertResponseOk();

        $data = $this->responseData();

        $this->assertSame([], $data['data']);
        $this->assertSame(0, $data['ringkasan']['total_presensi']);
        $this->assertSame(0, $data['ringkasan']['jumlah_hadir']);
        $this->assertSame(0, $data['ringkasan']['jumlah_terlambat']);
        $this->assertSame(0, $data['ringkasan']['total_hadir']);
        $this->assertSame(0, $data['ringkasan']['jumlah_izin']);
        $this->assertSame(0, $data['ringkasan']['jumlah_tidak_hadir']);
        $this->assertEquals(
            0,
            $data['ringkasan']['persentase_kehadiran']
        );
    }

    /**
     * 5. Cakupan gedung, seluruh lantai, dan fallback id_user.
     */
    public function testLaporanScopesByBuildingAcrossAllFloorsAndSupportsIdUserFallback(): void
    {
        $this->createPresensi(
            (int)$this->penghuniA1->id,
            '2026-12-01',
            'subuh',
            'hadir',
            '04:30:00'
        );

        $this->createPresensi(
            (int)$this->penghuniA2->id,
            '2026-12-02',
            'malam',
            'hadir',
            '18:30:00'
        );

        $this->createPresensi(
            (int)$this->penghuniB->id,
            '2026-12-03',
            'subuh',
            'hadir',
            '04:30:00'
        );

        // Fasil Gedung A dengan lantai 1 harus melihat penghuni lantai 2.
        $this->authorize($this->fasilToken);
        $this->get('/api/presensis/laporan');

        $this->assertResponseOk();

        $data = $this->responseData();
        $userIds = array_column($data['data'], 'user_id');

        $this->assertContains((int)$this->penghuniA1->id, $userIds);
        $this->assertContains((int)$this->penghuniA2->id, $userIds);
        $this->assertNotContains((int)$this->penghuniB->id, $userIds);

        // Parameter gedung_id tidak boleh mengubah cakupan fasil.
        $this->authorize($this->fasilToken);
        $this->get(
            '/api/presensis/laporan?gedung_id=' . $this->gedungB->id
        );

        $this->assertResponseOk();

        $dataDenganFilterGedung = $this->responseData();
        $userIdsDenganFilter = array_column(
            $dataDenganFilterGedung['data'],
            'user_id'
        );

        $this->assertContains(
            (int)$this->penghuniA2->id,
            $userIdsDenganFilter
        );

        $this->assertNotContains(
            (int)$this->penghuniB->id,
            $userIdsDenganFilter
        );

        // Pengujian fallback penugasan melalui gedungs.id_user.
        [$fasilFallback, $tokenFallback] = $this->createUserWithToken(
            'fasil',
            'fasil-fallback'
        );

        $gedungFallback = $this->createBuilding(
            'Gedung Fallback Laporan',
            (int)$fasilFallback->id
        );

        $kamarFallback = $this->createRoom(
            (int)$gedungFallback->id,
            '301',
            1
        );

        [$penghuniFallback] = $this->createUserWithToken(
            'penghuni',
            'penghuni-fallback',
            [
                'nama' => 'Mahasiswa Fallback',
                'nim' => '241000004',
                'kamar_id' => (int)$kamarFallback->id,
            ]
        );

        $this->createPresensi(
            (int)$penghuniFallback->id,
            '2026-12-04',
            'subuh',
            'hadir',
            '04:35:00'
        );

        $this->authorize($tokenFallback);
        $this->get('/api/presensis/laporan');

        $this->assertResponseOk();

        $dataFallback = $this->responseData();
        $fallbackIds = array_column($dataFallback['data'], 'user_id');

        $this->assertContains(
            (int)$penghuniFallback->id,
            $fallbackIds
        );
    }

    /**
     * 6. Perhitungan statistik laporan.
     */
    public function testLaporanCalculatesSummaryStatisticsCorrectly(): void
    {
        $tanggal = [
            '2026-12-01',
            '2026-12-02',
            '2026-12-03',
            '2026-12-04',
        ];

        $statuses = [
            'hadir',
            'terlambat',
            'izin',
            'alpa',
        ];

        foreach ($statuses as $index => $status) {
            $this->createPresensi(
                (int)$this->penghuniA1->id,
                $tanggal[$index],
                $index % 2 === 0 ? 'subuh' : 'malam',
                $status,
                '04:30:00'
            );
        }

        $this->authorize($this->fasilToken);
        $this->get('/api/presensis/laporan');

        $this->assertResponseOk();

        $data = $this->responseData();
        $ringkasan = $data['ringkasan'];

        $this->assertSame(4, (int)$ringkasan['total_presensi']);
        $this->assertSame(1, (int)$ringkasan['jumlah_hadir']);
        $this->assertSame(1, (int)$ringkasan['jumlah_terlambat']);
        $this->assertSame(2, (int)$ringkasan['total_hadir']);
        $this->assertSame(1, (int)$ringkasan['jumlah_izin']);
        $this->assertSame(1, (int)$ringkasan['jumlah_tidak_hadir']);
        $this->assertEquals(
            50.0,
            (float)$ringkasan['persentase_kehadiran']
        );

        $this->assertNotEmpty($data['rekap_mahasiswa']);
        $this->assertNotEmpty($data['rekap_gedung']);

        $this->assertSame(
            'Gedung Laporan A',
            $data['rekap_gedung'][0]['gedung'] ??
            $data['rekap_gedung'][0]['nama'] ??
            null
        );
    }

    /**
     * 7. Filter rentang tanggal dan sesi.
     */
    public function testLaporanFiltersByDateRangeAndSession(): void
    {
        $this->createPresensi(
            (int)$this->penghuniA1->id,
            '2026-11-30',
            'subuh',
            'hadir',
            '04:20:00'
        );

        $this->createPresensi(
            (int)$this->penghuniA1->id,
            '2026-12-01',
            'subuh',
            'hadir',
            '04:30:00'
        );

        $this->createPresensi(
            (int)$this->penghuniA1->id,
            '2026-12-02',
            'malam',
            'terlambat',
            '19:00:00'
        );

        $this->createPresensi(
            (int)$this->penghuniA1->id,
            '2026-12-03',
            'subuh',
            'izin',
            '04:30:00'
        );

        $this->createPresensi(
            (int)$this->penghuniA1->id,
            '2026-12-04',
            'malam',
            'hadir',
            '18:30:00'
        );

        // Filter tanggal mulai dan akhir.
        $this->authorize($this->fasilToken);
        $this->get(
            '/api/presensis/laporan?start_date=2026-12-01&end_date=2026-12-03'
        );

        $this->assertResponseOk();

        $dataTanggal = $this->responseData();

        $this->assertSame(
            3,
            (int)$dataTanggal['ringkasan']['total_presensi']
        );

        foreach ($dataTanggal['data'] as $row) {
            $this->assertGreaterThanOrEqual(
                '2026-12-01',
                $row['tanggal']
            );

            $this->assertLessThanOrEqual(
                '2026-12-03',
                $row['tanggal']
            );
        }

        // Filter sesi Subuh.
        $this->authorize($this->fasilToken);
        $this->get('/api/presensis/laporan?sesi=Subuh');

        $this->assertResponseOk();

        $dataSubuh = $this->responseData();

        foreach ($dataSubuh['data'] as $row) {
            $this->assertSame('subuh', strtolower($row['sesi']));
        }

        // Filter sesi Malam.
        $this->authorize($this->fasilToken);
        $this->get('/api/presensis/laporan?sesi=Malam');

        $this->assertResponseOk();

        $dataMalam = $this->responseData();

        foreach ($dataMalam['data'] as $row) {
            $this->assertSame('malam', strtolower($row['sesi']));
        }
    }

    /**
     * 8. Filter kamar dan pencarian nama/NIM.
     */
    public function testLaporanFiltersByRoomAndSearchQuery(): void
    {
        $this->createPresensi(
            (int)$this->penghuniA1->id,
            '2026-12-01',
            'subuh',
            'hadir',
            '04:30:00'
        );

        $this->createPresensi(
            (int)$this->penghuniA2->id,
            '2026-12-02',
            'subuh',
            'hadir',
            '04:35:00'
        );

        // Filter menggunakan ID kamar.
        $this->authorize($this->fasilToken);
        $this->get(
            '/api/presensis/laporan?kamar_id=' . $this->kamarA1->id
        );

        $this->assertResponseOk();

        $dataKamarId = $this->responseData();

        foreach ($dataKamarId['data'] as $row) {
            $this->assertSame(
                (int)$this->penghuniA1->id,
                (int)$row['user_id']
            );
        }

        // Filter menggunakan nomor kamar.
        $this->authorize($this->fasilToken);
        $this->get('/api/presensis/laporan?kamar=201');

        $this->assertResponseOk();

        $dataNomorKamar = $this->responseData();

        foreach ($dataNomorKamar['data'] as $row) {
            $this->assertSame(
                (int)$this->penghuniA2->id,
                (int)$row['user_id']
            );
        }

        // Pencarian berdasarkan nama.
        $this->authorize($this->fasilToken);
        $this->get(
            '/api/presensis/laporan?search=' .
            urlencode('Mahasiswa Laporan Satu')
        );

        $this->assertResponseOk();

        $dataNama = $this->responseData();

        $this->assertNotEmpty($dataNama['data']);

        foreach ($dataNama['data'] as $row) {
            $this->assertStringContainsString(
                'Mahasiswa Laporan Satu',
                $row['nama']
            );
        }

        // Pencarian berdasarkan NIM.
        $this->authorize($this->fasilToken);
        $this->get('/api/presensis/laporan?q=241000002');

        $this->assertResponseOk();

        $dataNim = $this->responseData();

        $this->assertNotEmpty($dataNim['data']);

        foreach ($dataNim['data'] as $row) {
            $this->assertSame('241000002', (string)$row['nim']);
        }
    }

    /**
     * 9. Format field dan urutan laporan terbaru.
     */
    public function testLaporanFormatsRowFieldsAndOrdersLatestFirst(): void
    {
        $this->createPresensi(
            (int)$this->penghuniA1->id,
            '2026-12-01',
            'subuh',
            'hadir',
            '04:15:00',
            'Presensi pertama'
        );

        $this->createPresensi(
            (int)$this->penghuniA1->id,
            '2026-12-02',
            'malam',
            'terlambat',
            '19:15:00',
            'Presensi kedua'
        );

        $this->createPresensi(
            (int)$this->penghuniA2->id,
            '2026-12-03',
            'subuh',
            'hadir',
            '04:25:00',
            'Presensi ketiga'
        );

        $this->authorize($this->fasilToken);
        $this->get('/api/presensis/laporan');

        $this->assertResponseOk();

        $data = $this->responseData();

        $this->assertNotEmpty($data['data']);

        $firstRow = $data['data'][0];

        $requiredFields = [
            'id',
            'user_id',
            'nama',
            'nim',
            'kamar',
            'gedung',
            'sesi',
            'tanggal',
            'waktu',
            'status',
            'keterangan',
        ];

        foreach ($requiredFields as $field) {
            $this->assertArrayHasKey($field, $firstRow);
        }

        // Memastikan data diurutkan dari tanggal terbaru.
        $dates = array_column($data['data'], 'tanggal');
        $sortedDates = $dates;

        rsort($sortedDates);

        $this->assertSame($sortedDates, $dates);

        // Format tanggal YYYY-MM-DD.
        foreach ($data['data'] as $row) {
            $this->assertMatchesRegularExpression(
                '/^\d{4}-\d{2}-\d{2}$/',
                $row['tanggal']
            );

            $this->assertContains(
                strtolower($row['sesi']),
                ['subuh', 'malam']
            );

            $this->assertContains(
                strtolower($row['status']),
                ['hadir', 'terlambat', 'izin', 'alpa', 'alfa']
            );
        }

        // Format waktu ditampilkan dengan keterangan WIB.
        $this->assertStringContainsString('WIB', $firstRow['waktu']);
    }

    /**
     * Membuat pengguna dan token autentikasi.
     */
    private function createUserWithToken(
        string $role,
        string $prefix,
        array $extra = []
    ): array {
        $now = date('Y-m-d H:i:s');

        $userData = array_merge([
            'nama' => ucfirst($prefix),
            'nim' => null,
            'jekel' => 'L',
            'email' => $prefix . '@test.local',
            'password' => password_hash('password123', PASSWORD_DEFAULT),
            'role' => $role,
            'created_at' => $now,
            'updated_at' => $now,
        ], $extra);

        // Hanya masukkan kolom yang tersedia pada tabel.
        $schema = $this->Users->getSchema();

        foreach (array_keys($userData) as $field) {
            if (!$schema->hasColumn($field)) {
                unset($userData[$field]);
            }
        }

        $user = $this->Users->newEntity($userData);
        $this->Users->saveOrFail($user);

        $this->createdUserIds[] = (int)$user->id;

        $token = bin2hex(random_bytes(32));

        $tokenEntity = $this->AuthTokens->newEntity([
            'user_id' => $user->id,
            'token_hash' => hash('sha256', $token),
            'expires_at' => date(
                'Y-m-d H:i:s',
                strtotime('+1 day')
            ),
            'created_at' => $now,
        ]);

        $this->AuthTokens->saveOrFail($tokenEntity);

        return [$user, $token];
    }

    /**
     * Membuat gedung pengujian.
     */
    private function createBuilding(
        string $nama,
        ?int $idUser = null
    ): object {
        $now = date('Y-m-d H:i:s');

        $data = [
            'nama' => $nama,
            'id_user' => $idUser,
            'radius_meter' => 100,
            'geofence_geojson' => null,
            'is_active' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ];

        $schema = $this->Gedungs->getSchema();

        foreach (array_keys($data) as $field) {
            if (!$schema->hasColumn($field)) {
                unset($data[$field]);
            }
        }

        $entity = $this->Gedungs->newEntity($data);
        $this->Gedungs->saveOrFail($entity);

        $this->createdBuildingIds[] = (int)$entity->id;

        return $entity;
    }

    /**
     * Membuat kamar pengujian.
     */
    private function createRoom(
        int $gedungId,
        string $nomorKamar,
        int $lantai
    ): object {
        $now = date('Y-m-d H:i:s');

        $entity = $this->Kamars->newEntity([
            'gedung_id' => $gedungId,
            'nomor_kamar' => $nomorKamar,
            'lantai' => $lantai,
            'kapasitas' => 4,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->Kamars->saveOrFail($entity);

        $this->createdRoomIds[] = (int)$entity->id;

        return $entity;
    }

    /**
     * Membuat data presensi pengujian.
     */
    private function createPresensi(
        int $userId,
        string $tanggal,
        string $sesi,
        string $status,
        string $waktu,
        string $keterangan = 'Data pengujian laporan'
    ): object {
        $now = date('Y-m-d H:i:s');

        $entity = $this->Presensis->newEntity([
            'user_id' => $userId,
            'tanggal' => $tanggal,
            'sesi' => $sesi,
            'waktu' => $waktu,
            'status' => $status,
            'keterangan' => $keterangan,
            'lat' => -0.91420000,
            'long' => 100.46190000,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->Presensis->saveOrFail($entity);

        return $entity;
    }

    /**
     * Mengatur Bearer token untuk request API.
     */
    private function authorize(string $token): void
    {
        $this->configRequest([
            'headers' => [
                'Authorization' => 'Bearer ' . $token,
                'Accept' => 'application/json',
            ],
        ]);
    }

    /**
     * Mengambil bagian data dari respons JSON API.
     */
    private function responseData(): array
    {
        $json = json_decode(
            (string)$this->_response->getBody(),
            true
        );

        $this->assertIsArray($json);

        return $json['data'] ?? $json;
    }
}
