<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller\Api;

use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;

class PresensisControllerTest extends TestCase
{
    use IntegrationTestTrait;
    use ApiAuthTestTrait;

    public function testResidentCanFetchTodayStatusAndHistory(): void
    {
        [$gedung, $kamar] = $this->createBuildingAndRoom();
        [$resident, $token] = $this->createUserWithToken('penghuni', [
            'kamar_id' => $kamar->id,
            'gedung_id' => $gedung->id,
            'lantai' => $kamar->lantai,
        ]);

        // GET /api/presensis/today-status
        $this->authorize($token);
        $this->get('/api/presensis/today-status');
        $this->assertResponseCode(200);
        $statusBody = $this->decodeJson();
        self::assertSame('success', $statusBody['status']);
        self::assertArrayHasKey('today', $statusBody['data']);
        self::assertArrayHasKey('subuh', $statusBody['data']);
        self::assertArrayHasKey('malam', $statusBody['data']);
        self::assertArrayHasKey('jadwal', $statusBody['data']);

        // GET /api/presensis/my-history
        $this->authorize($token);
        $this->get('/api/presensis/my-history');
        $this->assertResponseCode(200);
        $historyBody = $this->decodeJson();
        self::assertSame('success', $historyBody['status']);
        self::assertIsArray($historyBody['data']);

        $this->fetchTable('Presensis')->deleteAll(['user_id' => $resident->id]);
        $this->fetchTable('AuthTokens')->deleteAll(['user_id' => $resident->id]);
        $this->fetchTable('Users')->delete($resident);
        $this->fetchTable('Kamars')->delete($kamar);
        $this->fetchTable('Gedungs')->delete($gedung);
    }

    public function testAttendanceOutsideBuildingPolygonIsRejected(): void
    {
        [$gedung, $kamar] = $this->createBuildingAndRoom();
        [$resident, $token] = $this->createUserWithToken('penghuni', [
            'kamar_id' => $kamar->id,
            'gedung_id' => $gedung->id,
            'lantai' => $kamar->lantai,
        ]);

        // Set jadwal sementara agar waktu WIB saat ini berada dalam sesi aktif (subuh atau malam)
        $pengaturanTable = $this->fetchTable('PengaturanPresensi');
        $existingSchedule = $pengaturanTable->find()->orderBy(['id' => 'ASC'])->first();
        $originalValues = $existingSchedule ? $existingSchedule->toArray() : null;

        $nowWib = new \DateTimeImmutable('now', new \DateTimeZone('Asia/Jakarta'));
        $hour = (int)$nowWib->format('G');
        $activeSesi = $hour < 12 ? 'subuh' : 'malam';

        $scheduleData = [
            'jam_subuh_mulai' => '00:00:00',
            'jam_subuh_selesai' => '12:00:00',
            'jam_malam_mulai' => '12:00:00',
            'jam_malam_selesai' => '23:59:00',
            'lat_default' => '-0.91420000',
            'long_default' => '100.46190000',
            'radius_default_meter' => 100,
        ];

        if ($existingSchedule !== null) {
            $pengaturanTable->patchEntity($existingSchedule, $scheduleData);
            self::assertNotFalse($pengaturanTable->save($existingSchedule));
        } else {
            $existingSchedule = $pengaturanTable->newEntity($scheduleData);
            self::assertNotFalse($pengaturanTable->save($existingSchedule));
        }

        // Kirim presensi dengan koordinat jauh di luar poligon gedung
        $this->authorize($token);
        $this->post('/api/presensis', [
            'sesi' => $activeSesi,
            'lat' => -6.200000,
            'long' => 106.816666,
            'foto_wajah' => 'data:image/jpeg;base64,/9j/4AAQSkZJRgABAQEASABIAAD/',
        ]);
        $this->assertResponseCode(422);
        $errorBody = $this->decodeJson();
        self::assertSame('error', $errorBody['status']);
        self::assertStringContainsString('luar area gedung', strtolower((string)$errorBody['message']));

        // Restore schedule
        if ($originalValues !== null) {
            $pengaturanTable->patchEntity($existingSchedule, [
                'jam_subuh_mulai' => $originalValues['jam_subuh_mulai'],
                'jam_subuh_selesai' => $originalValues['jam_subuh_selesai'],
                'jam_malam_mulai' => $originalValues['jam_malam_mulai'],
                'jam_malam_selesai' => $originalValues['jam_malam_selesai'],
            ]);
            $pengaturanTable->save($existingSchedule);
        } else {
            $pengaturanTable->delete($existingSchedule);
        }

        $this->fetchTable('AuthTokens')->deleteAll(['user_id' => $resident->id]);
        $this->fetchTable('Users')->delete($resident);
        $this->fetchTable('Kamars')->delete($kamar);
        $this->fetchTable('Gedungs')->delete($gedung);
    }

    public function testNonResidentCannotSubmitAttendance(): void
    {
        [$fasil, $fasilToken] = $this->createUserWithToken('fasil');

        $this->authorize($fasilToken);
        $this->post('/api/presensis', []);
        $this->assertResponseCode(403);

        $this->fetchTable('AuthTokens')->deleteAll(['user_id' => $fasil->id]);
        $this->fetchTable('Users')->delete($fasil);
    }
}
