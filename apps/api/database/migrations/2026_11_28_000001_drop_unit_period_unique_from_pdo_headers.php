<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lepas UNIQUE (plantation_unit_id, period_month, period_year) di pdo_headers.
 *
 * Unit SS-RPL (Sosa - Replanting) boleh punya lebih dari 1 PDO Bulanan per
 * bulan. Aturan BR-PDO-001 (1 PDO per unit per bulan) untuk unit lain kini
 * ditegakkan di PdoService::ensurePeriodAvailable() dengan lock baris unit.
 * Index non-unique idx_pdo_headers_unit_period (migrasi awal) tetap dipakai
 * untuk query per unit+periode.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pdo_headers', function (Blueprint $table) {
            $table->dropUnique('uq_pdo_headers_unit_period');
        });
    }

    public function down(): void
    {
        // Gagal bila SS-RPL sudah punya >1 PDO di periode yang sama — memang disengaja.
        Schema::table('pdo_headers', function (Blueprint $table) {
            $table->unique(['plantation_unit_id', 'period_month', 'period_year'], 'uq_pdo_headers_unit_period');
        });
    }
};
