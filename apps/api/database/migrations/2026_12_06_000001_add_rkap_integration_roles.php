<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * PDO-ROL-01/02 — peran untuk integrasi RKAP.
 *
 * `DIREKTUR_OPERASIONAL` ada agar penyetuju RKAP dapat login ke RKAP memakai akun
 * PDO (PRD RKAP §4, K-15); di PDO ia hanya membaca dan tidak masuk rantai
 * persetujuan. `INTEGRASI_RKAP` adalah akun layanan server MCP: baca semua unit,
 * tanpa hak tulis (lihat EnsureReadOnlyRole).
 *
 * Dibuat sebagai migrasi, bukan hanya seeder, supaya produksi yang sudah berjalan
 * ikut mendapat barisnya tanpa menjalankan ulang seluruh RoleSeeder.
 */
return new class extends Migration
{
    private const ROLES = [
        [
            'code'        => 'DIREKTUR_OPERASIONAL',
            'name'        => 'Direktur Operasional',
            'description' => 'Penyetuju RKAP. Di PDO hanya baca seluruh unit (dasbor & laporan), tidak ikut rantai approval PDO.',
        ],
        [
            'code'        => 'INTEGRASI_RKAP',
            'name'        => 'Integrasi RKAP',
            'description' => 'Akun server MCP. Hanya baca, lintas unit, untuk endpoint /v1/integration/*.',
        ],
    ];

    public function up(): void
    {
        foreach (self::ROLES as $role) {
            if (DB::table('roles')->where('code', $role['code'])->exists()) {
                continue;
            }

            DB::table('roles')->insert($role + [
                'id'         => (string) Str::orderedUuid(),
                'created_at' => now(),
            ]);
        }
    }

    /**
     * Peran hanya dihapus bila belum dipakai akun mana pun — menghapusnya saat
     * masih dirujuk `users.role_id` akan menggagalkan foreign key, dan akun
     * integrasinya belum tentu boleh ikut hilang.
     */
    public function down(): void
    {
        foreach (self::ROLES as $role) {
            $id = DB::table('roles')->where('code', $role['code'])->value('id');

            if ($id !== null && ! DB::table('users')->where('role_id', $id)->exists()) {
                DB::table('roles')->where('id', $id)->delete();
            }
        }
    }
};
