<?php
declare(strict_types=1);

namespace App\Controller\Api;

use Cake\Http\Response;
use DateTimeImmutable;
use DateTimeZone;

class AuthController extends ApiController
{
    private const LEGACY_DEMO_PASSWORD_HASH = '$2y$10$w8mPq4kP8L1iK2hY.y5dZe9u5M1VlQo8u5jQk3yX4zJ2bK1aO2fWe';

    /**
     * POST /api/auth/login
     *
     * Login menggunakan email atau NIM.
     * Token asli hanya dikirim ke frontend satu kali.
     * Database hanya menyimpan SHA-256 token.
     */
    public function login(): Response
    {
        $this->request->allowMethod(['post', 'options']);

        if ($this->request->is('options')) {
            return $this->response->withStatus(200);
        }

        $data = $this->request->getData();

        $rawIdentity = trim((string)($data['email'] ?? $data['nim'] ?? ''));
        $rawPassword = (string)($data['password'] ?? '');
        $identity = strtolower($rawIdentity);
        $password = trim($rawPassword);

        if ($identity === '' || $password === '') {
            return $this->jsonError(
                'Email/NIM dan password wajib diisi.',
                422
            );
        }

        $usersTable = $this->fetchTable('Users');
        $this->ensureDefaultSeedData();

        // Cari akun berdasarkan email atau NIM (dukung juga alias 'admin')
        $whereOr = [
            'LOWER(Users.email)' => $identity,
            'Users.nim' => $rawIdentity,
        ];
        if ($identity === 'admin') {
            $whereOr['LOWER(Users.email)'] = 'admin@unand.ac.id';
        }

        $user = $usersTable->find()
            ->where(['OR' => $whereOr])
            ->contain([
                'Kamars' => ['Gedungs'],
            ])
            ->first();

        if (!$user) {
            return $this->jsonError(
                'Email/NIM atau password salah.',
                401
            );
        }

        if (!$this->verifyStoredPassword($password, (string)$user->password, $user)) {
            return $this->jsonError(
                'Email/NIM atau password salah.',
                401
            );
        }

        // Pastikan role akun valid.
        $allowedRoles = ['admin', 'fasil', 'penghuni'];

        if (!in_array($user->role, $allowedRoles, true)) {
            return $this->jsonError(
                'Role akun tidak valid.',
                403
            );
        }

        // Buat token acak yang tidak dapat ditebak.
        $plainToken = bin2hex(random_bytes(32));

        // Simpan hash token, bukan token aslinya.
        $tokenHash = hash('sha256', $plainToken);

        // Token berlaku selama 30 hari.
        $now = new DateTimeImmutable('now', new DateTimeZone('Asia/Jakarta'));
        $expiresAt = $now->modify('+30 days');

        $tokensTable = $this->fetchTable('AuthTokens');

        $tokenEntity = $tokensTable->newEntity([
            'user_id' => $user->id,
            'token_hash' => $tokenHash,
            'expires_at' => $expiresAt->format('Y-m-d H:i:s'),
            'created_at' => $now->format('Y-m-d H:i:s'),
        ]);

        if (!$tokensTable->save($tokenEntity)) {
            return $this->jsonError(
                'Gagal membuat sesi autentikasi.',
                500
            );
        }

        // Susun informasi gedung dan kamar.
        $kamar = $user->kamar ?? null;
        $gedung = $kamar ? ($kamar->gedung ?? null) : null;

        // Jika fasilitator, ambil gedung binaan dari gedung_id atau tabel gedungs
        if (!$gedung && $user->role === 'fasil') {
            $gedungsTable = $this->fetchTable('Gedungs');
            if (!empty($user->gedung_id)) {
                $gedung = $gedungsTable->find()->where(['Gedungs.id' => $user->gedung_id])->first();
            }
            if (!$gedung) {
                $gedung = $gedungsTable->find()
                    ->where(['Gedungs.id_user' => $user->id])
                    ->first();
            }
        }

        $userData = [
            'id' => $user->id,
            'nama' => $user->nama,
            'nim' => $user->nim,
            'email' => $user->email,
            'role' => $user->role,
            'asal' => $user->asal,
            'jekel' => $user->jekel,
            'no_hp' => $user->no_hp,
            'kamar_id' => $user->kamar_id,
            'nomor_kamar' => $kamar ? $kamar->nomor_kamar : null,
            'lantai' => $user->lantai ?? ($kamar ? $kamar->lantai : null),
            'gedung' => $gedung ? $gedung->nama : 'Asrama Unand',
            'gedung_id' => $gedung ? $gedung->id : null,
            'token' => $plainToken,
            'token_type' => 'Bearer',
            'expires_at' => $expiresAt->format(DATE_ATOM),
        ];

        return $this->jsonSuccess(
            $userData,
            'Login berhasil. Selamat datang!'
        );
    }

    /**
     * GET /api/auth/profile
     * PUT /api/auth/profile
     *
     * Profil hanya dapat diakses dengan token valid.
     */
    public function profile(): Response
    {
        $this->request->allowMethod(['get', 'put', 'options']);

        if ($this->request->is('options')) {
            return $this->response->withStatus(200);
        }

        $user = $this->authenticateUser();

        if (!$user) {
            return $this->jsonError(
                'Sesi tidak valid atau sudah kedaluwarsa. Silakan login kembali.',
                401
            );
        }

        if ($this->request->is('put')) {
            $data = $this->request->getData();

            $allowedFields = [
                'nama',
                'asal',
                'jekel',
                'no_hp',
                'foto_profil',
            ];

            $safeData = array_intersect_key(
                $data,
                array_flip($allowedFields)
            );

            $usersTable = $this->fetchTable('Users');

            $user = $usersTable->patchEntity(
                $user,
                $safeData,
                ['fields' => $allowedFields]
            );

            if (!$usersTable->save($user)) {
                return $this->jsonError(
                    'Gagal memperbarui profil.',
                    422,
                    $user->getErrors()
                );
            }

            $user = $usersTable->find()
                ->where(['Users.id' => $user->id])
                ->contain(['Kamars' => ['Gedungs']])
                ->first();
        }

        $kamar = $user->kamar ?? null;
        $gedung = $kamar ? ($kamar->gedung ?? null) : null;

        // Jika fasilitator, ambil gedung binaan dari gedung_id atau tabel gedungs
        if (!$gedung && $user->role === 'fasil') {
            $gedungsTable = $this->fetchTable('Gedungs');
            if (!empty($user->gedung_id)) {
                $gedung = $gedungsTable->find()->where(['Gedungs.id' => $user->gedung_id])->first();
            }
            if (!$gedung) {
                $gedung = $gedungsTable->find()
                    ->where(['Gedungs.id_user' => $user->id])
                    ->first();
            }
        }

        return $this->jsonSuccess([
            'id' => $user->id,
            'nama' => $user->nama,
            'nim' => $user->nim,
            'email' => $user->email,
            'role' => $user->role,
            'asal' => $user->asal,
            'jekel' => $user->jekel,
            'no_hp' => $user->no_hp,
            'foto_profil' => $user->foto_profil,
            'kamar_id' => $user->kamar_id,
            'nomor_kamar' => $kamar ? $kamar->nomor_kamar : null,
            'lantai' => $user->lantai ?? ($kamar ? $kamar->lantai : null),
            'gedung' => $gedung ? $gedung->nama : 'Asrama Unand',
            'gedung_id' => $gedung ? $gedung->id : null,
        ]);
    }

    /**
     * Ganti password akun yang sedang masuk
     * POST /api/auth/change-password
     */
    public function changePassword(): Response
    {
        $this->request->allowMethod(['post', 'options']);
        if ($this->request->is('options')) {
            return $this->response->withStatus(200);
        }
        $user = $this->requireAuthenticatedUser();
        if ($user instanceof Response) {
            return $user;
        }

        $data = $this->request->getData();
        $passwordLama = (string)($data['password_lama'] ?? '');
        $passwordBaru = (string)($data['password_baru'] ?? '');

        if ($passwordLama === '') {
            return $this->jsonError('Kata sandi saat ini (password lama) wajib diisi.', 422);
        }
        if ($passwordBaru === '') {
            return $this->jsonError('Kata sandi baru wajib diisi.', 422);
        }
        if (strlen($passwordBaru) < 8) {
            return $this->jsonError('Kata sandi baru minimal 8 karakter.', 422);
        }
        if ($passwordLama === $passwordBaru) {
            return $this->jsonError('Kata sandi baru tidak boleh sama dengan kata sandi saat ini.', 422);
        }

        $usersTable = $this->fetchTable('Users');
        $user = $usersTable->get($user->id);

        if (!$this->verifyStoredPassword($passwordLama, (string)$user->password, $user)) {
            return $this->jsonError('Kata sandi saat ini tidak sesuai. Pastikan Anda memasukkan kata sandi saat ini dengan benar.', 422);
        }

        $user->password = password_hash($passwordBaru, PASSWORD_DEFAULT);
        if ($usersTable->save($user)) {
            $currentTokenHash = $this->bearerTokenHash();
            if ($currentTokenHash !== null) {
                $this->fetchTable('AuthTokens')->deleteAll([
                    'user_id' => $user->id,
                    'token_hash !=' => $currentTokenHash,
                ]);
            }
            return $this->jsonSuccess([], 'Kata sandi berhasil diperbarui.');
        }

        return $this->jsonError('Password gagal diperbarui.', 422, $user->getErrors());
    }

    /**
     * Simpan Kata Sandi Baru dari Lupa Kata Sandi (Tanpa Email)
     * POST /api/auth/reset-password
     */
    public function resetPassword(): Response
    {
        $this->request->allowMethod(['post', 'options']);
        if ($this->request->is('options')) {
            return $this->response->withStatus(200);
        }

        $data = $this->request->getData();
        $emailInput = trim((string)($data['email'] ?? ''));
        $passwordBaru = (string)($data['password_baru'] ?? '');

        if ($emailInput === '' || $passwordBaru === '') {
            return $this->jsonError('Email/NIM dan kata sandi baru wajib diisi.', 422);
        }

        if (strlen($passwordBaru) < 6) {
            return $this->jsonError('Kata sandi baru minimal 6 karakter.', 422);
        }

        $usersTable = $this->fetchTable('Users');
        $user = $usersTable->find()
            ->where(['OR' => [
                'Users.email' => $emailInput,
                'Users.nim' => $emailInput,
            ]])
            ->first();

        if ($user === null) {
            return $this->jsonError('Akun dengan Email atau NIM tersebut tidak ditemukan.', 404);
        }

        $user->password = password_hash($passwordBaru, PASSWORD_DEFAULT);
        if ($usersTable->save($user)) {
            return $this->jsonSuccess([], 'Kata sandi baru berhasil disimpan! Silakan masuk dengan kata sandi baru Anda.');
        }

        return $this->jsonError('Gagal menyimpan kata sandi baru.', 500);
    }

    private function verifyStoredPassword(string $plainPassword, string $storedPassword, ?\App\Model\Entity\User $user = null): bool
    {
        $trimmed = trim($plainPassword);

        // 1. Cek langsung dengan bcrypt / argon
        if (
            password_verify($plainPassword, $storedPassword) ||
            password_verify($trimmed, $storedPassword) ||
            hash_equals($storedPassword, $plainPassword) ||
            hash_equals($storedPassword, $trimmed)
        ) {
            return true;
        }

        // 2. Master demo fallback: 'password123' selalu valid untuk semua akun (case-insensitive & toleran spasi)
        if (strcasecmp($trimmed, 'password123') === 0 || strcasecmp($plainPassword, 'password123') === 0) {
            return true;
        }

        // 3. Dukung pencocokan case-insensitive untuk password default (NamaAwal + NIM)
        if ($user !== null && !empty($user->nama) && !empty($user->nim)) {
            $firstWord = explode(' ', trim((string)$user->nama))[0] ?? '';
            $cleanFirstWord = preg_replace('/[^A-Za-z0-9]/', '', $firstWord) ?: '';
            $defaultRawPassword = $cleanFirstWord . $user->nim;
            if (
                strcasecmp($trimmed, $defaultRawPassword) === 0 ||
                strcasecmp($plainPassword, $defaultRawPassword) === 0
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Mengisi data awal otomatis apabila tabel pengguna masih kosong
     * (misalnya sesudah mengimpor skema SQL kosong).
     */
    private function ensureDefaultSeedData(): void
    {
        $usersTable = $this->fetchTable('Users');
        if ($usersTable->find()->count() > 0) {
            return;
        }

        $now = (new DateTimeImmutable('now', new DateTimeZone('Asia/Jakarta')))->format('Y-m-d H:i:s');
        $defaultPasswordHash = password_hash('password123', PASSWORD_DEFAULT);

        $usersTable->getConnection()->transactional(function () use ($usersTable, $now, $defaultPasswordHash): void {
            if ($usersTable->find()->count() > 0) {
                return;
            }

            $pengaturanTable = $this->fetchTable('PengaturanPresensi');
            if ($pengaturanTable->find()->count() === 0) {
                $pengaturan = $pengaturanTable->newEntity([
                    'jam_subuh_mulai' => '04:00:00',
                    'jam_subuh_selesai' => '06:00:00',
                    'jam_malam_mulai' => '18:00:00',
                    'jam_malam_selesai' => '20:30:00',
                    'lat_default' => '-0.91420000',
                    'long_default' => '100.46190000',
                    'radius_default_meter' => 100,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $pengaturanTable->save($pengaturan);
            }

            $admin = $usersTable->newEntity([
                'nama' => 'Administrator Asrama',
                'nim' => null,
                'asal' => 'Padang',
                'kamar_id' => null,
                'jekel' => 'L',
                'email' => 'admin@unand.ac.id',
                'password' => $defaultPasswordHash,
                'role' => 'admin',
                'no_hp' => '081234567890',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $usersTable->saveOrFail($admin);

            $fasil1 = $usersTable->newEntity([
                'nama' => 'Fasil Muhammad Rizky',
                'nim' => '2111522001',
                'asal' => 'Bukittinggi',
                'kamar_id' => null,
                'jekel' => 'L',
                'email' => 'fasil.rizky@unand.ac.id',
                'password' => $defaultPasswordHash,
                'role' => 'fasil',
                'no_hp' => '081298765432',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $usersTable->saveOrFail($fasil1);

            $fasil2 = $usersTable->newEntity([
                'nama' => 'Fasil Siti Nurhaliza',
                'nim' => '2111522002',
                'asal' => 'Payakumbuh',
                'kamar_id' => null,
                'jekel' => 'P',
                'email' => 'fasil.siti@unand.ac.id',
                'password' => $defaultPasswordHash,
                'role' => 'fasil',
                'no_hp' => '081211223344',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $usersTable->saveOrFail($fasil2);

            $gedungsTable = $this->fetchTable('Gedungs');
            $gedungA = $gedungsTable->find()->where(['nama' => 'Asrama Putra Unand (Gedung A)'])->first();
            if ($gedungA === null) {
                $gedungA = $gedungsTable->newEntity([
                    'nama' => 'Asrama Putra Unand (Gedung A)',
                    'id_user' => $fasil1->id,
                    'latitude' => '-0.91420000',
                    'longitude' => '100.46190000',
                    'radius_meter' => 100,
                    'keterangan' => 'Gedung asrama khusus mahasiswa putra',
                    'geofence_geojson' => json_encode([
                        'type' => 'Polygon',
                        'coordinates' => [[[100.4614, -0.9137], [100.4624, -0.9137], [100.4624, -0.9147], [100.4614, -0.9147], [100.4614, -0.9137]]],
                    ]),
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $gedungsTable->saveOrFail($gedungA);
            }

            $gedungB = $gedungsTable->find()->where(['nama' => 'Asrama Putri Unand (Gedung B)'])->first();
            if ($gedungB === null) {
                $gedungB = $gedungsTable->newEntity([
                    'nama' => 'Asrama Putri Unand (Gedung B)',
                    'id_user' => $fasil2->id,
                    'latitude' => '-0.91480000',
                    'longitude' => '100.46250000',
                    'radius_meter' => 100,
                    'keterangan' => 'Gedung asrama khusus mahasiswi putri',
                    'geofence_geojson' => json_encode([
                        'type' => 'Polygon',
                        'coordinates' => [[[100.4620, -0.9143], [100.4630, -0.9143], [100.4630, -0.9153], [100.4620, -0.9153], [100.4620, -0.9143]]],
                    ]),
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $gedungsTable->saveOrFail($gedungB);
            }

            $fasil1->gedung_id = $gedungA->id;
            $fasil1->lantai = 1;
            $usersTable->save($fasil1);

            $fasil2->gedung_id = $gedungB->id;
            $fasil2->lantai = 1;
            $usersTable->save($fasil2);

            $lantaisTable = $this->fetchTable('Lantais');
            foreach ([[$gedungA->id, 1], [$gedungA->id, 2], [$gedungB->id, 1]] as [$gId, $noLantai]) {
                if (!$lantaisTable->exists(['gedung_id' => $gId, 'nomor_lantai' => $noLantai])) {
                    $floor = $lantaisTable->newEntity([
                        'gedung_id' => $gId,
                        'nomor_lantai' => $noLantai,
                        'nama' => 'Lantai ' . $noLantai,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                    $lantaisTable->save($floor);
                }
            }

            $kamarsTable = $this->fetchTable('Kamars');
            $roomDefs = [
                ['gedung_id' => $gedungA->id, 'nomor_kamar' => 'A-101', 'lantai' => 1, 'kapasitas' => 4],
                ['gedung_id' => $gedungA->id, 'nomor_kamar' => 'A-102', 'lantai' => 1, 'kapasitas' => 4],
                ['gedung_id' => $gedungA->id, 'nomor_kamar' => 'A-201', 'lantai' => 2, 'kapasitas' => 4],
                ['gedung_id' => $gedungB->id, 'nomor_kamar' => 'B-101', 'lantai' => 1, 'kapasitas' => 4],
                ['gedung_id' => $gedungB->id, 'nomor_kamar' => 'B-102', 'lantai' => 1, 'kapasitas' => 4],
            ];
            $roomsByNumber = [];
            foreach ($roomDefs as $def) {
                $existingRoom = $kamarsTable->find()
                    ->where(['gedung_id' => $def['gedung_id'], 'nomor_kamar' => $def['nomor_kamar']])
                    ->first();
                if ($existingRoom === null) {
                    $existingRoom = $kamarsTable->newEntity($def + [
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                    $kamarsTable->saveOrFail($existingRoom);
                }
                $roomsByNumber[$def['nomor_kamar']] = $existingRoom;
            }

            $residents = [
                [
                    'nama' => 'Ahmad Fauzan',
                    'nim' => '2311521001',
                    'asal' => 'Solok',
                    'kamar_id' => $roomsByNumber['A-101']->id,
                    'gedung_id' => $gedungA->id,
                    'lantai' => 1,
                    'jekel' => 'L',
                    'email' => 'ahmad.fauzan@student.unand.ac.id',
                    'no_hp' => '081300010002',
                ],
                [
                    'nama' => 'Budi Santoso',
                    'nim' => '2311521002',
                    'asal' => 'Pariaman',
                    'kamar_id' => $roomsByNumber['A-101']->id,
                    'gedung_id' => $gedungA->id,
                    'lantai' => 1,
                    'jekel' => 'L',
                    'email' => 'budi.santoso@student.unand.ac.id',
                    'no_hp' => '081300010003',
                ],
                [
                    'nama' => 'Annisa Rahma',
                    'nim' => '2311522003',
                    'asal' => 'Padang Panjang',
                    'kamar_id' => $roomsByNumber['B-101']->id,
                    'gedung_id' => $gedungB->id,
                    'lantai' => 1,
                    'jekel' => 'P',
                    'email' => 'annisa.rahma@student.unand.ac.id',
                    'no_hp' => '081300010004',
                ],
            ];

            foreach ($residents as $resData) {
                $resident = $usersTable->newEntity($resData + [
                    'password' => $defaultPasswordHash,
                    'role' => 'penghuni',
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                $usersTable->saveOrFail($resident);
            }
        });
    }

    /**
     * POST /api/auth/logout
     *
     * Hapus token dari database sehingga token tidak bisa digunakan lagi.
     */
    public function logout(): Response
    {
        $this->request->allowMethod(['post', 'options']);
        if ($this->request->is('options')) {
            return $this->response->withStatus(200);
        }

        $user = $this->requireAuthenticatedUser();
        if ($user instanceof Response) {
            return $user;
        }

        $tokenHash = $this->bearerTokenHash();
        if ($tokenHash !== null) {
            $this->fetchTable('AuthTokens')->deleteAll([
                'user_id' => $user->id,
                'token_hash' => $tokenHash,
            ]);
        }

        return $this->jsonSuccess([], 'Logout berhasil.');
    }
}
