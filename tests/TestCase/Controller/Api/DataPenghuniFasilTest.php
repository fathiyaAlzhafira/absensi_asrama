<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller\Api;

use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;

class DataPenghuniFasilTest extends TestCase
{
    use IntegrationTestTrait;

    private array $userIds = [];
    private array $buildingIds = [];
    private array $roomIds = [];

    private $fasil;
    private string $fasilToken;

    private $penghuniLantaiSatu;
    private $penghuniLantaiDua;
    private $penghuniGedungLain;

    private $gedungA;
    private $gedungB;

    protected function setUp(): void
    {
        parent::setUp();

        $gedungs = $this->fetchTable('Gedungs');
        $kamars = $this->fetchTable('Kamars');
        $users = $this->fetchTable('Users');

        // Membuat dua gedung untuk menguji pembatasan akses fasil.
        $this->gedungA = $this->createBuilding(
            $gedungs,
            'Gedung Data Penghuni A'
        );

        $this->gedungB = $this->createBuilding(
            $gedungs,
            'Gedung Data Penghuni B'
        );

        // Membuat kamar pada lantai berbeda di gedung A.
        $kamarA1 = $this->createRoom(
            $kamars,
            (int)$this->gedungA->id,
            '101',
            1
        );

        $kamarA2 = $this->createRoom(
            $kamars,
            (int)$this->gedungA->id,
            '201',
            2
        );

        // Membuat kamar di gedung B.
        $kamarB1 = $this->createRoom(
            $kamars,
            (int)$this->gedungB->id,
            '101',
            1
        );

        // Membuat fasilitator gedung A.
        [$this->fasil, $this->fasilToken] = $this->createUserWithToken(
            $users,
            'fasil'
        );

        $this->fasil->gedung_id = $this->gedungA->id;
        $this->fasil->lantai = 1;
        $users->saveOrFail($this->fasil);

        // Menghubungkan gedung A dengan fasilitator.
        $this->gedungA->id_user = $this->fasil->id;
        $gedungs->saveOrFail($this->gedungA);

        // Membuat penghuni lantai satu gedung A.
        [$this->penghuniLantaiSatu] = $this->createUserWithToken(
            $users,
            'penghuni'
        );

        $this->penghuniLantaiSatu->kamar_id = $kamarA1->id;
        $this->penghuniLantaiSatu->gedung_id = $this->gedungA->id;
        $this->penghuniLantaiSatu->lantai = 1;
        $users->saveOrFail($this->penghuniLantaiSatu);

        // Membuat penghuni lantai dua gedung A.
        [$this->penghuniLantaiDua] = $this->createUserWithToken(
            $users,
            'penghuni'
        );

        $this->penghuniLantaiDua->kamar_id = $kamarA2->id;
        $this->penghuniLantaiDua->gedung_id = $this->gedungA->id;
        $this->penghuniLantaiDua->lantai = 2;
        $users->saveOrFail($this->penghuniLantaiDua);

        // Membuat penghuni gedung B.
        [$this->penghuniGedungLain] = $this->createUserWithToken(
            $users,
            'penghuni'
        );

        $this->penghuniGedungLain->kamar_id = $kamarB1->id;
        $this->penghuniGedungLain->gedung_id = $this->gedungB->id;
        $this->penghuniGedungLain->lantai = 1;
        $users->saveOrFail($this->penghuniGedungLain);

        // Membuat data riwayat presensi dan izin penghuni gedung A.
        $this->createPresensi(
            (int)$this->penghuniLantaiDua->id
        );

        $this->createIzin(
            (int)$this->penghuniLantaiDua->id
        );

        // Membuat data riwayat presensi dan izin penghuni gedung B.
        // Data ini digunakan untuk menguji pembatasan akses gedung.
        $this->createPresensi(
            (int)$this->penghuniGedungLain->id
        );

        $this->createIzin(
            (int)$this->penghuniGedungLain->id
        );
    }

    protected function tearDown(): void
    {
        $users = $this->fetchTable('Users');
        $presensis = $this->fetchTable('Presensis');
        $izins = $this->fetchTable('Izins');
        $tokens = $this->fetchTable('AuthTokens');
        $kamars = $this->fetchTable('Kamars');
        $gedungs = $this->fetchTable('Gedungs');

        if (!empty($this->userIds)) {
            $presensis->deleteAll([
                'user_id IN' => $this->userIds,
            ]);

            $izins->deleteAll([
                'user_id IN' => $this->userIds,
            ]);

            $tokens->deleteAll([
                'user_id IN' => $this->userIds,
            ]);

            // Lepaskan relasi gedung dengan fasilitator.
            $gedungs->updateAll(
                ['id_user' => null],
                ['id_user IN' => $this->userIds]
            );

            $users->updateAll(
                [
                    'kamar_id' => null,
                    'gedung_id' => null,
                ],
                ['id IN' => $this->userIds]
            );

            $users->deleteAll([
                'id IN' => $this->userIds,
            ]);
        }

        if (!empty($this->roomIds)) {
            $kamars->deleteAll([
                'id IN' => $this->roomIds,
            ]);
        }

        if (!empty($this->buildingIds)) {
            $gedungs->deleteAll([
                'id IN' => $this->buildingIds,
            ]);
        }

        parent::tearDown();
    }

    /**
     * Membuat user sekaligus token autentikasi.
     */
    private function createUserWithToken(
        $users,
        string $role = 'penghuni',
        string $expiry = '+1 hour'
    ): array {
        $unique = bin2hex(random_bytes(5));

        $user = $users->newEntity([
            'nama' => 'Pengguna Test ' . $unique,
            'nim' => $role === 'penghuni'
                ? (string)random_int(1000000000, 9999999999)
                : null,
            'jekel' => 'L',
            'email' => $role . '_' . $unique . '@example.com',
            'password' => password_hash('password123', PASSWORD_DEFAULT),
            'role' => $role,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        $users->saveOrFail($user);

        $this->userIds[] = (int)$user->id;

        $plainToken = bin2hex(random_bytes(32));

        $tokens = $this->fetchTable('AuthTokens');

        $token = $tokens->newEntity([
            'user_id' => $user->id,
            'token_hash' => hash('sha256', $plainToken),
            'expires_at' => (new \DateTimeImmutable($expiry))
                ->format('Y-m-d H:i:s'),
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        $tokens->saveOrFail($token);

        return [$user, $plainToken];
    }

    /**
     * Membuat gedung pengujian.
     */
    private function createBuilding($gedungs, string $nama)
    {
        $gedung = $gedungs->newEntity([
            'nama' => $nama,
            'radius_meter' => 100,
            'geofence_geojson' => json_encode([
                'type' => 'Polygon',
                'coordinates' => [[
                    [100.4610, -0.9140],
                    [100.4620, -0.9140],
                    [100.4620, -0.9150],
                    [100.4610, -0.9150],
                    [100.4610, -0.9140],
                ]],
            ]),
            'is_active' => true,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        $gedungs->saveOrFail($gedung);

        $this->buildingIds[] = (int)$gedung->id;

        return $gedung;
    }

    /**
     * Membuat kamar pengujian.
     */
    private function createRoom(
        $kamars,
        int $buildingId,
        string $nomorKamar,
        int $lantai
    ) {
        $kamar = $kamars->newEntity([
            'gedung_id' => $buildingId,
            'nomor_kamar' => $nomorKamar,
            'lantai' => $lantai,
            'kapasitas' => 4,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        $kamars->saveOrFail($kamar);

        $this->roomIds[] = (int)$kamar->id;

        return $kamar;
    }

    /**
     * Membuat satu data presensi.
     */
    private function createPresensi(int $userId): void
    {
        $presensis = $this->fetchTable('Presensis');

        $presensi = $presensis->newEntity([
            'user_id' => $userId,
            'tanggal' => date('Y-m-d'),
            'sesi' => 'subuh',
            'waktu' => '04:30:00',
            'status' => 'hadir',
            'keterangan' => 'Presensi pengujian Data Penghuni',
            'lat' => -0.91420000,
            'long' => 100.46190000,
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        $presensis->saveOrFail($presensi);
    }

    /**
     * Membuat satu data izin.
     */
    private function createIzin(int $userId): void
    {
        $izins = $this->fetchTable('Izins');

        $izin = $izins->newEntity([
            'user_id' => $userId,
            'jenis_izin' => 'Pulang',
            'sesi' => 'subuh',
            'tanggal_mulai' => date('Y-m-d'),
            'tanggal_selesai' => date('Y-m-d'),
            'keterangan' => 'Izin untuk pengujian Data Penghuni',
            'bukti_file' => 'uploads/test/bukti_izin_test.jpg',
            'status' => 'pending',
            'created_at' => date('Y-m-d H:i:s'),
            'updated_at' => date('Y-m-d H:i:s'),
        ]);

        $izins->saveOrFail($izin);
    }

    /**
     * Mengatur header autentikasi.
     */
    private function authorize(string $token): void
    {
        $this->configRequest([
            'headers' => [
                'Authorization' => 'Bearer ' . $token,
            ],
        ]);
    }

    /**
     * Mengambil data dari response JSON.
     */
    private function responseData(): array
    {
        $payload = json_decode(
            (string)$this->_response->getBody(),
            true
        );

        return $payload['data'] ?? [];
    }

    // =========================================================
    // 7 TEST CASE UTAMA
    // =========================================================

    /**
     * 1. Seluruh endpoint membutuhkan autentikasi.
     */
    public function testSemuaEndpointDataPenghuniMembutuhkanAutentikasi(): void
    {
        $endpoints = [
            '/api/users',
            '/api/users/' . $this->penghuniLantaiDua->id . '/detail',
            '/api/users/' . $this->penghuniLantaiDua->id . '/presensis',
            '/api/users/' . $this->penghuniLantaiDua->id . '/izins',
        ];

        foreach ($endpoints as $endpoint) {
            $this->get($endpoint);
            $this->assertResponseCode(401);
        }
    }

    /**
     * 2. Penghuni tidak dapat mengakses endpoint khusus fasil.
     */
    public function testPenghuniTidakDapatMengaksesEndpointDataPenghuniFasil(): void
{
    [, $token] = $this->createUserWithToken(
        $this->fetchTable('Users'),
        'penghuni'
    );

    $endpoints = [
        '/api/users',
        '/api/users/' . $this->penghuniLantaiDua->id . '/detail',
        '/api/users/' . $this->penghuniLantaiDua->id . '/presensis',
        '/api/users/' . $this->penghuniLantaiDua->id . '/izins',
    ];

    foreach ($endpoints as $endpoint) {
        $this->authorize($token);
        $this->get($endpoint);
        $this->assertResponseCode(403);
    }
}

    /**
     * 3. Fasil tanpa penugasan gedung tidak dapat melihat data penghuni.
     */
    public function testFasilTanpaGedungPenugasanTidakDapatMelihatDataPenghuni(): void
    {
        [, $token] = $this->createUserWithToken(
            $this->fetchTable('Users'),
            'fasil'
        );

        $this->authorize($token);

        $this->get('/api/users');

        $this->assertResponseCode(403);
    }

    /**
     * 4. Fasil dapat melihat penghuni semua lantai di gedung binaannya,
     * tetapi tidak dapat melihat penghuni gedung lain.
     */
    public function testFasilDapatMelihatPenghuniDariSemuaLantaiGedungBinaannya(): void
    {
        $this->authorize($this->fasilToken);

        $this->get('/api/users');

        $this->assertResponseOk();

        $data = $this->responseData();
        $ids = array_map(
            'intval',
            array_column($data, 'id')
        );

        // Penghuni lantai satu harus terlihat.
        $this->assertContains(
            (int)$this->penghuniLantaiSatu->id,
            $ids
        );

        // Penghuni lantai dua harus terlihat meskipun fasil berada di lantai satu.
        $this->assertContains(
            (int)$this->penghuniLantaiDua->id,
            $ids,
            'Fasil seharusnya dapat melihat penghuni dari semua lantai dalam gedung binaannya.'
        );

        // Penghuni gedung lain tidak boleh terlihat.
        $this->assertNotContains(
            (int)$this->penghuniGedungLain->id,
            $ids,
            'Fasil tidak boleh melihat penghuni dari gedung lain.'
        );
    }

    /**
     * 5. Fasil dapat melihat detail penghuni dari lantai lain dalam gedung sama.
     */
    public function testFasilDapatMelihatDetailPenghuniDariLantaiLainDalamGedungYangSama(): void
    {
        $this->authorize($this->fasilToken);

        $this->get(
            '/api/users/' . $this->penghuniLantaiDua->id . '/detail'
        );

        $this->assertResponseOk();

        $data = $this->responseData();

        $this->assertSame(
            (int)$this->penghuniLantaiDua->id,
            (int)$data['id']
        );
    }

    /**
     * 6. Fasil tidak dapat melihat detail penghuni gedung lain.
     */
    public function testFasilTidakDapatMelihatDetailPenghuniGedungLain(): void
    {
        $this->authorize($this->fasilToken);

        $this->get(
            '/api/users/' . $this->penghuniGedungLain->id . '/detail'
        );

        $this->assertResponseCode(403);
    }

    /**
     * 7. Fasil dapat mengakses riwayat presensi dan izin sesuai gedung binaan.
     */
    public function testFasilDapatMengaksesRiwayatPresensiDanIzinSesuaiGedungBinaan(): void
{
    // Presensi penghuni gedung binaan.
    $this->authorize($this->fasilToken);
    $this->get(
        '/api/users/' . $this->penghuniLantaiDua->id . '/presensis'
    );

    $this->assertResponseOk();

    $dataPresensi = $this->responseData();

    $this->assertNotEmpty($dataPresensi);

    $this->assertSame(
        'hadir',
        strtolower($dataPresensi[0]['status'])
    );

    // Presensi penghuni gedung lain harus ditolak.
    $this->authorize($this->fasilToken);
    $this->get(
        '/api/users/' . $this->penghuniGedungLain->id . '/presensis'
    );

    $this->assertResponseCode(403);

    // Izin penghuni gedung binaan.
    $this->authorize($this->fasilToken);
    $this->get(
        '/api/users/' . $this->penghuniLantaiDua->id . '/izins'
    );

    $this->assertResponseOk();

    $dataIzin = $this->responseData();

    $this->assertNotEmpty($dataIzin);

    $this->assertSame(
        'pending',
        strtolower($dataIzin[0]['status'])
    );

    // Izin penghuni gedung lain harus ditolak.
    $this->authorize($this->fasilToken);
    $this->get(
        '/api/users/' . $this->penghuniGedungLain->id . '/izins'
    );

    $this->assertResponseCode(403);
}
}
