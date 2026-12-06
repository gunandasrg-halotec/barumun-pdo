<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * PDO-KBN-01..03 — kebun sebagai pengelompok unit (K-14, K-38).
 *
 * Kebun = lokasi fisik yang memiliki anggaran sendiri (K-38). Kesamaan pengelola
 * tidak membentuk kebun, sehingga Janji Matogu adalah kebun tersendiri dan bukan
 * lokasi kedua Binanga.
 *
 * `estate_id` adalah dimensi pelaporan dan pengelompokan saja. Aturan akses tetap
 * dipegang `plantation_units.linked_unit_id` dan EnsureUnitAccess (PDO-KBN-02);
 * tidak ada perilaku akses yang berubah oleh migrasi ini.
 *
 * `shared_unit_access` (PDO-KBN-03) disiapkan tetapi default `false`. Sejak K-38
 * pengaturan ini tidak lagi menyangkut BN↔JM (dua kebun berbeda); yang tersisa
 * sebagai kebun ber-unit jamak adalah Kota Pinang dan Sosa.
 */
return new class extends Migration
{
    /**
     * Seed kebun sesuai SRS Penyempurnaan PDO §3 (K-38). Pemetaan unit dibuat
     * eksplisit karena kebun ditentukan oleh lokasi fisik, bukan oleh
     * `linked_unit_id`: KP-TERNAK adalah unit usaha ternak di lokasi Kota Pinang
     * dan SS-RPL proyek tanam ulang di lokasi Sosa, sedangkan BN dan JM adalah
     * dua lokasi yang masing-masing beranggaran sendiri.
     *
     * @var array<string,array{name:string,units:array<int,string>}>
     */
    private const SEED = [
        'KP' => ['name' => 'Kota Pinang',  'units' => ['KP', 'KP-TERNAK']],
        'BN' => ['name' => 'Binanga',      'units' => ['BN']],
        'JM' => ['name' => 'Janji Matogu', 'units' => ['JM']],
        'SS' => ['name' => 'Sosa',         'units' => ['SS', 'SS-RPL']],
        'HO' => ['name' => 'Head Office',  'units' => ['HO']],
    ];

    public function up(): void
    {
        Schema::create('estates', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('company_id')->constrained('companies')->restrictOnDelete();
            $table->string('code', 10);
            $table->string('name', 255);
            $table->boolean('is_active')->default(true);
            // PDO-KBN-03: bila true, KERANI/ASISTEN_KEBUN yang terikat ke salah satu
            // unit kebun ini dapat mengakses semua unit kebun yang sama (dua arah).
            $table->boolean('shared_unit_access')->default(false);
            $table->timestampsTz();

            $table->unique(['company_id', 'code'], 'uq_estates_code');
            $table->comment('Kebun — pengelompok unit untuk pelaporan RKAP (PDO-KBN-01).');
        });

        Schema::table('plantation_units', function (Blueprint $table) {
            $table->uuid('estate_id')->nullable()->after('company_id');
            $table->foreign('estate_id')->references('id')->on('estates')->restrictOnDelete();
            $table->index('estate_id', 'idx_plantation_units_estate');
        });

        $this->seedEstates();

        // PDO-KBN-01: kebun wajib. Kolom dibuat nullable lebih dulu hanya supaya
        // seed di atas dapat mengisinya; setelah itu dikunci NOT NULL.
        DB::statement('ALTER TABLE plantation_units ALTER COLUMN estate_id SET NOT NULL');
    }

    /**
     * Setiap unit wajib punya kebun (K-38: kebun = lokasi fisik). Unit yang tidak
     * ada di SEED dicoba diikutkan ke kebun induknya lewat `linked_unit_id`; bila
     * tetap tidak ketemu, dibuatkan kebun atas namanya sendiri agar migrasi tidak
     * gagal dan unitnya tidak hilang dari laporan. Admin dapat memindahkannya
     * lewat layar admin Unit Kebun.
     */
    private function seedEstates(): void
    {
        $companyIds = DB::table('plantation_units')->distinct()->pluck('company_id');

        foreach ($companyIds as $companyId) {
            $estateIdByCode = [];

            foreach (self::SEED as $code => $estate) {
                $id = (string) Str::orderedUuid();

                DB::table('estates')->insert([
                    'id'                 => $id,
                    'company_id'         => $companyId,
                    'code'               => $code,
                    'name'               => $estate['name'],
                    'is_active'          => true,
                    'shared_unit_access' => false,
                    'created_at'         => now(),
                    'updated_at'         => now(),
                ]);

                $estateIdByCode[$code] = $id;
            }

            foreach (self::SEED as $code => $estate) {
                DB::table('plantation_units')
                    ->where('company_id', $companyId)
                    ->whereIn('code', $estate['units'])
                    ->update(['estate_id' => $estateIdByCode[$code]]);
            }

            // Unit satelit yang belum terdaftar di SEED ikut kebun induknya, yaitu
            // unit yang menunjuk ke sana lewat linked_unit_id.
            $sisa = DB::table('plantation_units')
                ->where('company_id', $companyId)
                ->whereNull('estate_id')
                ->get(['id', 'code', 'name']);

            foreach ($sisa as $unit) {
                $estateId = DB::table('plantation_units')
                    ->where('linked_unit_id', $unit->id)
                    ->value('estate_id');

                $estateId ??= $this->buatKebunUntukUnit($companyId, $unit);

                DB::table('plantation_units')->where('id', $unit->id)->update(['estate_id' => $estateId]);
            }
        }
    }

    /**
     * Kebun darurat untuk unit yatim: kodenya diambil dari kode unit (dipotong ke
     * 10 karakter, kolom `estates.code`) dan diberi akhiran bila sudah terpakai.
     */
    private function buatKebunUntukUnit(string $companyId, object $unit): string
    {
        $dasar = substr($unit->code, 0, 10);
        $code  = $dasar;
        $n     = 1;

        while (DB::table('estates')->where('company_id', $companyId)->where('code', $code)->exists()) {
            $akhiran = '-' . $n++;
            $code    = substr($dasar, 0, 10 - strlen($akhiran)) . $akhiran;
        }

        $id = (string) Str::orderedUuid();

        DB::table('estates')->insert([
            'id'                 => $id,
            'company_id'         => $companyId,
            'code'               => $code,
            'name'               => $unit->name ?? $unit->code,
            'is_active'          => true,
            'shared_unit_access' => false,
            'created_at'         => now(),
            'updated_at'         => now(),
        ]);

        return $id;
    }

    public function down(): void
    {
        Schema::table('plantation_units', function (Blueprint $table) {
            $table->dropIndex('idx_plantation_units_estate');
            $table->dropForeign(['estate_id']);
            $table->dropColumn('estate_id');
        });

        Schema::dropIfExists('estates');
    }
};
