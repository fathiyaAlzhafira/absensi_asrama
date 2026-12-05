<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller\Api;

use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;

class ResidentPresensiHistoryTest extends TestCase
{
    use IntegrationTestTrait;

    public function testTodayStatusAndMyHistoryRejectMissingOrExpiredToken(): void
    {
        $users = $this->fetchTable('Users');
        [$resident, $expiredToken] = $this->createUserWithToken($users, 'penghuni', '-1 hour');

        try {
            // Tanpa token ditolak HTTP 401
            $this->get('/api/presensis/today-status');
            $this->assertResponseCode(401);

            $this->get('/api/presensis/my-history');
            $this->assertResponseCode(401);

            // Token kedaluwarsa ditolak HTTP 401
            $this->authorize($expiredToken);
            $this->get('/api/presensis/today-status');
            $this->assertResponseCode(401);

            $this->authorize($expiredToken);
            $this->get('/api/presensis/my-history');
            $this->assertResponseCode(401);
        } finally {
            $this->fetchTable('AuthTokens')->deleteAll(['user_id' => $resident->id]);
            $users->delete($resident);
        }
    }

    public function testTodayStatusReturnsSubuhAndMalamWithActivePermit(): void
    {
        $tz = new \DateTimeZone('Asia/Jakarta');
        $now = new \DateTimeImmutable('now', $tz);
        $today = $now->format('Y-m-d');
        $dbNow = $now->format('Y-m-d H:i:s');

        $users = $this->fetchTable('Users');
        $presensis = $this->fetchTable('Presensis');
        $izins = $this->fetchTable('Izins');

        [$resident, $token] = $this->createUserWithToken($users, 'penghuni');

        $subuhRecord = $presensis->newEntity([
            'user_id' => $resident->id,
            'tanggal' => $today,
            'waktu' => '04:45:00',
            'sesi' => 'subuh',
            'status' => 'hadir',
            'created_at' => $dbNow,
            'updated_at' => $dbNow,
        ]);
        self::assertNotFalse($presensis->save($subuhRecord));

        $activePermit = $izins->newEntity([
            'user_id' => $resident->id,
            'jenis_izin' => 'kegiatan_kampus',
            'sesi' => 'malam',
            'tanggal_mulai' => $today,
            'tanggal_selesai' => $today,
            'keterangan' => 'Rapat himpunan malam',
            'bukti_file' => 'uploads/izin/test-malam.jpg',
            'status' => 'disetujui',
            'created_at' => $dbNow,
            'updated_at' => $dbNow,
        ]);
        self::assertNotFalse($izins->save($activePermit));

        try {
            $this->authorize($token);
            $this->get('/api/presensis/today-status');
            $this->assertResponseCode(200);

            $body = json_decode((string)$this->_response->getBody(), true);
            $data = $body['data'] ?? [];
            self::assertSame('success', $body['status'] ?? null);
            self::assertSame($today, $data['today'] ?? null);
            self::assertSame('hadir', $data['subuh']['status'] ?? null);
            self::assertSame('04:45', $data['subuh']['waktu'] ?? null);
            self::assertSame('izin', $data['malam']['status'] ?? null);
            self::assertArrayHasKey('jadwal', $data);
        } finally {
            $presensis->deleteAll(['user_id' => $resident->id]);
            $izins->deleteAll(['user_id' => $resident->id]);
            $this->fetchTable('AuthTokens')->deleteAll(['user_id' => $resident->id]);
            $users->delete($resident);
        }
    }

    public function testMyHistoryReturnsOnlyAuthenticatedResidentRecordsSortedByLatestDate(): void
    {
        $tz = new \DateTimeZone('Asia/Jakarta');
        $now = new \DateTimeImmutable('now', $tz);
        $dbNow = $now->format('Y-m-d H:i:s');
        $yesterday = $now->modify('-1 day')->format('Y-m-d');
        $twoDaysAgo = $now->modify('-2 days')->format('Y-m-d');

        $users = $this->fetchTable('Users');
        $presensis = $this->fetchTable('Presensis');

        [$resident, $token] = $this->createUserWithToken($users, 'penghuni');
        [$otherResident] = $this->createUserWithToken($users, 'penghuni');

        $records = [
            [
                'user_id' => $resident->id,
                'tanggal' => $twoDaysAgo,
                'waktu' => '04:50:00',
                'sesi' => 'subuh',
                'status' => 'hadir',
                'created_at' => $dbNow,
                'updated_at' => $dbNow,
            ],
            [
                'user_id' => $resident->id,
                'tanggal' => $twoDaysAgo,
                'waktu' => '19:15:00',
                'sesi' => 'malam',
                'status' => 'hadir',
                'created_at' => $dbNow,
                'updated_at' => $dbNow,
            ],
            [
                'user_id' => $resident->id,
                'tanggal' => $yesterday,
                'waktu' => '04:40:00',
                'sesi' => 'subuh',
                'status' => 'hadir',
                'created_at' => $dbNow,
                'updated_at' => $dbNow,
            ],
            [
                'user_id' => $resident->id,
                'tanggal' => $yesterday,
                'waktu' => '19:00:00',
                'sesi' => 'malam',
                'status' => 'hadir',
                'created_at' => $dbNow,
                'updated_at' => $dbNow,
            ],
            [
                'user_id' => $otherResident->id,
                'tanggal' => $yesterday,
                'waktu' => '05:00:00',
                'sesi' => 'subuh',
                'status' => 'hadir',
                'created_at' => $dbNow,
                'updated_at' => $dbNow,
            ],
        ];
        foreach ($records as $item) {
            self::assertNotFalse($presensis->save($presensis->newEntity($item)));
        }

        try {
            $this->authorize($token);
            $this->get('/api/presensis/my-history');
            $this->assertResponseCode(200);

            $body = json_decode((string)$this->_response->getBody(), true);
            $items = $body['data'] ?? [];
            self::assertSame('success', $body['status'] ?? null);
            self::assertNotEmpty($items);

            $dates = [];
            foreach ($items as $row) {
                self::assertSame($resident->id, $row['user_id'] ?? null);
                $dates[] = substr((string)($row['tanggal'] ?? ''), 0, 10);
            }

            $sortedDates = $dates;
            rsort($sortedDates);
            self::assertSame($sortedDates, $dates);
            self::assertContains($yesterday, $dates);
            self::assertContains($twoDaysAgo, $dates);
        } finally {
            $presensis->deleteAll(['user_id IN' => [$resident->id, $otherResident->id]]);
            $this->fetchTable('AuthTokens')->deleteAll(['user_id IN' => [$resident->id, $otherResident->id]]);
            $users->delete($resident);
            $users->delete($otherResident);
        }
    }

    /**
     * @param \App\Model\Table\UsersTable $users
     * @return array{0: \App\Model\Entity\User, 1: string}
     */
    private function createUserWithToken($users, string $role = 'penghuni', string $expiry = '+1 hour'): array
    {
        $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        $user = $users->newEntity([
            'nama' => 'Resident History Test',
            'nim' => 'RH-' . bin2hex(random_bytes(5)),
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
