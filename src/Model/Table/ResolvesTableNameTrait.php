<?php
declare(strict_types=1);

namespace App\Model\Table;

trait ResolvesTableNameTrait
{
    /**
     * Cache daftar nama tabel yang tersedia per koneksi database.
     *
     * @var array<string, array<string, bool>>
     */
    private static array $resolvedTablesCache = [];

    /**
     * Flag agar inisialisasi skema otomatis dan pengecekan kolom hanya dijalankan sekali per request.
     */
    private static bool $schemaChecked = false;
    private static bool $usersColumnsChecked = false;

    /**
     * Memilih nama tabel yang benar-benar ada di database aktif,
     * sehingga mendukung baik skema plural (users, auth_tokens, ...)
     * maupun skema singular (user, auth_token, ...).
     * Apabila database baru masih kosong atau ada tabel inti yang belum terbuat,
     * seluruh tabel & data awal akan otomatis dibuat.
     */
    protected function resolveTableName(string $plural, string $singular): string
    {
        try {
            $connection = $this->getConnection();
            $configName = $connection->configName();

            if (!isset(self::$resolvedTablesCache[$configName])) {
                self::$resolvedTablesCache[$configName] = $this->loadTableMap($connection);
            }

            $available = self::$resolvedTablesCache[$configName];

            if (!self::$schemaChecked && $this->isCoreSchemaMissing($available)) {
                self::$schemaChecked = true;
                $this->ensureDatabaseSchemaInitialized($connection);
                $available = $this->loadTableMap($connection);
                self::$resolvedTablesCache[$configName] = $available;
            } else {
                self::$schemaChecked = true;
            }

            $singularLower = strtolower($singular);
            $pluralLower = strtolower($plural);

            if (isset($available[$singularLower])) {
                return $singular;
            }
            if (isset($available[$pluralLower])) {
                return $plural;
            }
        } catch (\Throwable) {
            // Gunakan fallback plural bila koneksi/inspeksi skema belum tersedia.
        }

        return $plural;
    }

    /**
     * Pastikan kolom gedung_id dan lantai tersedia pada tabel user/users aktif
     * apabila migrasi AddGedungAndLantaiToUsers belum sempat dijalankan.
     */
    protected function ensureUsersExtraColumns(string $tableName): void
    {
        if (self::$usersColumnsChecked) {
            return;
        }
        self::$usersColumnsChecked = true;

        try {
            if (!in_array($tableName, ['user', 'users'], true)) {
                return;
            }

            $connection = $this->getConnection();
            $columns = $connection->execute("SHOW COLUMNS FROM `{$tableName}`")->fetchAll('assoc');
            $existing = [];
            foreach ($columns as $col) {
                $field = strtolower((string)($col['Field'] ?? $col['field'] ?? ''));
                if ($field !== '') {
                    $existing[$field] = true;
                }
            }

            $added = false;
            if (!isset($existing['gedung_id'])) {
                $connection->execute(
                    sprintf(
                        'ALTER TABLE `%s` ADD COLUMN `gedung_id` INT UNSIGNED NULL DEFAULT NULL AFTER `kamar_id`',
                        $tableName
                    )
                );
                $added = true;
            }

            if (!isset($existing['lantai'])) {
                $connection->execute(
                    sprintf(
                        'ALTER TABLE `%s` ADD COLUMN `lantai` INT NULL DEFAULT NULL AFTER `gedung_id`',
                        $tableName
                    )
                );
                $added = true;
            }

            if ($added && class_exists(\Cake\Cache\Cache::class)) {
                \Cake\Cache\Cache::clear('_cake_model_');
            }
        } catch (\Throwable) {
            // Abaikan jika gagal memeriksa/menambah kolom (mis. hak akses atau koneksi tes).
        }
    }

    /**
     * @return array<string, bool>
     */
    private function loadTableMap(object $connection): array
    {
        $tables = $connection->getSchemaCollection()->listTables();
        $map = [];
        foreach ($tables as $table) {
            $map[strtolower((string)$table)] = true;
        }

        return $map;
    }

    /**
     * Cek apakah ada tabel inti yang belum ada (baik versi singular maupun plural).
     *
     * @param array<string, bool> $available
     */
    private function isCoreSchemaMissing(array $available): bool
    {
        $pairs = [
            ['gedung', 'gedungs'],
            ['kamar', 'kamars'],
            ['lantai', 'lantais'],
            ['user', 'users'],
            ['presensi', 'presensis'],
            ['izin', 'izins'],
            ['pengaturan_presensi', 'pengaturan_presensi'],
            ['auth_token', 'auth_tokens'],
        ];

        foreach ($pairs as [$singular, $plural]) {
            if (!isset($available[$singular]) && !isset($available[$plural])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Membuat seluruh 8 tabel utama serta data awal apabila database baru masih kosong.
     */
    private function ensureDatabaseSchemaInitialized(object $connection): void
    {
        $ddlStatements = [
            "CREATE TABLE IF NOT EXISTS `gedung` (
                `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                `nama` VARCHAR(100) NOT NULL,
                `id_user` INT UNSIGNED NULL,
                `latitude` DECIMAL(10, 8) NULL,
                `longitude` DECIMAL(11, 8) NULL,
                `radius_meter` INT UNSIGNED NOT NULL DEFAULT 100,
                `keterangan` TEXT NULL,
                `geofence_geojson` TEXT NULL,
                `is_active` TINYINT(1) NOT NULL DEFAULT 1,
                `created_at` DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
                `updated_at` DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            "CREATE TABLE IF NOT EXISTS `kamar` (
                `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                `gedung_id` INT UNSIGNED NOT NULL,
                `nomor_kamar` VARCHAR(20) NOT NULL,
                `lantai` INT NOT NULL DEFAULT 1,
                `kapasitas` INT NOT NULL DEFAULT 4,
                `created_at` DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
                `updated_at` DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                CONSTRAINT `fk_kamar_gedung` FOREIGN KEY (`gedung_id`) REFERENCES `gedung` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            "CREATE TABLE IF NOT EXISTS `lantai` (
                `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                `gedung_id` INT UNSIGNED NOT NULL,
                `nomor_lantai` INT UNSIGNED NOT NULL,
                `nama` VARCHAR(80) NOT NULL DEFAULT 'Lantai 1',
                `created_at` DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
                `updated_at` DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                CONSTRAINT `fk_lantai_gedung` FOREIGN KEY (`gedung_id`) REFERENCES `gedung` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            "CREATE TABLE IF NOT EXISTS `user` (
                `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                `nama` VARCHAR(100) NOT NULL,
                `nim` VARCHAR(20) NULL UNIQUE,
                `asal` VARCHAR(100) NULL,
                `kamar_id` INT UNSIGNED NULL,
                `gedung_id` INT UNSIGNED NULL,
                `lantai` INT NULL,
                `jekel` ENUM('L', 'P') NOT NULL,
                `email` VARCHAR(100) NOT NULL UNIQUE,
                `password` VARCHAR(255) NOT NULL,
                `role` ENUM('admin', 'fasil', 'penghuni') NOT NULL DEFAULT 'penghuni',
                `no_hp` VARCHAR(20) NULL,
                `foto_profil` VARCHAR(255) NULL,
                `created_at` DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
                `updated_at` DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                CONSTRAINT `fk_user_kamar` FOREIGN KEY (`kamar_id`) REFERENCES `kamar` (`id`) ON DELETE SET NULL ON UPDATE CASCADE,
                CONSTRAINT `fk_user_gedung` FOREIGN KEY (`gedung_id`) REFERENCES `gedung` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            "CREATE TABLE IF NOT EXISTS `presensi` (
                `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                `user_id` INT UNSIGNED NOT NULL,
                `tanggal` DATE NOT NULL,
                `waktu` TIME NOT NULL,
                `sesi` ENUM('subuh', 'malam') NOT NULL,
                `lat` DECIMAL(10, 8) NULL,
                `long` DECIMAL(11, 8) NULL,
                `status` ENUM('hadir', 'terlambat', 'izin', 'alpa') NOT NULL DEFAULT 'hadir',
                `foto_wajah` VARCHAR(255) NULL,
                `keterangan` TEXT NULL,
                `created_at` DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
                `updated_at` DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY `unique_user_tanggal_sesi` (`user_id`, `tanggal`, `sesi`),
                CONSTRAINT `fk_presensi_user` FOREIGN KEY (`user_id`) REFERENCES `user` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            "CREATE TABLE IF NOT EXISTS `izin` (
                `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                `user_id` INT UNSIGNED NOT NULL,
                `jenis_izin` ENUM('sakit', 'pulang_kampung', 'kegiatan_kampus', 'keperluan_keluarga', 'lainnya') NOT NULL,
                `sesi` ENUM('semua', 'subuh', 'malam') NOT NULL DEFAULT 'semua',
                `tanggal_mulai` DATE NOT NULL,
                `tanggal_selesai` DATE NOT NULL,
                `keterangan` TEXT NOT NULL,
                `bukti_file` VARCHAR(255) NOT NULL,
                `status` ENUM('pending', 'disetujui', 'ditolak') NOT NULL DEFAULT 'pending',
                `catatan_fasil` TEXT NULL,
                `disetujui_oleh` INT UNSIGNED NULL,
                `created_at` DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
                `updated_at` DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                CONSTRAINT `fk_izin_user` FOREIGN KEY (`user_id`) REFERENCES `user` (`id`) ON DELETE CASCADE ON UPDATE CASCADE,
                CONSTRAINT `fk_izin_fasil` FOREIGN KEY (`disetujui_oleh`) REFERENCES `user` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            "CREATE TABLE IF NOT EXISTS `pengaturan_presensi` (
                `id` INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                `jam_subuh_mulai` TIME NOT NULL DEFAULT '04:00:00',
                `jam_subuh_selesai` TIME NOT NULL DEFAULT '06:00:00',
                `jam_malam_mulai` TIME NOT NULL DEFAULT '18:00:00',
                `jam_malam_selesai` TIME NOT NULL DEFAULT '20:30:00',
                `lat_default` DECIMAL(10, 8) NOT NULL DEFAULT -0.91420000,
                `long_default` DECIMAL(11, 8) NOT NULL DEFAULT 100.46190000,
                `radius_default_meter` INT UNSIGNED NOT NULL DEFAULT 100,
                `created_at` DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
                `updated_at` DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

            "CREATE TABLE IF NOT EXISTS `auth_token` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `user_id` INT UNSIGNED NOT NULL,
                `token_hash` VARCHAR(64) NOT NULL,
                `expires_at` DATETIME NOT NULL,
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                CONSTRAINT `fk_auth_token_user` FOREIGN KEY (`user_id`) REFERENCES `user` (`id`) ON DELETE CASCADE ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        ];

        foreach ($ddlStatements as $sql) {
            $connection->execute($sql);
        }

        try {
            $connection->execute(
                'ALTER TABLE `gedung` ADD CONSTRAINT `fk_gedung_user` FOREIGN KEY (`id_user`) REFERENCES `user` (`id`) ON DELETE SET NULL ON UPDATE CASCADE'
            );
        } catch (\Throwable) {
            // Constraint sudah ada.
        }

        $this->seedInitialDataSql($connection);

        if (class_exists(\Cake\Cache\Cache::class)) {
            try {
                \Cake\Cache\Cache::clear('_cake_model_');
            } catch (\Throwable) {
            }
        }
    }

    /**
     * Mengisi data awal langsung via koneksi SQL apabila tabel user & gedung baru dibuat.
     */
    private function seedInitialDataSql(object $connection): void
    {
        try {
            $userCountRow = $connection->execute('SELECT COUNT(*) AS cnt FROM `user`')->fetch('assoc');
            if ((int)($userCountRow['cnt'] ?? 0) > 0) {
                return;
            }

            $now = (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Jakarta')))->format('Y-m-d H:i:s');
            $hash = password_hash('password123', PASSWORD_DEFAULT);

            $connection->transactional(function () use ($connection, $now, $hash): void {
                $recheck = $connection->execute('SELECT COUNT(*) AS cnt FROM `user`')->fetch('assoc');
                if ((int)($recheck['cnt'] ?? 0) > 0) {
                    return;
                }

                $cfgCount = $connection->execute('SELECT COUNT(*) AS cnt FROM `pengaturan_presensi`')->fetch('assoc');
                if ((int)($cfgCount['cnt'] ?? 0) === 0) {
                    $connection->execute(
                        'INSERT INTO `pengaturan_presensi` (`jam_subuh_mulai`, `jam_subuh_selesai`, `jam_malam_mulai`, `jam_malam_selesai`, `lat_default`, `long_default`, `radius_default_meter`, `created_at`, `updated_at`)
                         VALUES (:sm, :ss, :mm, :ms, :lat, :lng, :rad, :ca, :ua)',
                        [
                            'sm' => '04:00:00',
                            'ss' => '06:00:00',
                            'mm' => '18:00:00',
                            'ms' => '20:30:00',
                            'lat' => '-0.91420000',
                            'lng' => '100.46190000',
                            'rad' => 100,
                            'ca' => $now,
                            'ua' => $now,
                        ]
                    );
                }

                $insertUser = function (array $u) use ($connection, $now, $hash): int {
                    $connection->execute(
                        'INSERT INTO `user` (`nama`, `nim`, `asal`, `kamar_id`, `gedung_id`, `lantai`, `jekel`, `email`, `password`, `role`, `no_hp`, `created_at`, `updated_at`)
                         VALUES (:nama, :nim, :asal, :kamar_id, :gedung_id, :lantai, :jekel, :email, :password, :role, :no_hp, :ca, :ua)',
                        [
                            'nama' => $u['nama'],
                            'nim' => $u['nim'],
                            'asal' => $u['asal'],
                            'kamar_id' => $u['kamar_id'],
                            'gedung_id' => $u['gedung_id'],
                            'lantai' => $u['lantai'],
                            'jekel' => $u['jekel'],
                            'email' => $u['email'],
                            'password' => $hash,
                            'role' => $u['role'],
                            'no_hp' => $u['no_hp'],
                            'ca' => $now,
                            'ua' => $now,
                        ]
                    );
                    $idRow = $connection->execute('SELECT LAST_INSERT_ID() AS id')->fetch('assoc');

                    return (int)($idRow['id'] ?? 0);
                };

                $insertUser([
                    'nama' => 'Administrator Asrama',
                    'nim' => null,
                    'asal' => 'Padang',
                    'kamar_id' => null,
                    'gedung_id' => null,
                    'lantai' => null,
                    'jekel' => 'L',
                    'email' => 'admin@unand.ac.id',
                    'role' => 'admin',
                    'no_hp' => '081234567890',
                ]);

                $fasil1Id = $insertUser([
                    'nama' => 'Fasil Muhammad Rizky',
                    'nim' => '2111522001',
                    'asal' => 'Bukittinggi',
                    'kamar_id' => null,
                    'gedung_id' => null,
                    'lantai' => null,
                    'jekel' => 'L',
                    'email' => 'fasil.rizky@unand.ac.id',
                    'role' => 'fasil',
                    'no_hp' => '081298765432',
                ]);

                $fasil2Id = $insertUser([
                    'nama' => 'Fasil Siti Nurhaliza',
                    'nim' => '2111522002',
                    'asal' => 'Payakumbuh',
                    'kamar_id' => null,
                    'gedung_id' => null,
                    'lantai' => null,
                    'jekel' => 'P',
                    'email' => 'fasil.siti@unand.ac.id',
                    'role' => 'fasil',
                    'no_hp' => '081211223344',
                ]);

                $connection->execute(
                    'INSERT INTO `gedung` (`nama`, `id_user`, `latitude`, `longitude`, `radius_meter`, `keterangan`, `geofence_geojson`, `is_active`, `created_at`, `updated_at`)
                     VALUES (:nama, :id_user, :lat, :lng, :rad, :ket, :geo, :active, :ca, :ua)',
                    [
                        'nama' => 'Asrama Putra Unand (Gedung A)',
                        'id_user' => $fasil1Id,
                        'lat' => '-0.91420000',
                        'lng' => '100.46190000',
                        'rad' => 100,
                        'ket' => 'Gedung asrama khusus mahasiswa putra',
                        'geo' => json_encode([
                            'type' => 'Polygon',
                            'coordinates' => [[[100.4614, -0.9137], [100.4624, -0.9137], [100.4624, -0.9147], [100.4614, -0.9147], [100.4614, -0.9137]]],
                        ]),
                        'active' => 1,
                        'ca' => $now,
                        'ua' => $now,
                    ]
                );
                $gedungAId = (int)($connection->execute('SELECT LAST_INSERT_ID() AS id')->fetch('assoc')['id'] ?? 0);

                $connection->execute(
                    'INSERT INTO `gedung` (`nama`, `id_user`, `latitude`, `longitude`, `radius_meter`, `keterangan`, `geofence_geojson`, `is_active`, `created_at`, `updated_at`)
                     VALUES (:nama, :id_user, :lat, :lng, :rad, :ket, :geo, :active, :ca, :ua)',
                    [
                        'nama' => 'Asrama Putri Unand (Gedung B)',
                        'id_user' => $fasil2Id,
                        'lat' => '-0.91480000',
                        'lng' => '100.46250000',
                        'rad' => 100,
                        'ket' => 'Gedung asrama khusus mahasiswi putri',
                        'geo' => json_encode([
                            'type' => 'Polygon',
                            'coordinates' => [[[100.4620, -0.9143], [100.4630, -0.9143], [100.4630, -0.9153], [100.4620, -0.9153], [100.4620, -0.9143]]],
                        ]),
                        'active' => 1,
                        'ca' => $now,
                        'ua' => $now,
                    ]
                );
                $gedungBId = (int)($connection->execute('SELECT LAST_INSERT_ID() AS id')->fetch('assoc')['id'] ?? 0);

                $connection->execute('UPDATE `user` SET `gedung_id` = :gid, `lantai` = 1 WHERE `id` = :uid', ['gid' => $gedungAId, 'uid' => $fasil1Id]);
                $connection->execute('UPDATE `user` SET `gedung_id` = :gid, `lantai` = 1 WHERE `id` = :uid', ['gid' => $gedungBId, 'uid' => $fasil2Id]);

                foreach ([[$gedungAId, 1], [$gedungAId, 2], [$gedungBId, 1]] as [$gId, $noLantai]) {
                    $connection->execute(
                        'INSERT INTO `lantai` (`gedung_id`, `nomor_lantai`, `nama`, `created_at`, `updated_at`)
                         VALUES (:gid, :no, :nama, :ca, :ua)',
                        ['gid' => $gId, 'no' => $noLantai, 'nama' => 'Lantai ' . $noLantai, 'ca' => $now, 'ua' => $now]
                    );
                }

                $roomsByNo = [];
                $rooms = [
                    [$gedungAId, 'A-101', 1],
                    [$gedungAId, 'A-102', 1],
                    [$gedungAId, 'A-201', 2],
                    [$gedungBId, 'B-101', 1],
                    [$gedungBId, 'B-102', 1],
                ];
                foreach ($rooms as [$gId, $noKamar, $lt]) {
                    $connection->execute(
                        'INSERT INTO `kamar` (`gedung_id`, `nomor_kamar`, `lantai`, `kapasitas`, `created_at`, `updated_at`)
                         VALUES (:gid, :no, :lt, 4, :ca, :ua)',
                        ['gid' => $gId, 'no' => $noKamar, 'lt' => $lt, 'ca' => $now, 'ua' => $now]
                    );
                    $roomsByNo[$noKamar] = (int)($connection->execute('SELECT LAST_INSERT_ID() AS id')->fetch('assoc')['id'] ?? 0);
                }

                $insertUser([
                    'nama' => 'Ahmad Fauzan',
                    'nim' => '2311521001',
                    'asal' => 'Solok',
                    'kamar_id' => $roomsByNo['A-101'],
                    'gedung_id' => $gedungAId,
                    'lantai' => 1,
                    'jekel' => 'L',
                    'email' => 'ahmad.fauzan@student.unand.ac.id',
                    'role' => 'penghuni',
                    'no_hp' => '081300010002',
                ]);

                $insertUser([
                    'nama' => 'Budi Santoso',
                    'nim' => '2311521002',
                    'asal' => 'Pariaman',
                    'kamar_id' => $roomsByNo['A-101'],
                    'gedung_id' => $gedungAId,
                    'lantai' => 1,
                    'jekel' => 'L',
                    'email' => 'budi.santoso@student.unand.ac.id',
                    'role' => 'penghuni',
                    'no_hp' => '081300010003',
                ]);

                $insertUser([
                    'nama' => 'Annisa Rahma',
                    'nim' => '2311522003',
                    'asal' => 'Padang Panjang',
                    'kamar_id' => $roomsByNo['B-101'],
                    'gedung_id' => $gedungBId,
                    'lantai' => 1,
                    'jekel' => 'P',
                    'email' => 'annisa.rahma@student.unand.ac.id',
                    'role' => 'penghuni',
                    'no_hp' => '081300010004',
                ]);
            });
        } catch (\Throwable) {
            // Jika gagal, AuthController::ensureDefaultSeedData() akan menangani saat login.
        }
    }
}
