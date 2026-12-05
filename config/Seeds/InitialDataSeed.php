<?php
declare(strict_types=1);

use Cake\Database\Driver\Mysql;
use Cake\Datasource\ConnectionManager;
use Migrations\BaseSeed;

class InitialDataSeed extends BaseSeed
{
    /**
     * Cache nama tabel aktual di database (singular vs plural).
     *
     * @var array<string, string>
     */
    private array $tableMap = [];

    /**
     * Cache daftar kolom per tabel.
     *
     * @var array<string, array<string, bool>>
     */
    private array $columnCache = [];

    /**
     * Mendapatkan koneksi database utama.
     */
    private function connection()
    {
        return ConnectionManager::get('default');
    }

    /**
     * Menentukan nama tabel fisik aktual (mendukung skema singular maupun plural).
     */
    private function tableName(string $logicalName): string
    {
        if (isset($this->tableMap[$logicalName])) {
            return $this->tableMap[$logicalName];
        }

        $candidates = [
            'users' => ['user', 'users'],
            'gedungs' => ['gedung', 'gedungs'],
            'kamars' => ['kamar', 'kamars'],
            'lantais' => ['lantai', 'lantais'],
            'pengaturan_presensi' => ['pengaturan_presensi'],
        ];

        $options = $candidates[$logicalName] ?? [$logicalName];
        $connection = $this->connection();
        $baseTables = [];

        if ($connection->getDriver() instanceof Mysql) {
            $rows = $connection->execute(
                "SELECT TABLE_NAME FROM information_schema.TABLES
                 WHERE TABLE_SCHEMA = DATABASE()
                 AND TABLE_TYPE = 'BASE TABLE'"
            )->fetchAll('assoc');

            foreach ($rows as $row) {
                $baseTables[] = (string)$row['TABLE_NAME'];
            }
        }

        if (empty($baseTables)) {
            $baseTables = $connection->getSchemaCollection()->listTables();
        }

        foreach ($options as $candidate) {
            if (in_array($candidate, $baseTables, true)) {
                $this->tableMap[$logicalName] = $candidate;

                return $candidate;
            }
        }

        $this->tableMap[$logicalName] = $logicalName;

        return $logicalName;
    }

    /**
     * Mengecek apakah kolom tertentu tersedia pada tabel.
     */
    private function hasColumn(string $logicalTable, string $column): bool
    {
        $table = $this->tableName($logicalTable);

        if (!isset($this->columnCache[$table])) {
            $schema = $this->connection()->getSchemaCollection()->describe($table);
            $cols = [];
            foreach ($schema->columns() as $colName) {
                $cols[$colName] = true;
            }
            $this->columnCache[$table] = $cols;
        }

        return isset($this->columnCache[$table][$column]);
    }

    /**
     * Mengambil ID berdasarkan tabel dan kolom tertentu.
     */
    private function findId(
        string $logicalTable,
        string $column,
        string $value
    ): ?int {
        $allowed = [
            'users' => ['email'],
            'gedungs' => ['nama'],
        ];

        if (
            !isset($allowed[$logicalTable]) ||
            !in_array($column, $allowed[$logicalTable], true)
        ) {
            throw new InvalidArgumentException(
                'Tabel atau kolom tidak diizinkan.'
            );
        }

        $table = $this->tableName($logicalTable);

        $row = $this->connection()->execute(
            "SELECT id FROM `{$table}` WHERE `{$column}` = :value LIMIT 1",
            ['value' => $value]
        )->fetch('assoc');

        return $row ? (int)$row['id'] : null;
    }

    /**
     * Mengambil ID hasil INSERT terakhir.
     */
    private function lastInsertId(): int
    {
        $row = $this->connection()
            ->execute('SELECT LAST_INSERT_ID() AS id')
            ->fetch('assoc');

        if (!$row || empty($row['id'])) {
            throw new RuntimeException(
                'Gagal mendapatkan ID data yang baru dimasukkan.'
            );
        }

        return (int)$row['id'];
    }

    /**
     * Mencari ID gedung yang sudah ada berdasarkan nama (tanpa membuat gedung baru).
     */
    private function findExistingGedungId(string $nama): int
    {
        $gedungId = $this->findId('gedungs', 'nama', $nama);

        if ($gedungId === null) {
            throw new RuntimeException(
                "Gedung '{$nama}' tidak ditemukan di database. Pastikan delapan gedung asrama sudah tersedia."
            );
        }

        return $gedungId;
    }

    /**
     * Menghubungkan fasilitator penanggung jawab ke gedung yang sudah ada.
     */
    private function assignGedungFasil(int $gedungId, int $fasilId): void
    {
        $table = $this->tableName('gedungs');
        $now = date('Y-m-d H:i:s');

        $this->connection()->execute(
            "UPDATE `{$table}`
             SET `id_user` = :id_user,
                 `updated_at` = :updated_at
             WHERE `id` = :id",
            [
                'id_user' => $fasilId,
                'updated_at' => $now,
                'id' => $gedungId,
            ]
        );
    }

    /**
     * Memastikan lantai tertentu tersedia untuk gedung tertentu tanpa duplikasi.
     */
    private function ensureLantai(int $gedungId, int $nomorLantai): int
    {
        $connection = $this->connection();
        $table = $this->tableName('lantais');

        $row = $connection->execute(
            "SELECT id FROM `{$table}`
             WHERE gedung_id = :gedung_id
             AND nomor_lantai = :nomor_lantai
             LIMIT 1",
            [
                'gedung_id' => $gedungId,
                'nomor_lantai' => $nomorLantai,
            ]
        )->fetch('assoc');

        if ($row) {
            return (int)$row['id'];
        }

        $now = date('Y-m-d H:i:s');

        $connection->execute(
            "INSERT INTO `{$table}`
            (
                gedung_id,
                nomor_lantai,
                nama,
                created_at,
                updated_at
            )
            VALUES
            (
                :gedung_id,
                :nomor_lantai,
                :nama,
                :created_at,
                :updated_at
            )",
            [
                'gedung_id' => $gedungId,
                'nomor_lantai' => $nomorLantai,
                'nama' => 'Lantai ' . $nomorLantai,
                'created_at' => $now,
                'updated_at' => $now,
            ]
        );

        return $this->lastInsertId();
    }

    /**
     * Memasukkan atau memperbarui akun contoh secara idempotent berdasarkan email.
     */
    private function insertUser(array $user): int
    {
        $connection = $this->connection();
        $table = $this->tableName('users');
        $hasGedungId = $this->hasColumn('users', 'gedung_id');
        $hasLantai = $this->hasColumn('users', 'lantai');
        $now = date('Y-m-d H:i:s');
        $hashedPassword = password_hash(
            $user['password'],
            PASSWORD_DEFAULT
        );

        $existingId = $this->findId(
            'users',
            'email',
            $user['email']
        );

        if ($existingId !== null) {
            $setClauses = [
                '`nama` = :nama',
                '`nim` = :nim',
                '`asal` = :asal',
                '`kamar_id` = :kamar_id',
                '`jekel` = :jekel',
                '`password` = :password',
                '`role` = :role',
                '`no_hp` = :no_hp',
                '`foto_profil` = :foto_profil',
                '`updated_at` = :updated_at',
            ];

            $params = [
                'id' => $existingId,
                'nama' => $user['nama'],
                'nim' => $user['nim'],
                'asal' => $user['asal'],
                'kamar_id' => $user['kamar_id'],
                'jekel' => $user['jekel'],
                'password' => $hashedPassword,
                'role' => $user['role'],
                'no_hp' => $user['no_hp'],
                'foto_profil' => $user['foto_profil'],
                'updated_at' => $now,
            ];

            if ($hasGedungId) {
                $setClauses[] = '`gedung_id` = :gedung_id';
                $params['gedung_id'] = $user['gedung_id'] ?? null;
            }

            if ($hasLantai) {
                $setClauses[] = '`lantai` = :lantai';
                $params['lantai'] = $user['lantai'] ?? null;
            }

            $connection->execute(
                "UPDATE `{$table}` SET " . implode(', ', $setClauses) . ' WHERE `id` = :id',
                $params
            );

            return $existingId;
        }

        $columns = [
            'nama',
            'nim',
            'asal',
            'kamar_id',
        ];
        $params = [
            'nama' => $user['nama'],
            'nim' => $user['nim'],
            'asal' => $user['asal'],
            'kamar_id' => $user['kamar_id'],
            'jekel' => $user['jekel'],
            'email' => $user['email'],
            'password' => $hashedPassword,
            'role' => $user['role'],
            'no_hp' => $user['no_hp'],
            'foto_profil' => $user['foto_profil'],
            'created_at' => $now,
            'updated_at' => $now,
        ];

        if ($hasGedungId) {
            $columns[] = 'gedung_id';
            $params['gedung_id'] = $user['gedung_id'] ?? null;
        }

        if ($hasLantai) {
            $columns[] = 'lantai';
            $params['lantai'] = $user['lantai'] ?? null;
        }

        $columns = array_merge($columns, [
            'jekel',
            'email',
            'password',
            'role',
            'no_hp',
            'foto_profil',
            'created_at',
            'updated_at',
        ]);

        $colSql = implode(', ', array_map(fn($col) => "`{$col}`", $columns));
        $valSql = implode(', ', array_map(fn($col) => ":{$col}", $columns));

        $connection->execute(
            "INSERT INTO `{$table}` ({$colSql}) VALUES ({$valSql})",
            $params
        );

        return $this->lastInsertId();
    }

    /**
     * Memasukkan kamar jika belum tersedia berdasarkan kombinasi gedung_id dan nomor_kamar.
     */
    private function insertKamar(
        int $gedungId,
        string $nomor,
        int $lantai = 1,
        int $kapasitas = 4
    ): int {
        $connection = $this->connection();
        $table = $this->tableName('kamars');

        $row = $connection->execute(
            "SELECT id FROM `{$table}`
             WHERE gedung_id = :gedung_id
             AND nomor_kamar = :nomor_kamar
             LIMIT 1",
            [
                'gedung_id' => $gedungId,
                'nomor_kamar' => $nomor,
            ]
        )->fetch('assoc');

        $now = date('Y-m-d H:i:s');

        if ($row) {
            $existingKamarId = (int)$row['id'];

            $connection->execute(
                "UPDATE `{$table}`
                 SET `lantai` = :lantai,
                     `kapasitas` = :kapasitas,
                     `updated_at` = :updated_at
                 WHERE `id` = :id",
                [
                    'id' => $existingKamarId,
                    'lantai' => $lantai,
                    'kapasitas' => $kapasitas,
                    'updated_at' => $now,
                ]
            );

            return $existingKamarId;
        }

        $connection->execute(
            "INSERT INTO `{$table}`
            (
                gedung_id,
                nomor_kamar,
                lantai,
                kapasitas,
                created_at,
                updated_at
            )
            VALUES
            (
                :gedung_id,
                :nomor_kamar,
                :lantai,
                :kapasitas,
                :created_at,
                :updated_at
            )",
            [
                'gedung_id' => $gedungId,
                'nomor_kamar' => $nomor,
                'lantai' => $lantai,
                'kapasitas' => $kapasitas,
                'created_at' => $now,
                'updated_at' => $now,
            ]
        );

        return $this->lastInsertId();
    }

    /**
     * Memasukkan pengaturan presensi awal jika ID 1 belum tersedia.
     */
    private function insertPengaturan(): void
    {
        $connection = $this->connection();
        $table = $this->tableName('pengaturan_presensi');

        $existing = $connection->execute(
            "SELECT id FROM `{$table}`
             WHERE id = :id LIMIT 1",
            ['id' => 1]
        )->fetch('assoc');

        if ($existing) {
            return;
        }

        $now = date('Y-m-d H:i:s');

        $connection->execute(
            "INSERT INTO `{$table}`
            (
                id,
                jam_subuh_mulai,
                jam_subuh_selesai,
                jam_malam_mulai,
                jam_malam_selesai,
                lat_default,
                long_default,
                radius_default_meter,
                created_at,
                updated_at
            )
            VALUES
            (
                :id,
                :jam_subuh_mulai,
                :jam_subuh_selesai,
                :jam_malam_mulai,
                :jam_malam_selesai,
                :lat_default,
                :long_default,
                :radius_default_meter,
                :created_at,
                :updated_at
            )",
            [
                'id' => 1,
                'jam_subuh_mulai' => '04:00:00',
                'jam_subuh_selesai' => '06:00:00',
                'jam_malam_mulai' => '18:00:00',
                'jam_malam_selesai' => '20:30:00',
                'lat_default' => '-0.91420000',
                'long_default' => '100.46190000',
                'radius_default_meter' => 100,
                'created_at' => $now,
                'updated_at' => $now,
            ]
        );
    }

    /**
     * Menjalankan seluruh proses pengisian data awal.
     */
    public function run(): void
    {
        /*
         * 1. MENGAMBIL ID GEDUNG YANG SUDAH ADA (TANPA MEMBUAT GEDUNG BARU)
         *    Delapan gedung: RPX, Rusunawa, Pupera, Menpera, RMS, Hijau, Oren, Inter
         */
        $rpxId = $this->findExistingGedungId('RPX');
        $rusunawaId = $this->findExistingGedungId('Rusunawa');

        /*
         * 2. MEMBUAT / MEMPERBARUI AKUN ADMIN
         */
        $adminId = $this->insertUser([
            'nama' => 'Administrator Asrama',
            'nim' => null,
            'asal' => null,
            'kamar_id' => null,
            'gedung_id' => null,
            'lantai' => null,
            'jekel' => 'L',
            'email' => 'admin@absensi.test',
            'password' => 'Admin123!',
            'role' => 'admin',
            'no_hp' => null,
            'foto_profil' => null,
        ]);

        /*
         * 3. MEMBUAT / MEMPERBARUI AKUN FASILITATOR
         */
        $fasil1Id = $this->insertUser([
            'nama' => 'Fasilitator Gedung 1',
            'nim' => 'FAS001',
            'asal' => null,
            'kamar_id' => null,
            'gedung_id' => $rpxId,
            'lantai' => null,
            'jekel' => 'L',
            'email' => 'fasil1@absensi.test',
            'password' => 'Fasil123!',
            'role' => 'fasil',
            'no_hp' => null,
            'foto_profil' => null,
        ]);

        $fasil2Id = $this->insertUser([
            'nama' => 'Fasilitator Gedung 2',
            'nim' => 'FAS002',
            'asal' => null,
            'kamar_id' => null,
            'gedung_id' => $rusunawaId,
            'lantai' => null,
            'jekel' => 'P',
            'email' => 'fasil2@absensi.test',
            'password' => 'Fasil123!',
            'role' => 'fasil',
            'no_hp' => null,
            'foto_profil' => null,
        ]);

        /*
         * 4. MENGHUBUNGKAN FASILITATOR DENGAN GEDUNG RPX DAN RUSUNAWA
         *    (Enam gedung lainnya tidak diubah)
         */
        $this->assignGedungFasil($rpxId, $fasil1Id);
        $this->assignGedungFasil($rusunawaId, $fasil2Id);

        /*
         * 5. MEMASTIKAN DATA LANTAI UNTUK RPX DAN RUSUNAWA
         */
        $this->ensureLantai($rpxId, 1);
        $this->ensureLantai($rusunawaId, 1);
        $this->ensureLantai($rusunawaId, 2);

        /*
         * 6. MEMBUAT EMPAT KAMAR PENGUJIAN
         */
        $kamar101Id = $this->insertKamar(
            $rpxId,
            '101',
            1,
            4
        );

        $kamar102Id = $this->insertKamar(
            $rpxId,
            '102',
            1,
            4
        );

        $kamar201Id = $this->insertKamar(
            $rusunawaId,
            '201',
            2,
            4
        );

        $kamar202Id = $this->insertKamar(
            $rusunawaId,
            '202',
            2,
            4
        );

        /*
         * 7. MEMBUAT / MEMPERBARUI DATA PENGHUNI
         */
        $penghuni = [
            [
                'nama' => 'Penghuni Contoh 1',
                'nim' => '2311522001',
                'asal' => 'Padang',
                'kamar_id' => $kamar101Id,
                'gedung_id' => $rpxId,
                'lantai' => 1,
                'jekel' => 'L',
                'email' => 'penghuni1@absensi.test',
                'password' => 'Penghuni123!',
                'role' => 'penghuni',
                'no_hp' => null,
                'foto_profil' => null,
            ],
            [
                'nama' => 'Penghuni Contoh 2',
                'nim' => '2311522002',
                'asal' => 'Bukittinggi',
                'kamar_id' => $kamar102Id,
                'gedung_id' => $rpxId,
                'lantai' => 1,
                'jekel' => 'L',
                'email' => 'penghuni2@absensi.test',
                'password' => 'Penghuni123!',
                'role' => 'penghuni',
                'no_hp' => null,
                'foto_profil' => null,
            ],
            [
                'nama' => 'Penghuni Contoh 3',
                'nim' => '2311522003',
                'asal' => 'Padang Panjang',
                'kamar_id' => $kamar201Id,
                'gedung_id' => $rusunawaId,
                'lantai' => 2,
                'jekel' => 'P',
                'email' => 'penghuni3@absensi.test',
                'password' => 'Penghuni123!',
                'role' => 'penghuni',
                'no_hp' => null,
                'foto_profil' => null,
            ],
            [
                'nama' => 'Penghuni Contoh 4',
                'nim' => '2311522004',
                'asal' => 'Solok',
                'kamar_id' => $kamar202Id,
                'gedung_id' => $rusunawaId,
                'lantai' => 2,
                'jekel' => 'P',
                'email' => 'penghuni4@absensi.test',
                'password' => 'Penghuni123!',
                'role' => 'penghuni',
                'no_hp' => null,
                'foto_profil' => null,
            ],
        ];

        foreach ($penghuni as $user) {
            $this->insertUser($user);
        }

        /*
         * 8. MEMBUAT PENGATURAN PRESENSI
         */
        $this->insertPengaturan();

        /*
         * 9. MENAMPILKAN HASIL
         */
        echo "\n========================================\n";
        echo " DATA AWAL ABSENSI ASRAMA DIPROSES\n";
        echo "========================================\n";
        echo "Admin ID                 : {$adminId}\n";
        echo "Fasilitator RPX ID       : {$fasil1Id}\n";
        echo "Fasilitator Rusunawa ID  : {$fasil2Id}\n";
        echo "Gedung RPX ID            : {$rpxId}\n";
        echo "Gedung Rusunawa ID       : {$rusunawaId}\n";
        echo "Kamar 101 (RPX) ID       : {$kamar101Id}\n";
        echo "Kamar 102 (RPX) ID       : {$kamar102Id}\n";
        echo "Kamar 201 (Rusunawa) ID  : {$kamar201Id}\n";
        echo "Kamar 202 (Rusunawa) ID  : {$kamar202Id}\n";
        echo "Jumlah penghuni contoh   : " . count($penghuni) . "\n";
        echo "Pengaturan presensi      : ID 1\n";
        echo "========================================\n";
    }
}
