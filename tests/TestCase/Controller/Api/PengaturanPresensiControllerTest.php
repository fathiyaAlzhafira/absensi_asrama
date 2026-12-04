<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller\Api;

use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;

class PengaturanPresensiControllerTest extends TestCase
{
    use IntegrationTestTrait;

    public function testAdminCanConfigureAttendanceScheduleAndRejectInvalidWindows(): void
    {
        $users = $this->fetchTable('Users');
        $schedulesTable = $this->fetchTable('PengaturanPresensi');
        $previousSchedules = $schedulesTable->find()->all()->toArray();
        [$admin, $token] = $this->createAdminWithToken($users);

        try {
            $this->authorize($token);
            $this->get('/api/pengaturan-presensi');
            $this->assertResponseCode(200);
            $current = json_decode((string)$this->_response->getBody(), true);
            self::assertArrayHasKey('jam_subuh_mulai', $current['data'] ?? []);
            self::assertArrayHasKey('jam_subuh_selesai', $current['data'] ?? []);
            self::assertArrayHasKey('jam_malam_mulai', $current['data'] ?? []);
            self::assertArrayHasKey('jam_malam_selesai', $current['data'] ?? []);

            // Admin menyimpan jadwal operasional baru yang valid
            $this->authorize($token);
            $this->put('/api/pengaturan-presensi', [
                'jam_subuh_mulai' => '04:15',
                'jam_subuh_selesai' => '06:00',
                'jam_malam_mulai' => '18:15',
                'jam_malam_selesai' => '20:45',
            ]);
            $this->assertResponseCode(200);
            $updated = json_decode((string)$this->_response->getBody(), true);
            self::assertSame('04:15', $updated['data']['jam_subuh_mulai'] ?? null);
            self::assertSame('20:45', $updated['data']['jam_malam_selesai'] ?? null);

            // Tolak jika jam selesai Subuh <= jam mulai Subuh
            $this->authorize($token);
            $this->put('/api/pengaturan-presensi', [
                'jam_subuh_mulai' => '06:00',
                'jam_subuh_selesai' => '04:30',
                'jam_malam_mulai' => '18:15',
                'jam_malam_selesai' => '20:45',
            ]);
            $this->assertResponseCode(422);

            // Tolak jika jam selesai Malam <= jam mulai Malam
            $this->authorize($token);
            $this->put('/api/pengaturan-presensi', [
                'jam_subuh_mulai' => '04:15',
                'jam_subuh_selesai' => '06:00',
                'jam_malam_mulai' => '20:00',
                'jam_malam_selesai' => '18:30',
            ]);
            $this->assertResponseCode(422);

            // Tolak jika jam mulai Malam bertabrakan dengan jam selesai Subuh
            $this->authorize($token);
            $this->put('/api/pengaturan-presensi', [
                'jam_subuh_mulai' => '04:00',
                'jam_subuh_selesai' => '07:00',
                'jam_malam_mulai' => '06:30',
                'jam_malam_selesai' => '20:30',
            ]);
            $this->assertResponseCode(422);
        } finally {
            $this->fetchTable('AuthTokens')->deleteAll(['user_id' => $admin->id]);
            $users->delete($admin);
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

    /**
     * @param \App\Model\Table\UsersTable $users
     * @return array{0: \App\Model\Entity\User, 1: string}
     */
    private function createAdminWithToken($users): array
    {
        $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        $admin = $users->newEntity([
            'nama' => 'Admin Jadwal Test',
            'nim' => 'AJ-' . bin2hex(random_bytes(5)),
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
