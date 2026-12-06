<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * PDO-PGU-05 / PDO-ENT-01 — hasil pemeriksaan pagu RKAP saat dokumen diajukan.
 *
 * Isinya snapshot, bukan cache: setelah RKAP direvisi, pemeriksaan PDO lama harus
 * tetap menunjukkan versi dan angka pada saat diajukan (uji penerimaan §8 butir 6).
 * Karena itu pagu disalin ke sini, bukan dibaca ulang dari RKAP saat ditampilkan.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pdo_budget_checks', function (Blueprint $table) {
            $table->uuid('id')->primary();
            // Tidak memakai foreign key ke dokumen: satu tabel menampung dua jenis
            // dokumen (pdo_headers dan pdo_supplementary_headers), dan baris
            // pemeriksaan harus tetap ada sebagai riwayat.
            $table->string('document_type', 20);
            $table->uuid('document_id');
            $table->foreignUuid('plantation_unit_id')->constrained('plantation_units')->restrictOnDelete();
            $table->foreignUuid('subcategory_id')->constrained('expense_subcategories')->restrictOnDelete();
            $table->smallInteger('period_year');
            $table->smallInteger('period_month');
            // Versi RKAP yang dipakai; null bila RKAP tidak dapat dihubungi.
            $table->string('rkap_version_id', 64)->nullable();
            $table->string('rkap_version_code', 64)->nullable();
            $table->bigInteger('pagu_sd_bulan')->default(0);
            $table->bigInteger('pagu_setahun')->default(0);
            $table->bigInteger('terpakai_lain')->default(0);
            $table->bigInteger('nilai_dokumen')->default(0);
            $table->bigInteger('terpakai_tahun')->default(0);
            $table->string('status', 20);
            $table->text('justification')->nullable();
            $table->boolean('is_current')->default(true);
            $table->timestampTz('checked_at')->useCurrent();
            $table->foreignUuid('checked_by')->nullable()->constrained('users')->nullOnDelete();

            $table->comment('Snapshot pemeriksaan pagu RKAP per dokumen x sub-kategori (PDO-PGU-05).');
        });

        DB::statement("ALTER TABLE pdo_budget_checks ADD CONSTRAINT chk_pdo_budget_checks_document_type CHECK (document_type IN ('pdo','pdo_supplementary'))");
        DB::statement("ALTER TABLE pdo_budget_checks ADD CONSTRAINT chk_pdo_budget_checks_status CHECK (status IN ('aman','melampaui_bulan','melampaui_tahun','di_luar_rkap','tidak_tersedia'))");
        DB::statement("ALTER TABLE pdo_budget_checks ADD CONSTRAINT chk_pdo_budget_checks_period CHECK (period_month BETWEEN 1 AND 12)");

        // Pencarian utama: pemeriksaan terkini milik satu dokumen (layar approval).
        DB::statement('CREATE INDEX idx_pdo_budget_checks_document ON pdo_budget_checks(document_type, document_id, is_current)');
        // Laporan "Pelampauan Anggaran RKAP" per unit & periode.
        DB::statement('CREATE INDEX idx_pdo_budget_checks_unit_period ON pdo_budget_checks(plantation_unit_id, period_year, period_month) WHERE is_current');

        // Satu dokumen hanya boleh punya satu baris terkini per sub-kategori.
        // Partial unique index, bukan unique biasa: set lama dengan is_current=false
        // justru harus boleh berulang sebagai riwayat (BR-PGU-04).
        DB::statement('CREATE UNIQUE INDEX uq_pdo_budget_checks_current ON pdo_budget_checks(document_type, document_id, subcategory_id) WHERE is_current');
    }

    public function down(): void
    {
        Schema::dropIfExists('pdo_budget_checks');
    }
};
