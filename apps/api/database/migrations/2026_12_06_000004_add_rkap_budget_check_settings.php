<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * PDO-PGU-10 — setelan peluncuran pengecekan pagu RKAP.
 *
 * Semua default memilih "tidak berubah": pengecekan mati, sehingga rilis ini tidak
 * mengubah perilaku submit PDO sampai MANAJER_KEUANGAN menyalakannya setelah RKAP
 * 2027 disahkan. Barisnya tetap dibuat sekarang karena SystemSettingService hanya
 * memperbarui setelan yang sudah ada.
 */
return new class extends Migration
{
    private const SETTINGS = [
        [
            'key'         => 'rkap_budget_check_enabled',
            'value'       => '0',
            'description' => 'Nyalakan pengecekan pagu RKAP saat submit PDO & PDO Tambahan. Dinyalakan setelah RKAP tahun berjalan disahkan.',
        ],
        [
            'key'         => 'rkap_budget_check_start_period',
            'value'       => '2027-01',
            'description' => 'Periode PDO paling awal yang diperiksa terhadap pagu RKAP, format YYYY-MM.',
        ],
        [
            'key'         => 'rkap_budget_check_excluded_categories',
            'value'       => '["PHD"]',
            'description' => 'Kode kategori biaya yang tidak diperiksa terhadap pagu RKAP (JSON array). Default PHD — Pembayaran Hutang Dagang tidak dianggarkan di RKAP.',
        ],
        [
            'key'         => 'rkap_budget_check_only_unit_codes',
            'value'       => '[]',
            'description' => 'Uji coba terbatas: kode unit yang ikut diperiksa (JSON array). Kosong berarti semua unit.',
        ],
    ];

    public function up(): void
    {
        foreach (DB::table('companies')->pluck('id') as $companyId) {
            foreach (self::SETTINGS as $setting) {
                $ada = DB::table('system_settings')
                    ->where('company_id', $companyId)
                    ->where('key', $setting['key'])
                    ->exists();

                if ($ada) {
                    continue;
                }

                DB::table('system_settings')->insert($setting + [
                    'id'         => (string) Str::orderedUuid(),
                    'company_id' => $companyId,
                    'updated_at' => now(),
                ]);
            }
        }
    }

    public function down(): void
    {
        DB::table('system_settings')
            ->whereIn('key', array_column(self::SETTINGS, 'key'))
            ->delete();
    }
};
