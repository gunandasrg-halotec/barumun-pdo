<?php

namespace App\Services\Settings;

use App\Models\SystemSetting;

/**
 * PDO-PGU-10 — setelan pengecekan pagu RKAP, dibaca dari `system_settings`.
 *
 * Semuanya punya default yang aman: selama MANAJER_KEUANGAN belum menyalakan
 * pengecekan (setelah RKAP 2027 Disahkan), PDO berjalan persis seperti sebelumnya.
 */
class RkapBudgetSettings
{
    public const KEY_ENABLED              = 'rkap_budget_check_enabled';
    public const KEY_START_PERIOD         = 'rkap_budget_check_start_period';
    public const KEY_EXCLUDED_CATEGORIES  = 'rkap_budget_check_excluded_categories';
    /** IS-PDO-03: uji coba satu unit dulu sebelum semua unit. Kosong = semua unit. */
    public const KEY_ONLY_UNIT_CODES      = 'rkap_budget_check_only_unit_codes';

    public const DEFAULT_START_PERIOD     = '2027-01';
    public const DEFAULT_EXCLUDED         = ['PHD'];

    public function enabled(string $companyId): bool
    {
        return filter_var(
            SystemSetting::getValue($companyId, self::KEY_ENABLED, '0'),
            FILTER_VALIDATE_BOOLEAN,
        );
    }

    /**
     * Periode paling awal yang diperiksa, sebagai `[tahun, bulan]`.
     * Nilai yang tidak berbentuk `YYYY-MM` diperlakukan sebagai default, bukan
     * error: setelan yang salah ketik tidak boleh menggagalkan submit PDO.
     *
     * @return array{0:int,1:int}
     */
    public function startPeriod(string $companyId): array
    {
        $nilai = (string) SystemSetting::getValue($companyId, self::KEY_START_PERIOD, self::DEFAULT_START_PERIOD);

        if (preg_match('/^(\d{4})-(\d{1,2})$/', trim($nilai), $cocok) !== 1) {
            $nilai = self::DEFAULT_START_PERIOD;
            preg_match('/^(\d{4})-(\d{1,2})$/', $nilai, $cocok);
        }

        $bulan = (int) $cocok[2];

        return [(int) $cocok[1], max(1, min(12, $bulan))];
    }

    /** PDO-PGU-10: periode dokumen yang sudah masuk cakupan pengecekan. */
    public function periodInScope(string $companyId, int $year, int $month): bool
    {
        [$tahunMulai, $bulanMulai] = $this->startPeriod($companyId);

        return $year > $tahunMulai || ($year === $tahunMulai && $month >= $bulanMulai);
    }

    /**
     * PDO-PGU-09 — kode kategori biaya yang tidak diperiksa terhadap pagu RKAP.
     *
     * @return array<int,string>
     */
    public function excludedCategoryCodes(string $companyId): array
    {
        $mentah = SystemSetting::getValue($companyId, self::KEY_EXCLUDED_CATEGORIES);

        return $this->daftarKode($mentah, self::DEFAULT_EXCLUDED);
    }

    /**
     * IS-PDO-03 — kode unit yang ikut diperiksa. Daftar kosong berarti semua unit.
     *
     * @return array<int,string>
     */
    public function onlyUnitCodes(string $companyId): array
    {
        return $this->daftarKode(SystemSetting::getValue($companyId, self::KEY_ONLY_UNIT_CODES), []);
    }

    /**
     * Setelan disimpan sebagai JSON array, tetapi nilai yang ditulis tangan sering
     * berupa daftar dipisah koma; keduanya diterima.
     *
     * @param  array<int,string>  $default
     * @return array<int,string>
     */
    private function daftarKode(mixed $mentah, array $default): array
    {
        if ($mentah === null || trim((string) $mentah) === '') {
            return $default;
        }

        $nilai = json_decode((string) $mentah, true);

        if (! is_array($nilai)) {
            $nilai = explode(',', (string) $mentah);
        }

        $kode = [];

        foreach ($nilai as $satu) {
            if (! is_string($satu) && ! is_numeric($satu)) {
                continue;
            }

            $bersih = strtoupper(trim((string) $satu));

            if ($bersih !== '' && ! in_array($bersih, $kode, true)) {
                $kode[] = $bersih;
            }
        }

        return $kode;
    }
}
