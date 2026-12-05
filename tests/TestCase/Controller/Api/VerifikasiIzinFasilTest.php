<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller\Api;

use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;

class VerifikasiIzinFasilTest extends TestCase
{
    use IntegrationTestTrait;

    /**
     * 1. Daftar izin menolak pengguna tanpa autentikasi atau dengan token tidak valid.
     */
    public function testDaftarIzinMenolakPenggunaTanpaAutentikasi(): void
    {
        $this->get('/api/izins/list');
        $this->assertResponseCode(401);

        $this->get('/api/izins/pending');
        $this->assertResponseCode(401);

        $this->configRequest([
            'headers' => ['Authorization' => 'Bearer invalid-token'],
        ]);
        $this->get('/api/izins/list');
        $this->assertResponseCode(401);

        $users = $this->fetchTable('Users');
        [$fasil, $expiredToken] = $this->createUserWithToken($users, 'fasil', '-1 hour');

        try {
            $this->authorize($expiredToken);
            $this->get('/api/izins/pending');
            $this->assertResponseCode(401);
        } finally {
            $this->cleanupTestData([$fasil->id]);
        }
    }

    /**
     * 2. Daftar izin menolak role penghuni.
     */
    public function testDaftarIzinMenolakRolePenghuni(): void
    {
        $users = $this->fetchTable('Users');
        [$resident, $residentToken] = $this->createUserWithToken($users, 'penghuni');

        try {
            $this->authorize($residentToken);
            $this->get('/api/izins/list');
            $this->assertResponseCode(403);

            $this->authorize($residentToken);
            $this->get('/api/izins/pending');
            $this->assertResponseCode(403);
        } finally {
            $this->cleanupTestData([$resident->id]);
        }
    }

    /**
     * 3. Fasil tanpa gedung penugasan ditolak.
     */
    public function testFasilTanpaGedungPenugasanDitolak(): void
    {
        $users = $this->fetchTable('Users');
        [$fasil, $token] = $this->createUserWithToken($users, 'fasil');

        try {
            $this->authorize($token);
            $this->get('/api/izins/list');
            $this->assertResponseCode(403);

            $this->authorize($token);
            $this->get('/api/izins/pending');
            $this->assertResponseCode(403);
        } finally {
            $this->cleanupTestData([$fasil->id]);
        }
    }

    /**
     * 4. Fasilitator dapat melihat izin dari seluruh lantai gedung binaannya dan tidak dapat melihat gedung lain.
     */
    public function testDaftarIzinMenampilkanSeluruhLantaiGedungSendiriDanMenolakGedungLain(): void
    {
        $users = $this->fetchTable('Users');
        $buildings = $this->fetchTable('Gedungs');
        $rooms = $this->fetchTable('Kamars');
        $izins = $this->fetchTable('Izins');

        [$fasil, $token] = $this->createUserWithToken($users, 'fasil');
        $buildingA = $this->createBuilding($buildings, 'Gedung Izin A ' . bin2hex(random_bytes(3)));
        $buildingB = $this->createBuilding($buildings, 'Gedung Izin B ' . bin2hex(random_bytes(3)));

        $fasil->gedung_id = $buildingA->id;
        $fasil->lantai = 1;
        self::assertNotFalse($users->save($fasil));

        $roomA1 = $this->createRoom($rooms, (int)$buildingA->id, 'I-101', 1);
        $roomA2 = $this->createRoom($rooms, (int)$buildingA->id, 'I-201', 2);
        $roomB1 = $this->createRoom($rooms, (int)$buildingB->id, 'J-101', 1);

        [$resA1] = $this->createUserWithToken($users, 'penghuni');
        [$resA2] = $this->createUserWithToken($users, 'penghuni');
        [$resB1] = $this->createUserWithToken($users, 'penghuni');

        $resA1->nama = 'Andi Lantai Satu';
        $resA1->kamar_id = $roomA1->id;
        $resA1->gedung_id = $buildingA->id;
        $resA1->lantai = 1;

        $resA2->nama = 'Budi Lantai Dua';
        $resA2->kamar_id = $roomA2->id;
        $resA2->gedung_id = $buildingA->id;
        $resA2->lantai = 2;

        $resB1->nama = 'Cici Gedung Lain';
        $resB1->kamar_id = $roomB1->id;
        $resB1->gedung_id = $buildingB->id;
        $resB1->lantai = 1;

        self::assertNotFalse($users->save($resA1));
        self::assertNotFalse($users->save($resA2));
        self::assertNotFalse($users->save($resB1));

        $today = $this->jakartaToday();
        $izinA1 = $this->createIzin($izins, (int)$resA1->id, 'sakit', 'semua', $today, $today, 'pending');
        $izinA2 = $this->createIzin($izins, (int)$resA2->id, 'pulang_kampung', 'semua', $today, $today, 'pending');
        $izinB1 = $this->createIzin($izins, (int)$resB1->id, 'sakit', 'semua', $today, $today, 'pending');

        try {
            $this->authorize($token);
            $this->get('/api/izins/list');

            $this->assertResponseCode(200);
            $payload = json_decode((string)$this->_response->getBody(), true);
            $data = $payload['data'] ?? [];
            $items = $data['data'] ?? [];

            self::assertSame($buildingA->nama, $data['gedung']['nama'] ?? null);
            self::assertSame(2, $data['total'] ?? null);
            self::assertCount(2, $items);

            $returnedIds = array_column($items, 'id');
            self::assertContains($izinA1->id, $returnedIds);
            self::assertContains($izinA2->id, $returnedIds);
            self::assertNotContains($izinB1->id, $returnedIds);

            $this->authorize($token);
            $this->get('/api/izins/pending');

            $this->assertResponseCode(200);
            $pendingPayload = json_decode((string)$this->_response->getBody(), true);
            $pendingItems = $pendingPayload['data'] ?? [];
            $pendingIds = array_column($pendingItems, 'id');

            self::assertCount(2, $pendingItems);
            self::assertContains($izinA1->id, $pendingIds);
            self::assertContains($izinA2->id, $pendingIds);
            self::assertNotContains($izinB1->id, $pendingIds);
        } finally {
            $this->cleanupTestData(
                [(int)$fasil->id, (int)$resA1->id, (int)$resA2->id, (int)$resB1->id],
                [(int)$buildingA->id, (int)$buildingB->id],
                [(int)$roomA1->id, (int)$roomA2->id, (int)$roomB1->id]
            );
        }
    }

    /**
     * 5. Daftar izin pending hanya menampilkan izin berstatus pending.
     */
    public function testDaftarIzinPendingHanyaMenampilkanIzinBerstatusPending(): void
    {
        $users = $this->fetchTable('Users');
        $buildings = $this->fetchTable('Gedungs');
        $rooms = $this->fetchTable('Kamars');
        $izins = $this->fetchTable('Izins');

        [$fasil, $token] = $this->createUserWithToken($users, 'fasil');
        $building = $this->createBuilding($buildings, 'Gedung Pending ' . bin2hex(random_bytes(3)));

        $fasil->gedung_id = $building->id;
        $fasil->lantai = 1;
        self::assertNotFalse($users->save($fasil));

        $room = $this->createRoom($rooms, (int)$building->id, 'P-101', 1);
        [$resident] = $this->createUserWithToken($users, 'penghuni');
        $resident->kamar_id = $room->id;
        $resident->gedung_id = $building->id;
        $resident->lantai = 1;
        self::assertNotFalse($users->save($resident));

        $today = $this->jakartaToday();
        $pendingIzin = $this->createIzin($izins, (int)$resident->id, 'sakit', 'semua', $today, $today, 'pending');
        $approvedIzin = $this->createIzin($izins, (int)$resident->id, 'pulang_kampung', 'semua', $today, $today, 'disetujui');
        $rejectedIzin = $this->createIzin($izins, (int)$resident->id, 'kegiatan_kampus', 'semua', $today, $today, 'ditolak');

        try {
            $this->authorize($token);
            $this->get('/api/izins/pending');

            $this->assertResponseCode(200);
            $payload = json_decode((string)$this->_response->getBody(), true);
            $items = $payload['data'] ?? [];

            self::assertCount(1, $items);
            self::assertSame($pendingIzin->id, $items[0]['id'] ?? null);
            self::assertSame('pending', $items[0]['status'] ?? null);

            $returnedIds = array_column($items, 'id');
            self::assertNotContains($approvedIzin->id, $returnedIds);
            self::assertNotContains($rejectedIzin->id, $returnedIds);
        } finally {
            $this->cleanupTestData(
                [(int)$fasil->id, (int)$resident->id],
                [(int)$building->id],
                [(int)$room->id]
            );
        }
    }

    /**
     * 6. Detail izin dari gedung sendiri dapat diakses.
     */
    public function testDetailIzinDariGedungSendiriDapatDiakses(): void
    {
        $users = $this->fetchTable('Users');
        $buildings = $this->fetchTable('Gedungs');
        $rooms = $this->fetchTable('Kamars');
        $izins = $this->fetchTable('Izins');

        [$fasil, $token] = $this->createUserWithToken($users, 'fasil');
        $building = $this->createBuilding($buildings, 'Gedung Detail Izin ' . bin2hex(random_bytes(3)));

        $fasil->gedung_id = $building->id;
        self::assertNotFalse($users->save($fasil));

        $room = $this->createRoom($rooms, (int)$building->id, 'D-102', 1);
        [$resident] = $this->createUserWithToken($users, 'penghuni');
        $resident->nama = 'Penghuni Detail Izin';
        $resident->kamar_id = $room->id;
        $resident->gedung_id = $building->id;
        $resident->lantai = 1;
        self::assertNotFalse($users->save($resident));

        $today = $this->jakartaToday();
        $izin = $this->createIzin($izins, (int)$resident->id, 'sakit', 'semua', $today, $today, 'pending');

        try {
            $this->authorize($token);
            $this->get('/api/izins/' . $izin->id);

            $this->assertResponseCode(200);
            $payload = json_decode((string)$this->_response->getBody(), true);
            $data = $payload['data'] ?? [];

            self::assertSame('success', $payload['status'] ?? null);
            self::assertSame($izin->id, $data['id'] ?? null);
            self::assertSame($resident->id, $data['user_id'] ?? null);
            self::assertSame('Penghuni Detail Izin', $data['nama'] ?? null);
            self::assertSame('D-102', $data['kamar'] ?? null);
            self::assertSame($building->nama, $data['gedung'] ?? null);
            self::assertSame('sakit', $data['jenis_izin'] ?? null);
            self::assertSame('pending', $data['status'] ?? null);
        } finally {
            $this->cleanupTestData(
                [(int)$fasil->id, (int)$resident->id],
                [(int)$building->id],
                [(int)$room->id]
            );
        }
    }

    /**
     * 7. Detail izin dari gedung lain ditolak.
     */
    public function testDetailIzinDariGedungLainDitolak(): void
    {
        $users = $this->fetchTable('Users');
        $buildings = $this->fetchTable('Gedungs');
        $rooms = $this->fetchTable('Kamars');
        $izins = $this->fetchTable('Izins');

        [$fasil, $token] = $this->createUserWithToken($users, 'fasil');
        $buildingA = $this->createBuilding($buildings, 'Gedung Fasil Sendiri ' . bin2hex(random_bytes(3)));
        $buildingB = $this->createBuilding($buildings, 'Gedung Fasil Lain ' . bin2hex(random_bytes(3)));

        $fasil->gedung_id = $buildingA->id;
        self::assertNotFalse($users->save($fasil));

        $roomB = $this->createRoom($rooms, (int)$buildingB->id, 'L-101', 1);
        [$residentB] = $this->createUserWithToken($users, 'penghuni');
        $residentB->kamar_id = $roomB->id;
        $residentB->gedung_id = $buildingB->id;
        $residentB->lantai = 1;
        self::assertNotFalse($users->save($residentB));

        $today = $this->jakartaToday();
        $izinB = $this->createIzin($izins, (int)$residentB->id, 'sakit', 'semua', $today, $today, 'pending');

        try {
            $this->authorize($token);
            $this->get('/api/izins/' . $izinB->id);

            $this->assertResponseCode(403);
        } finally {
            $this->cleanupTestData(
                [(int)$fasil->id, (int)$residentB->id],
                [(int)$buildingA->id, (int)$buildingB->id],
                [(int)$roomB->id]
            );
        }
    }

    /**
     * 8. Fasil dapat menyetujui izin pending.
     */
    public function testFasilDapatMenyetujuiIzinPending(): void
    {
        $users = $this->fetchTable('Users');
        $buildings = $this->fetchTable('Gedungs');
        $rooms = $this->fetchTable('Kamars');
        $izins = $this->fetchTable('Izins');

        [$fasil, $token] = $this->createUserWithToken($users, 'fasil');
        $building = $this->createBuilding($buildings, 'Gedung Approve ' . bin2hex(random_bytes(3)));

        $fasil->gedung_id = $building->id;
        self::assertNotFalse($users->save($fasil));

        $room = $this->createRoom($rooms, (int)$building->id, 'A-101', 1);
        [$resident] = $this->createUserWithToken($users, 'penghuni');
        $resident->kamar_id = $room->id;
        $resident->gedung_id = $building->id;
        $resident->lantai = 1;
        self::assertNotFalse($users->save($resident));

        $today = $this->jakartaToday();
        $izin = $this->createIzin($izins, (int)$resident->id, 'sakit', 'semua', $today, $today, 'pending');

        try {
            $this->authorize($token);
            $this->post('/api/izins/' . $izin->id . '/verify', [
                'status' => 'disetujui',
                'catatan' => 'Disetujui oleh fasilitator',
            ]);

            $this->assertResponseCode(200);
            $payload = json_decode((string)$this->_response->getBody(), true);
            self::assertSame('success', $payload['status'] ?? null);
            self::assertSame('disetujui', $payload['data']['status'] ?? null);
            self::assertSame($fasil->id, $payload['data']['disetujui_oleh'] ?? null);

            $updated = $izins->get($izin->id);
            self::assertSame('disetujui', $updated->status);
            self::assertSame('Disetujui oleh fasilitator', $updated->catatan_fasil);
            self::assertSame($fasil->id, $updated->disetujui_oleh);
        } finally {
            $this->cleanupTestData(
                [(int)$fasil->id, (int)$resident->id],
                [(int)$building->id],
                [(int)$room->id]
            );
        }
    }

    /**
     * 9. Persetujuan izin menyinkronkan presensi menjadi status `izin` sesuai tanggal dan sesi.
     */
    public function testPersetujuanIzinMenyinkronkanPresensiSesuaiTanggalDanSesi(): void
    {
        $users = $this->fetchTable('Users');
        $buildings = $this->fetchTable('Gedungs');
        $rooms = $this->fetchTable('Kamars');
        $izins = $this->fetchTable('Izins');
        $presensis = $this->fetchTable('Presensis');

        [$fasil, $token] = $this->createUserWithToken($users, 'fasil');
        $building = $this->createBuilding($buildings, 'Gedung Sync ' . bin2hex(random_bytes(3)));

        $fasil->gedung_id = $building->id;
        self::assertNotFalse($users->save($fasil));

        $room = $this->createRoom($rooms, (int)$building->id, 'S-101', 1);
        [$residentSemua] = $this->createUserWithToken($users, 'penghuni');
        [$residentSubuh] = $this->createUserWithToken($users, 'penghuni');

        foreach ([$residentSemua, $residentSubuh] as $res) {
            $res->kamar_id = $room->id;
            $res->gedung_id = $building->id;
            $res->lantai = 1;
            self::assertNotFalse($users->save($res));
        }

        $tz = new \DateTimeZone('Asia/Jakarta');
        $day1 = (new \DateTimeImmutable('now', $tz))->format('Y-m-d');
        $day2 = (new \DateTimeImmutable('+1 day', $tz))->format('Y-m-d');
        $dbNow = (new \DateTimeImmutable('now', $tz))->format('Y-m-d H:i:s');

        // Catatan alpa yang sudah ada sebelumnya pada hari-1 subuh harus berubah menjadi 'izin'
        $presensis->saveOrFail($presensis->newEntity([
            'user_id' => $residentSemua->id,
            'tanggal' => $day1,
            'waktu' => '00:00:00',
            'sesi' => 'subuh',
            'status' => 'alpa',
            'created_at' => $dbNow,
            'updated_at' => $dbNow,
        ]));

        $izinSemua = $this->createIzin($izins, (int)$residentSemua->id, 'pulang_kampung', 'semua', $day1, $day2, 'pending');
        $izinSubuh = $this->createIzin($izins, (int)$residentSubuh->id, 'sakit', 'subuh', $day1, $day1, 'pending');

        try {
            // Setujui izin 2 hari sesi 'semua' -> 4 catatan presensi berstatus 'izin' (day1 & day2, subuh & malam)
            $this->authorize($token);
            $this->post('/api/izins/' . $izinSemua->id . '/verify', [
                'status' => 'disetujui',
                'catatan' => 'Sync semua sesi',
            ]);
            $this->assertResponseCode(200);

            $recordsSemua = $presensis->find()
                ->where(['user_id' => $residentSemua->id, 'status' => 'izin'])
                ->all()
                ->toArray();
            self::assertCount(4, $recordsSemua);

            // Setujui izin 1 hari sesi 'subuh' -> hanya sesi 'subuh' yang dibuat, 'malam' tidak dibuat
            $this->authorize($token);
            $this->post('/api/izins/' . $izinSubuh->id . '/verify', [
                'status' => 'disetujui',
                'catatan' => 'Sync sesi subuh',
            ]);
            $this->assertResponseCode(200);

            self::assertTrue($presensis->exists([
                'user_id' => $residentSubuh->id,
                'tanggal' => $day1,
                'sesi' => 'subuh',
                'status' => 'izin',
            ]));
            self::assertFalse($presensis->exists([
                'user_id' => $residentSubuh->id,
                'tanggal' => $day1,
                'sesi' => 'malam',
            ]));
        } finally {
            $this->cleanupTestData(
                [(int)$fasil->id, (int)$residentSemua->id, (int)$residentSubuh->id],
                [(int)$building->id],
                [(int)$room->id]
            );
        }
    }

    /**
     * 10. Fasil dapat menolak izin pending dengan alasan penolakan (dan ditolak bila tanpa alasan).
     */
    public function testFasilDapatMenolakIzinPendingDenganAlasanPenolakan(): void
    {
        $users = $this->fetchTable('Users');
        $buildings = $this->fetchTable('Gedungs');
        $rooms = $this->fetchTable('Kamars');
        $izins = $this->fetchTable('Izins');

        [$fasil, $token] = $this->createUserWithToken($users, 'fasil');
        $building = $this->createBuilding($buildings, 'Gedung Reject ' . bin2hex(random_bytes(3)));

        $fasil->gedung_id = $building->id;
        self::assertNotFalse($users->save($fasil));

        $room = $this->createRoom($rooms, (int)$building->id, 'R-101', 1);
        [$resident] = $this->createUserWithToken($users, 'penghuni');
        $resident->kamar_id = $room->id;
        $resident->gedung_id = $building->id;
        $resident->lantai = 1;
        self::assertNotFalse($users->save($resident));

        $today = $this->jakartaToday();
        $izin = $this->createIzin($izins, (int)$resident->id, 'sakit', 'semua', $today, $today, 'pending');

        try {
            // Penolakan tanpa alasan wajib gagal HTTP 422
            $this->authorize($token);
            $this->post('/api/izins/' . $izin->id . '/verify', [
                'status' => 'ditolak',
                'catatan' => '',
            ]);
            $this->assertResponseCode(422);

            // Penolakan dengan alasan harus berhasil HTTP 200
            $this->authorize($token);
            $this->post('/api/izins/' . $izin->id . '/verify', [
                'status' => 'ditolak',
                'catatan' => 'Surat keterangan tidak jelas',
            ]);
            $this->assertResponseCode(200);

            $updated = $izins->get($izin->id);
            self::assertSame('ditolak', $updated->status);
            self::assertSame('Surat keterangan tidak jelas', $updated->catatan_fasil);
            self::assertSame($fasil->id, $updated->disetujui_oleh);
        } finally {
            $this->cleanupTestData(
                [(int)$fasil->id, (int)$resident->id],
                [(int)$building->id],
                [(int)$room->id]
            );
        }
    }

    /**
     * 11. Penolakan izin tidak menyisakan presensi berstatus `izin` yang terkait.
     */
    public function testPenolakanIzinTidakMenyisakanPresensiBerstatusIzin(): void
    {
        $users = $this->fetchTable('Users');
        $buildings = $this->fetchTable('Gedungs');
        $rooms = $this->fetchTable('Kamars');
        $izins = $this->fetchTable('Izins');
        $presensis = $this->fetchTable('Presensis');

        [$fasil, $token] = $this->createUserWithToken($users, 'fasil');
        $building = $this->createBuilding($buildings, 'Gedung Cleanup Izin ' . bin2hex(random_bytes(3)));

        $fasil->gedung_id = $building->id;
        self::assertNotFalse($users->save($fasil));

        $room = $this->createRoom($rooms, (int)$building->id, 'C-101', 1);
        [$resident] = $this->createUserWithToken($users, 'penghuni');
        $resident->kamar_id = $room->id;
        $resident->gedung_id = $building->id;
        $resident->lantai = 1;
        self::assertNotFalse($users->save($resident));

        $tz = new \DateTimeZone('Asia/Jakarta');
        $today = (new \DateTimeImmutable('now', $tz))->format('Y-m-d');
        $dbNow = (new \DateTimeImmutable('now', $tz))->format('Y-m-d H:i:s');

        // Simulasikan ada presensi status 'izin' terkait pada tanggal & sesi izin
        $presensis->saveOrFail($presensis->newEntity([
            'user_id' => $resident->id,
            'tanggal' => $today,
            'waktu' => '00:00:00',
            'sesi' => 'subuh',
            'status' => 'izin',
            'created_at' => $dbNow,
            'updated_at' => $dbNow,
        ]));

        $izin = $this->createIzin($izins, (int)$resident->id, 'sakit', 'subuh', $today, $today, 'pending');

        try {
            $this->authorize($token);
            $this->post('/api/izins/' . $izin->id . '/verify', [
                'status' => 'ditolak',
                'catatan' => 'Dokumen pendukung tidak valid',
            ]);

            $this->assertResponseCode(200);
            self::assertFalse($presensis->exists([
                'user_id' => $resident->id,
                'tanggal' => $today,
                'sesi' => 'subuh',
                'status' => 'izin',
            ]));
        } finally {
            $this->cleanupTestData(
                [(int)$fasil->id, (int)$resident->id],
                [(int)$building->id],
                [(int)$room->id]
            );
        }
    }

    /**
     * 12. Izin yang sudah diproses tidak dapat diverifikasi kembali.
     */
    public function testIzinYangSudahDiprosesTidakDapatDiverifikasiKembali(): void
    {
        $users = $this->fetchTable('Users');
        $buildings = $this->fetchTable('Gedungs');
        $rooms = $this->fetchTable('Kamars');
        $izins = $this->fetchTable('Izins');

        [$fasil, $token] = $this->createUserWithToken($users, 'fasil');
        $building = $this->createBuilding($buildings, 'Gedung Reverify ' . bin2hex(random_bytes(3)));

        $fasil->gedung_id = $building->id;
        self::assertNotFalse($users->save($fasil));

        $room = $this->createRoom($rooms, (int)$building->id, 'V-101', 1);
        [$resident] = $this->createUserWithToken($users, 'penghuni');
        $resident->kamar_id = $room->id;
        $resident->gedung_id = $building->id;
        $resident->lantai = 1;
        self::assertNotFalse($users->save($resident));

        $today = $this->jakartaToday();
        $processedIzin = $this->createIzin($izins, (int)$resident->id, 'sakit', 'semua', $today, $today, 'disetujui');

        try {
            $this->authorize($token);
            $this->post('/api/izins/' . $processedIzin->id . '/verify', [
                'status' => 'ditolak',
                'catatan' => 'Coba ubah status',
            ]);

            $this->assertResponseCode(422);
            $stillApproved = $izins->get($processedIzin->id);
            self::assertSame('disetujui', $stillApproved->status);
        } finally {
            $this->cleanupTestData(
                [(int)$fasil->id, (int)$resident->id],
                [(int)$building->id],
                [(int)$room->id]
            );
        }
    }

    /**
     * 13. Fasil tidak dapat memverifikasi izin penghuni gedung lain.
     */
    public function testFasilTidakDapatMemverifikasiIzinPenghuniGedungLain(): void
    {
        $users = $this->fetchTable('Users');
        $buildings = $this->fetchTable('Gedungs');
        $rooms = $this->fetchTable('Kamars');
        $izins = $this->fetchTable('Izins');

        [$fasilA, $tokenA] = $this->createUserWithToken($users, 'fasil');
        $buildingA = $this->createBuilding($buildings, 'Gedung Verif A ' . bin2hex(random_bytes(3)));
        $buildingB = $this->createBuilding($buildings, 'Gedung Verif B ' . bin2hex(random_bytes(3)));

        $fasilA->gedung_id = $buildingA->id;
        self::assertNotFalse($users->save($fasilA));

        $roomB = $this->createRoom($rooms, (int)$buildingB->id, 'B-102', 1);
        [$residentB] = $this->createUserWithToken($users, 'penghuni');
        $residentB->kamar_id = $roomB->id;
        $residentB->gedung_id = $buildingB->id;
        $residentB->lantai = 1;
        self::assertNotFalse($users->save($residentB));

        $today = $this->jakartaToday();
        $izinB = $this->createIzin($izins, (int)$residentB->id, 'sakit', 'semua', $today, $today, 'pending');

        try {
            $this->authorize($tokenA);
            $this->post('/api/izins/' . $izinB->id . '/verify', [
                'status' => 'disetujui',
                'catatan' => 'Verifikasi lintas gedung',
            ]);

            $this->assertResponseCode(403);
            $stillPending = $izins->get($izinB->id);
            self::assertSame('pending', $stillPending->status);
        } finally {
            $this->cleanupTestData(
                [(int)$fasilA->id, (int)$residentB->id],
                [(int)$buildingA->id, (int)$buildingB->id],
                [(int)$roomB->id]
            );
        }
    }

    /**
     * 14. Status verifikasi yang tidak valid ditolak.
     */
    public function testStatusVerifikasiYangTidakValidDitolak(): void
    {
        $users = $this->fetchTable('Users');
        $buildings = $this->fetchTable('Gedungs');
        $rooms = $this->fetchTable('Kamars');
        $izins = $this->fetchTable('Izins');

        [$fasil, $token] = $this->createUserWithToken($users, 'fasil');
        $building = $this->createBuilding($buildings, 'Gedung InvalidStatus ' . bin2hex(random_bytes(3)));

        $fasil->gedung_id = $building->id;
        self::assertNotFalse($users->save($fasil));

        $room = $this->createRoom($rooms, (int)$building->id, 'E-101', 1);
        [$resident] = $this->createUserWithToken($users, 'penghuni');
        $resident->kamar_id = $room->id;
        $resident->gedung_id = $building->id;
        $resident->lantai = 1;
        self::assertNotFalse($users->save($resident));

        $today = $this->jakartaToday();
        $izin = $this->createIzin($izins, (int)$resident->id, 'sakit', 'semua', $today, $today, 'pending');

        try {
            $this->authorize($token);
            $this->post('/api/izins/' . $izin->id . '/verify', [
                'status' => 'status_tidak_valid',
                'catatan' => 'Uji status invalid',
            ]);

            $this->assertResponseCode(422);
            $stillPending = $izins->get($izin->id);
            self::assertSame('pending', $stillPending->status);
        } finally {
            $this->cleanupTestData(
                [(int)$fasil->id, (int)$resident->id],
                [(int)$building->id],
                [(int)$room->id]
            );
        }
    }

    /**
     * 15. Filter jenis_izin menemukan seluruh lima kategori dan tetap dibatasi per gedung.
     */
    public function testFilterJenisIzinMenemukanSemuaKategoriDanTetapTerbatasGedung(): void
    {
        $users = $this->fetchTable('Users');
        $buildings = $this->fetchTable('Gedungs');
        $rooms = $this->fetchTable('Kamars');
        $izins = $this->fetchTable('Izins');

        [$fasil, $token] = $this->createUserWithToken($users, 'fasil');
        $buildingA = $this->createBuilding($buildings, 'Gedung Filter A ' . bin2hex(random_bytes(3)));
        $buildingB = $this->createBuilding($buildings, 'Gedung Filter B ' . bin2hex(random_bytes(3)));

        $fasil->gedung_id = $buildingA->id;
        $fasil->lantai = 1;
        self::assertNotFalse($users->save($fasil));

        $roomA1 = $this->createRoom($rooms, (int)$buildingA->id, 'F-101', 1);
        $roomA2 = $this->createRoom($rooms, (int)$buildingA->id, 'F-201', 2);
        $roomB1 = $this->createRoom($rooms, (int)$buildingB->id, 'G-101', 1);

        [$resA1] = $this->createUserWithToken($users, 'penghuni');
        [$resA2] = $this->createUserWithToken($users, 'penghuni');
        [$resB1] = $this->createUserWithToken($users, 'penghuni');

        $resA1->kamar_id = $roomA1->id;
        $resA1->gedung_id = $buildingA->id;
        $resA1->lantai = 1;

        $resA2->kamar_id = $roomA2->id;
        $resA2->gedung_id = $buildingA->id;
        $resA2->lantai = 2;

        $resB1->kamar_id = $roomB1->id;
        $resB1->gedung_id = $buildingB->id;
        $resB1->lantai = 1;

        self::assertNotFalse($users->save($resA1));
        self::assertNotFalse($users->save($resA2));
        self::assertNotFalse($users->save($resB1));

        $tz = new \DateTimeZone('Asia/Jakarta');
        $categories = [
            ['code' => 'pulang_kampung', 'user_id' => (int)$resA1->id, 'offset' => 0],
            ['code' => 'sakit', 'user_id' => (int)$resA2->id, 'offset' => 1],
            ['code' => 'kegiatan_kampus', 'user_id' => (int)$resA1->id, 'offset' => 2],
            ['code' => 'keperluan_keluarga', 'user_id' => (int)$resA2->id, 'offset' => 3],
            ['code' => 'lainnya', 'user_id' => (int)$resA1->id, 'offset' => 4],
        ];

        $createdByCategory = [];
        foreach ($categories as $idx => $cat) {
            $date = (new \DateTimeImmutable('+' . $cat['offset'] . ' day', $tz))->format('Y-m-d');
            $izin = $this->createIzin($izins, $cat['user_id'], $cat['code'], 'semua', $date, $date, 'pending');
            $createdByCategory[$cat['code']] = (int)$izin->id;

            // Izin dengan kategori sama di gedung lain tidak boleh muncul
            $this->createIzin($izins, (int)$resB1->id, $cat['code'], 'semua', $date, $date, 'pending');
        }

        try {
            foreach ($categories as $cat) {
                $code = $cat['code'];
                $this->authorize($token);
                $this->get('/api/izins/list?jenis_izin=' . urlencode($code));

                $this->assertResponseCode(200);
                $payload = json_decode((string)$this->_response->getBody(), true);
                $data = $payload['data'] ?? [];
                $items = $data['data'] ?? [];

                self::assertSame(1, $data['total'] ?? null, "Filter jenis_izin={$code} harus mengembalikan tepat 1 data.");
                self::assertCount(1, $items);
                self::assertSame($createdByCategory[$code], $items[0]['id'] ?? null);
                self::assertSame($code, $items[0]['jenis_izin'] ?? null);
            }
        } finally {
            $this->cleanupTestData(
                [(int)$fasil->id, (int)$resA1->id, (int)$resA2->id, (int)$resB1->id],
                [(int)$buildingA->id, (int)$buildingB->id],
                [(int)$roomA1->id, (int)$roomA2->id, (int)$roomB1->id]
            );
        }
    }

    /**
     * 16. Filter status dan kategori jenis_izin dapat digunakan bersamaan.
     */
    public function testFilterStatusDanKategoriDapatDigunakanBersamaan(): void
    {
        $users = $this->fetchTable('Users');
        $buildings = $this->fetchTable('Gedungs');
        $rooms = $this->fetchTable('Kamars');
        $izins = $this->fetchTable('Izins');

        [$fasil, $token] = $this->createUserWithToken($users, 'fasil');
        $building = $this->createBuilding($buildings, 'Gedung Combo ' . bin2hex(random_bytes(3)));

        $fasil->gedung_id = $building->id;
        $fasil->lantai = 1;
        self::assertNotFalse($users->save($fasil));

        $room = $this->createRoom($rooms, (int)$building->id, 'M-201', 2);
        [$resident] = $this->createUserWithToken($users, 'penghuni');
        $resident->kamar_id = $room->id;
        $resident->gedung_id = $building->id;
        $resident->lantai = 2;
        self::assertNotFalse($users->save($resident));

        $tz = new \DateTimeZone('Asia/Jakarta');
        $day1 = (new \DateTimeImmutable('now', $tz))->format('Y-m-d');
        $day2 = (new \DateTimeImmutable('+1 day', $tz))->format('Y-m-d');
        $day3 = (new \DateTimeImmutable('+2 day', $tz))->format('Y-m-d');

        $pendingPulang = $this->createIzin($izins, (int)$resident->id, 'pulang_kampung', 'semua', $day1, $day1, 'pending');
        $approvedPulang = $this->createIzin($izins, (int)$resident->id, 'pulang_kampung', 'semua', $day2, $day2, 'disetujui');
        $pendingSakit = $this->createIzin($izins, (int)$resident->id, 'sakit', 'semua', $day3, $day3, 'pending');

        try {
            $this->authorize($token);
            $this->get('/api/izins/list?status=pending&jenis_izin=pulang_kampung');

            $this->assertResponseCode(200);
            $payload = json_decode((string)$this->_response->getBody(), true);
            $data = $payload['data'] ?? [];
            $items = $data['data'] ?? [];

            self::assertSame(1, $data['total'] ?? null);
            self::assertCount(1, $items);
            self::assertSame($pendingPulang->id, $items[0]['id'] ?? null);
            self::assertSame('pending', $items[0]['status'] ?? null);
            self::assertSame('pulang_kampung', $items[0]['jenis_izin'] ?? null);

            $returnedIds = array_column($items, 'id');
            self::assertNotContains($approvedPulang->id, $returnedIds);
            self::assertNotContains($pendingSakit->id, $returnedIds);
        } finally {
            $this->cleanupTestData(
                [(int)$fasil->id, (int)$resident->id],
                [(int)$building->id],
                [(int)$room->id]
            );
        }
    }

    private function jakartaToday(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Jakarta')))->format('Y-m-d');
    }

    /**
     * @param \App\Model\Table\UsersTable $users
     * @return array{0: \App\Model\Entity\User, 1: string}
     */
    private function createUserWithToken(
        $users,
        string $role = 'penghuni',
        string $expiry = '+1 hour'
    ): array {
        $now = new \DateTimeImmutable('now', new \DateTimeZone(date_default_timezone_get()));
        $nowString = $now->format('Y-m-d H:i:s');

        $user = $users->newEntity([
            'nama' => 'Verifikasi Izin Test',
            'nim' => 'VI-' . bin2hex(random_bytes(5)),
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
        self::assertNotFalse($this->fetchTable('AuthTokens')->save($tokenRecord));

        return [$user, $token];
    }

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

    private function createRoom($rooms, int $buildingId, string $roomNumber, int $floor)
    {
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

    private function createIzin(
        $izins,
        int $userId,
        string $jenisIzin,
        string $sesi,
        string $startDate,
        string $endDate,
        string $status = 'pending'
    ) {
        $now = (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Jakarta')))->format('Y-m-d H:i:s');

        $izin = $izins->newEntity([
            'user_id' => $userId,
            'jenis_izin' => $jenisIzin,
            'sesi' => $sesi,
            'tanggal_mulai' => $startDate,
            'tanggal_selesai' => $endDate,
            'keterangan' => 'Uji verifikasi izin (' . $status . ')',
            'bukti_file' => 'uploads/izin/test-bukti.jpg',
            'status' => $status,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        self::assertNotFalse($izins->save($izin));

        return $izin;
    }

    /**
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

    private function authorize(string $token): void
    {
        $this->configRequest([
            'headers' => [
                'Authorization' => 'Bearer ' . $token,
            ],
        ]);
    }
}
