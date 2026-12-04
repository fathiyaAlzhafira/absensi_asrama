<?php
declare(strict_types=1);

use Migrations\BaseMigration;

class AddGedungAndLantaiToUsers extends BaseMigration
{
    public function up(): void
    {
        $table = $this->table('users');
        if (!$table->hasColumn('gedung_id')) {
            $table->addColumn('gedung_id', 'integer', [
                'default' => null,
                'limit' => 10,
                'null' => true,
                'signed' => false,
                'after' => 'kamar_id',
            ]);
        }
        if (!$table->hasColumn('lantai')) {
            $table->addColumn('lantai', 'integer', [
                'default' => null,
                'null' => true,
                'after' => 'gedung_id',
            ]);
        }
        $table->update();

        // Sinkronisasi data gedung_id dan lantai untuk penghuni yang sudah memiliki kamar
        $this->execute(
            'UPDATE users SET '
            . 'gedung_id = (SELECT kamars.gedung_id FROM kamars WHERE kamars.id = users.kamar_id), '
            . 'lantai = (SELECT kamars.lantai FROM kamars WHERE kamars.id = users.kamar_id) '
            . 'WHERE kamar_id IS NOT NULL'
        );

        // Sinkronisasi data gedung_id untuk fasil jika sebelumnya terdaftar di gedungs.id_user
        $this->execute(
            "UPDATE users SET gedung_id = (SELECT gedungs.id FROM gedungs WHERE gedungs.id_user = users.id LIMIT 1) "
            . "WHERE role = 'fasil' AND EXISTS (SELECT 1 FROM gedungs WHERE gedungs.id_user = users.id)"
        );
    }

    public function down(): void
    {
        $table = $this->table('users');
        if ($table->hasColumn('lantai')) {
            $table->removeColumn('lantai');
        }
        if ($table->hasColumn('gedung_id')) {
            $table->removeColumn('gedung_id');
        }
        $table->update();
    }
}
