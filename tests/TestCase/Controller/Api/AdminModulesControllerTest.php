<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller\Api;

use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;

class AdminModulesControllerTest extends TestCase
{
    use IntegrationTestTrait;
    use ApiAuthTestTrait;

    public function testAdminCanManageUsers(): void
    {
        [$admin, $adminToken] = $this->createUserWithToken('admin');
        [$gedung, $kamar] = $this->createBuildingAndRoom();

        // List users
        $this->authorize($adminToken);
        $this->get('/api/users');
        $this->assertResponseCode(200);

        // Create resident user
        $nim = str_pad((string)random_int(1000000000, 9999999999), 10, '0', STR_PAD_LEFT);
        $email = 'created.' . bin2hex(random_bytes(3)) . '@student.unand.ac.id';
        $this->authorize($adminToken);
        $this->post('/api/users/add', [
            'nama' => 'Mahasiswa Baru',
            'email' => $email,
            'nim' => $nim,
            'role' => 'penghuni',
            'jekel' => 'L',
            'kamar_id' => $kamar->id,
            'asal' => 'Padang Panjang',
        ]);
        $this->assertResponseCode(201);
        $created = $this->decodeJson();
        self::assertSame('success', $created['status']);
        $newUserId = $created['data']['id'];

        // Update user
        $this->authorize($adminToken);
        $this->put('/api/users/' . $newUserId, [
            'nama' => 'Mahasiswa Diperbarui',
            'asal' => 'Payakumbuh',
        ]);
        $this->assertResponseCode(200);
        $updated = $this->decodeJson();
        self::assertSame('Mahasiswa Diperbarui', $updated['data']['nama']);

        // Delete user
        $this->authorize($adminToken);
        $this->delete('/api/users/' . $newUserId . '/delete');
        $this->assertResponseCode(200);

        $this->fetchTable('AuthTokens')->deleteAll(['user_id' => $admin->id]);
        $this->fetchTable('Users')->delete($admin);
        $this->fetchTable('Kamars')->delete($kamar);
        $this->fetchTable('Gedungs')->delete($gedung);
    }

    public function testAdminCanUpdatePresensiScheduleAndFetchDashboardStats(): void
    {
        [$admin, $adminToken] = $this->createUserWithToken('admin');
        $pengaturanTable = $this->fetchTable('PengaturanPresensi');
        $existing = $pengaturanTable->find()->orderBy(['id' => 'ASC'])->first();
        $original = $existing ? $existing->toArray() : null;

        // GET jadwal
        $this->authorize($adminToken);
        $this->get('/api/pengaturan-presensi');
        $this->assertResponseCode(200);

        // PUT jadwal valid
        $this->authorize($adminToken);
        $this->put('/api/pengaturan-presensi', [
            'jam_subuh_mulai' => '04:30',
            'jam_subuh_selesai' => '06:15',
            'jam_malam_mulai' => '18:30',
            'jam_malam_selesai' => '21:00',
        ]);
        $this->assertResponseCode(200);
        $scheduleRes = $this->decodeJson();
        self::assertSame('04:30', $scheduleRes['data']['jam_subuh_mulai']);
        self::assertSame('21:00', $scheduleRes['data']['jam_malam_selesai']);

        // PUT jadwal invalid (jam selesai sebelum jam mulai) -> 422
        $this->authorize($adminToken);
        $this->put('/api/pengaturan-presensi', [
            'jam_subuh_mulai' => '06:00',
            'jam_subuh_selesai' => '05:00',
            'jam_malam_mulai' => '18:00',
            'jam_malam_selesai' => '20:30',
        ]);
        $this->assertResponseCode(422);

        // GET Admin Dashboard stats -> 200
        $this->authorize($adminToken);
        $this->get('/api/admin/dashboard/stats');
        $this->assertResponseCode(200);
        $statsBody = $this->decodeJson();
        self::assertSame('success', $statsBody['status']);

        // Restore original schedule
        $currentRecord = $pengaturanTable->find()->orderBy(['id' => 'ASC'])->first();
        if ($original !== null && $currentRecord !== null) {
            $pengaturanTable->patchEntity($currentRecord, [
                'jam_subuh_mulai' => $original['jam_subuh_mulai'],
                'jam_subuh_selesai' => $original['jam_subuh_selesai'],
                'jam_malam_mulai' => $original['jam_malam_mulai'],
                'jam_malam_selesai' => $original['jam_malam_selesai'],
            ]);
            $pengaturanTable->save($currentRecord);
        } elseif ($currentRecord !== null) {
            $pengaturanTable->delete($currentRecord);
        }

        $this->fetchTable('AuthTokens')->deleteAll(['user_id' => $admin->id]);
        $this->fetchTable('Users')->delete($admin);
    }

    public function testNonAdminCannotAccessAdminEndpoints(): void
    {
        [$resident, $residentToken] = $this->createUserWithToken('penghuni');
        [$fasil, $fasilToken] = $this->createUserWithToken('fasil');

        foreach ([$residentToken, $fasilToken] as $token) {
            $this->authorize($token);
            $this->post('/api/users/add', ['nama' => 'Unauthorized']);
            $this->assertResponseCode(403);

            $this->authorize($token);
            $this->put('/api/pengaturan-presensi', [
                'jam_subuh_mulai' => '04:00',
                'jam_subuh_selesai' => '06:00',
                'jam_malam_mulai' => '18:00',
                'jam_malam_selesai' => '20:30',
            ]);
            $this->assertResponseCode(403);

            $this->authorize($token);
            $this->get('/api/admin/dashboard/stats');
            $this->assertResponseCode(403);

            $this->authorize($token);
            $this->get('/api/kamars');
            $this->assertResponseCode(403);
        }

        // Penghuni juga ditolak mengakses daftar user
        $this->authorize($residentToken);
        $this->get('/api/users');
        $this->assertResponseCode(403);

        $this->fetchTable('AuthTokens')->deleteAll(['user_id IN' => [$resident->id, $fasil->id]]);
        $this->fetchTable('Users')->deleteAll(['id IN' => [$resident->id, $fasil->id]]);
    }
}
