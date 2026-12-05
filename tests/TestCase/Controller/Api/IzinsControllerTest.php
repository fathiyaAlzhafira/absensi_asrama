<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller\Api;

use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;

class IzinsControllerTest extends TestCase
{
    use IntegrationTestTrait;

    public function testResidentCanSubmitValidPermitWithPendingStatus(): void
    {
        $tz = new \DateTimeZone('Asia/Jakarta');
        $startDate = (new \DateTimeImmutable('+2 days', $tz))->format('Y-m-d');
        $endDate = (new \DateTimeImmutable('+3 days', $tz))->format('Y-m-d');

        $users = $this->fetchTable('Users');
        $izins = $this->fetchTable('Izins');
        [$resident, $token] = $this->createUserWithToken($users, 'penghuni');

        try {
            $this->authorize($token);
            $this->post('/api/izins', [
                'jenis_izin' => 'sakit',
                'sesi' => 'semua',
                'tanggal_mulai' => $startDate,
                'tanggal_selesai' => $endDate,
                'keterangan' => 'Sakit demam',
                'bukti_file' => 'uploads/izin/test_bukti.jpg',
            ]);
            $this->assertResponseCode(201);

            $body = json_decode((string)$this->_response->getBody(), true);
            self::assertSame('success', $body['status'] ?? null);
            self::assertSame('pending', $body['data']['status'] ?? null);
            self::assertSame($resident->id, $body['data']['user_id'] ?? null);
            self::assertSame('sakit', $body['data']['jenis_izin'] ?? null);
        } finally {
            $izins->deleteAll(['user_id' => $resident->id]);
            $this->fetchTable('AuthTokens')->deleteAll(['user_id' => $resident->id]);
            $users->delete($resident);
        }
    }

    public function testPermitRejectsPastDateOrEndDateBeforeStartDate(): void
    {
        $tz = new \DateTimeZone('Asia/Jakarta');
        $yesterday = (new \DateTimeImmutable('-1 day', $tz))->format('Y-m-d');
        $startDate = (new \DateTimeImmutable('+4 days', $tz))->format('Y-m-d');
        $earlierEndDate = (new \DateTimeImmutable('+2 days', $tz))->format('Y-m-d');

        $users = $this->fetchTable('Users');
        $izins = $this->fetchTable('Izins');
        [$resident, $token] = $this->createUserWithToken($users, 'penghuni');

        try {
            // Tanggal lampau ditolak HTTP 422
            $this->authorize($token);
            $this->post('/api/izins', [
                'jenis_izin' => 'pulang_kampung',
                'sesi' => 'semua',
                'tanggal_mulai' => $yesterday,
                'tanggal_selesai' => $yesterday,
                'keterangan' => 'Pengajuan tanggal lampau',
                'bukti_file' => 'uploads/izin/test_bukti.jpg',
            ]);
            $this->assertResponseCode(422);

            // Tanggal selesai lebih awal dari tanggal mulai ditolak HTTP 422
            $this->authorize($token);
            $this->post('/api/izins', [
                'jenis_izin' => 'kegiatan_kampus',
                'sesi' => 'semua',
                'tanggal_mulai' => $startDate,
                'tanggal_selesai' => $earlierEndDate,
                'keterangan' => 'Rentang tanggal tidak valid',
                'bukti_file' => 'uploads/izin/test_bukti.jpg',
            ]);
            $this->assertResponseCode(422);
        } finally {
            $izins->deleteAll(['user_id' => $resident->id]);
            $this->fetchTable('AuthTokens')->deleteAll(['user_id' => $resident->id]);
            $users->delete($resident);
        }
    }

    public function testMyPermitsReturnsOnlyAuthenticatedResidentPermits(): void
    {
        $tz = new \DateTimeZone('Asia/Jakarta');
        $now = new \DateTimeImmutable('now', $tz);
        $dbNow = $now->format('Y-m-d H:i:s');
        $d1 = $now->modify('+2 days')->format('Y-m-d');
        $d2 = $now->modify('+3 days')->format('Y-m-d');

        $users = $this->fetchTable('Users');
        $izins = $this->fetchTable('Izins');
        [$resident, $token] = $this->createUserWithToken($users, 'penghuni');
        [$otherResident] = $this->createUserWithToken($users, 'penghuni');

        $ownPermit = $izins->newEntity([
            'user_id' => $resident->id,
            'jenis_izin' => 'sakit',
            'sesi' => 'semua',
            'tanggal_mulai' => $d1,
            'tanggal_selesai' => $d1,
            'keterangan' => 'Izin milik penghuni login',
            'bukti_file' => 'uploads/izin/own.jpg',
            'status' => 'pending',
            'created_at' => $dbNow,
            'updated_at' => $dbNow,
        ]);
        $otherPermit = $izins->newEntity([
            'user_id' => $otherResident->id,
            'jenis_izin' => 'pulang_kampung',
            'sesi' => 'semua',
            'tanggal_mulai' => $d2,
            'tanggal_selesai' => $d2,
            'keterangan' => 'Izin milik penghuni lain',
            'bukti_file' => 'uploads/izin/other.jpg',
            'status' => 'pending',
            'created_at' => $dbNow,
            'updated_at' => $dbNow,
        ]);
        self::assertNotFalse($izins->save($ownPermit));
        self::assertNotFalse($izins->save($otherPermit));

        try {
            $this->authorize($token);
            $this->get('/api/izins/my-permits');
            $this->assertResponseCode(200);

            $body = json_decode((string)$this->_response->getBody(), true);
            $items = $body['data'] ?? [];
            self::assertSame('success', $body['status'] ?? null);
            self::assertCount(1, $items);
            self::assertSame($ownPermit->id, $items[0]['id'] ?? null);
            self::assertSame($resident->id, $items[0]['user_id'] ?? null);
        } finally {
            $izins->deleteAll(['user_id IN' => [$resident->id, $otherResident->id]]);
            $this->fetchTable('AuthTokens')->deleteAll(['user_id IN' => [$resident->id, $otherResident->id]]);
            $users->delete($resident);
            $users->delete($otherResident);
        }
    }

    public function testResidentCanCancelPendingPermitAndCannotCancelVerifiedPermit(): void
    {
        $tz = new \DateTimeZone('Asia/Jakarta');
        $now = new \DateTimeImmutable('now', $tz);
        $dbNow = $now->format('Y-m-d H:i:s');
        $d1 = $now->modify('+5 days')->format('Y-m-d');
        $d2 = $now->modify('+7 days')->format('Y-m-d');

        $users = $this->fetchTable('Users');
        $izins = $this->fetchTable('Izins');
        [$resident, $token] = $this->createUserWithToken($users, 'penghuni');

        $pendingPermit = $izins->newEntity([
            'user_id' => $resident->id,
            'jenis_izin' => 'kegiatan_kampus',
            'sesi' => 'semua',
            'tanggal_mulai' => $d1,
            'tanggal_selesai' => $d1,
            'keterangan' => 'Izin pending untuk dibatalkan',
            'bukti_file' => 'uploads/izin/pending.jpg',
            'status' => 'pending',
            'created_at' => $dbNow,
            'updated_at' => $dbNow,
        ]);
        $verifiedPermit = $izins->newEntity([
            'user_id' => $resident->id,
            'jenis_izin' => 'sakit',
            'sesi' => 'semua',
            'tanggal_mulai' => $d2,
            'tanggal_selesai' => $d2,
            'keterangan' => 'Izin sudah disetujui',
            'bukti_file' => 'uploads/izin/verified.jpg',
            'status' => 'disetujui',
            'created_at' => $dbNow,
            'updated_at' => $dbNow,
        ]);
        self::assertNotFalse($izins->save($pendingPermit));
        self::assertNotFalse($izins->save($verifiedPermit));

        try {
            // Pembatalan izin berstatus pending berhasil HTTP 200
            $this->authorize($token);
            $this->delete('/api/izins/' . $pendingPermit->id);
            $this->assertResponseCode(200);
            self::assertFalse($izins->exists(['id' => $pendingPermit->id]));

            // Pembatalan izin yang sudah diverifikasi ditolak HTTP 422
            $this->authorize($token);
            $this->delete('/api/izins/' . $verifiedPermit->id);
            $this->assertResponseCode(422);
            self::assertTrue($izins->exists(['id' => $verifiedPermit->id]));
        } finally {
            $izins->deleteAll(['user_id' => $resident->id]);
            $this->fetchTable('AuthTokens')->deleteAll(['user_id' => $resident->id]);
            $users->delete($resident);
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
            'nama' => 'Resident Permit Test',
            'nim' => 'IZ-' . bin2hex(random_bytes(5)),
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
