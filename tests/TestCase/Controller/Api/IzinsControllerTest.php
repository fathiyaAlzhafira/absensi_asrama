<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller\Api;

use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;

class IzinsControllerTest extends TestCase
{
    use IntegrationTestTrait;
    use ApiAuthTestTrait;

    public function testResidentCanSubmitAndCancelPendingPermit(): void
    {
        [$gedung, $kamar] = $this->createBuildingAndRoom();
        [$resident, $token] = $this->createUserWithToken('penghuni', [
            'kamar_id' => $kamar->id,
            'gedung_id' => $gedung->id,
            'lantai' => $kamar->lantai,
        ]);

        $tomorrow = (new \DateTimeImmutable('+2 days', new \DateTimeZone('Asia/Jakarta')))->format('Y-m-d');
        $dayAfter = (new \DateTimeImmutable('+3 days', new \DateTimeZone('Asia/Jakarta')))->format('Y-m-d');

        // Ajukan izin valid -> HTTP 201, status pending
        $this->authorize($token);
        $this->post('/api/izins', [
            'jenis_izin' => 'sakit',
            'sesi' => 'semua',
            'tanggal_mulai' => $tomorrow,
            'tanggal_selesai' => $dayAfter,
            'keterangan' => 'Sakit demam',
            'bukti_file' => 'uploads/izin/test_bukti.jpg',
        ]);
        $this->assertResponseCode(201);
        $created = $this->decodeJson();
        self::assertSame('success', $created['status']);
        self::assertSame('pending', $created['data']['status']);
        $izinId = $created['data']['id'];

        // Cek daftar izin milik penghuni
        $this->authorize($token);
        $this->get('/api/izins/my-permits');
        $this->assertResponseCode(200);
        $myPermits = $this->decodeJson();
        self::assertNotEmpty($myPermits['data']);

        // Batalkan izin berstatus pending -> HTTP 200
        $this->authorize($token);
        $this->delete('/api/izins/' . $izinId);
        $this->assertResponseCode(200);

        $this->fetchTable('Izins')->deleteAll(['user_id' => $resident->id]);
        $this->fetchTable('AuthTokens')->deleteAll(['user_id' => $resident->id]);
        $this->fetchTable('Users')->delete($resident);
        $this->fetchTable('Kamars')->delete($kamar);
        $this->fetchTable('Gedungs')->delete($gedung);
    }

    public function testBackdatedPermitIsRejectedWith422(): void
    {
        [$resident, $token] = $this->createUserWithToken('penghuni');
        $yesterday = (new \DateTimeImmutable('-1 day', new \DateTimeZone('Asia/Jakarta')))->format('Y-m-d');

        $this->authorize($token);
        $this->post('/api/izins', [
            'jenis_izin' => 'pulang_kampung',
            'sesi' => 'semua',
            'tanggal_mulai' => $yesterday,
            'tanggal_selesai' => $yesterday,
            'keterangan' => 'Lupa ajukan kemarin',
            'bukti_file' => 'uploads/izin/test_bukti.jpg',
        ]);
        $this->assertResponseCode(422);
        $body = $this->decodeJson();
        self::assertSame('error', $body['status']);
        self::assertStringContainsString('lampau', strtolower((string)$body['message']));

        $this->fetchTable('AuthTokens')->deleteAll(['user_id' => $resident->id]);
        $this->fetchTable('Users')->delete($resident);
    }

    public function testFasilCanViewPendingPermitsApproveRejectAndPreventResidentCancel(): void
    {
        [$fasil, $fasilToken] = $this->createUserWithToken('fasil');
        [$gedung, $kamar] = $this->createBuildingAndRoom($fasil->id);
        $users = $this->fetchTable('Users');
        $fasil->gedung_id = $gedung->id;
        $users->save($fasil);

        [$resident, $residentToken] = $this->createUserWithToken('penghuni', [
            'kamar_id' => $kamar->id,
            'gedung_id' => $gedung->id,
            'lantai' => $kamar->lantai,
        ]);

        // Penghuni ajukan 2 izin untuk tanggal berbeda
        $d1 = (new \DateTimeImmutable('+5 days', new \DateTimeZone('Asia/Jakarta')))->format('Y-m-d');
        $d2 = (new \DateTimeImmutable('+7 days', new \DateTimeZone('Asia/Jakarta')))->format('Y-m-d');

        $this->authorize($residentToken);
        $this->post('/api/izins', [
            'jenis_izin' => 'kegiatan_kampus',
            'sesi' => 'semua',
            'tanggal_mulai' => $d1,
            'tanggal_selesai' => $d1,
            'keterangan' => 'Lomba Nasional',
            'bukti_file' => 'uploads/izin/test1.pdf',
        ]);
        $this->assertResponseCode(201);
        $izin1Id = $this->decodeJson()['data']['id'];

        $this->authorize($residentToken);
        $this->post('/api/izins', [
            'jenis_izin' => 'lainnya',
            'sesi' => 'semua',
            'tanggal_mulai' => $d2,
            'tanggal_selesai' => $d2,
            'keterangan' => 'Acara tidak jelas',
            'bukti_file' => 'uploads/izin/test2.jpg',
        ]);
        $this->assertResponseCode(201);
        $izin2Id = $this->decodeJson()['data']['id'];

        // Penghuni tidak boleh akses endpoint pending fasil -> HTTP 403
        $this->authorize($residentToken);
        $this->get('/api/izins/pending');
        $this->assertResponseCode(403);

        // Fasil melihat daftar izin pending -> HTTP 200
        $this->authorize($fasilToken);
        $this->get('/api/izins/pending');
        $this->assertResponseCode(200);
        $pendingBody = $this->decodeJson();
        self::assertGreaterThanOrEqual(2, count($pendingBody['data']));

        // Fasil menyetujui izin #1 -> HTTP 200
        $this->authorize($fasilToken);
        $this->post('/api/izins/' . $izin1Id . '/verify', [
            'status' => 'disetujui',
            'catatan' => 'Disetujui sesuai surat tugas',
        ]);
        $this->assertResponseCode(200);
        $approvedBody = $this->decodeJson();
        self::assertSame('disetujui', $approvedBody['data']['status']);

        // Penghuni tidak bisa membatalkan izin yang sudah diverifikasi -> HTTP 422
        $this->authorize($residentToken);
        $this->delete('/api/izins/' . $izin1Id);
        $this->assertResponseCode(422);

        // Fasil menolak izin #2 dengan catatan -> HTTP 200
        $this->authorize($fasilToken);
        $this->post('/api/izins/' . $izin2Id . '/verify', [
            'status' => 'ditolak',
            'catatan' => 'Bukti lampiran kurang valid',
        ]);
        $this->assertResponseCode(200);
        $rejectedBody = $this->decodeJson();
        self::assertSame('ditolak', $rejectedBody['data']['status']);
        self::assertSame('Bukti lampiran kurang valid', $rejectedBody['data']['catatan_fasil']);

        // Penghuni juga tidak boleh membatalkan izin yang sudah ditolak -> HTTP 422
        $this->authorize($residentToken);
        $this->delete('/api/izins/' . $izin2Id);
        $this->assertResponseCode(422);

        // Penghuni tidak boleh memverifikasi izin -> HTTP 403
        $this->authorize($residentToken);
        $this->post('/api/izins/' . $izin1Id . '/verify', ['status' => 'disetujui']);
        $this->assertResponseCode(403);

        $this->fetchTable('Presensis')->deleteAll(['user_id' => $resident->id]);
        $this->fetchTable('Izins')->deleteAll(['user_id' => $resident->id]);
        $this->fetchTable('AuthTokens')->deleteAll(['user_id IN' => [$resident->id, $fasil->id]]);
        $this->fetchTable('Users')->deleteAll(['id IN' => [$resident->id, $fasil->id]]);
        $this->fetchTable('Kamars')->delete($kamar);
        $this->fetchTable('Gedungs')->delete($gedung);
    }
}
