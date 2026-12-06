<?php

namespace App\Services\Integration;

use App\Models\PdoHeader;
use App\Models\PdoSupplementaryHeader;
use App\Models\TransferEntry;
use App\Services\Settings\RkapBudgetSettings;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * PDO-API-05 — serapan anggaran per unit × sub-kategori × bulan.
 *
 * Dipakai dua pihak yang harus sepakat angkanya:
 *  - RKAP, lewat `GET /v1/integration/budget-usage` (PDO-API-04);
 *  - pengecekan pagu di PDO sendiri (PDO-PGU-03), yang memanggil
 *    {@see submittedTotals()} untuk "terpakai".
 * Karena itu definisi status dan pengecualian ditulis sekali di kelas ini saja.
 *
 * Seluruh query sengaja memakai query builder, bukan Eloquent: PdoHeader dan
 * PdoSupplementaryHeader punya global scope unit access yang akan mempersempit
 * hasil secara diam-diam bila dipanggil dari sesi KERANI, padahal pemeriksaan
 * pagu justru perlu melihat seluruh pengajuan unit tersebut.
 */
class BudgetUsageService
{
    public function __construct(private readonly RkapBudgetSettings $settings = new RkapBudgetSettings()) {}

    /**
     * PDO bulanan yang dihitung sebagai "diajukan": sudah lepas dari kerani dan
     * belum ditolak. Draf, ditolak, dan dikembalikan untuk revisi tidak dihitung.
     *
     * @var array<int,string>
     */
    public const PDO_SUBMITTED_STATUSES = [
        PdoHeader::STATUS_SUBMITTED,
        PdoHeader::STATUS_REVIEWED_ASISTEN,
        PdoHeader::STATUS_IN_REVIEW_MANAGER,
        PdoHeader::STATUS_IN_REVIEW_DIREKTUR,
        PdoHeader::STATUS_FINAL,
        PdoHeader::STATUS_CLOSED,
    ];

    /** PDO bulanan yang sudah lolos seluruh rantai approval PDO. */
    public const PDO_FINAL_STATUSES = [
        PdoHeader::STATUS_FINAL,
        PdoHeader::STATUS_CLOSED,
    ];

    /**
     * PDO Tambahan yang belum digabung ke PDO bulanan. Yang sudah `final_merged`
     * sengaja tidak ada di sini: barisnya sudah pindah ke `pdo_details` (lewat
     * `source_pdo_supplementary_id`), jadi menghitungnya lagi berarti dobel.
     *
     * @var array<int,string>
     */
    public const SUPPLEMENTARY_SUBMITTED_STATUSES = [
        PdoSupplementaryHeader::STATUS_SUBMITTED,
        PdoSupplementaryHeader::STATUS_REVIEWED_ASISTEN,
        PdoSupplementaryHeader::STATUS_IN_REVIEW_MANAGER,
        PdoSupplementaryHeader::STATUS_IN_REVIEW_DIREKTUR,
        PdoSupplementaryHeader::STATUS_PENDING_KEUANGAN_KAS_KEBUN,
    ];

    /**
     * PDO-API-04 — baris jawaban endpoint integrasi.
     *
     * Kombinasi unit × sub-kategori × bulan yang seluruh angkanya nol tidak
     * dicantumkan, supaya jawaban tidak membengkak oleh baris kosong.
     *
     * @param  array<int,string>  $unitIds
     * @return array<int,array<string,mixed>>
     */
    public function rows(string $companyId, int $year, array $unitIds, int $monthFrom, int $monthTo): array
    {
        if ($unitIds === []) {
            return [];
        }

        $baris = [];

        $gabung = function (array $hasil, string $kolom) use (&$baris): void {
            foreach ($hasil as $row) {
                $kunci = $row->unit_id . '|' . $row->subcategory_id . '|' . $row->month;

                $baris[$kunci] ??= [
                    'unit_id'        => $row->unit_id,
                    'unit_code'      => $row->unit_code,
                    'subcategory_id' => $row->subcategory_id,
                    'month'          => (int) $row->month,
                    'diajukan'       => 0,
                    'final'          => 0,
                    'ditransfer'     => 0,
                    'realisasi'      => 0,
                ];

                $baris[$kunci][$kolom] += (int) $row->total;
            }
        };

        $gabung($this->agregatPengajuan($companyId, $year, $unitIds, $monthFrom, $monthTo, finalSaja: false), 'diajukan');
        $gabung($this->agregatPengajuan($companyId, $year, $unitIds, $monthFrom, $monthTo, finalSaja: true), 'final');
        $gabung($this->agregatTransfer($companyId, $year, $unitIds, $monthFrom, $monthTo), 'ditransfer');
        $gabung($this->agregatRealisasi($companyId, $year, $unitIds, $monthFrom, $monthTo), 'realisasi');

        $baris = array_values(array_filter(
            $baris,
            fn (array $b): bool => $b['diajukan'] !== 0 || $b['final'] !== 0 || $b['ditransfer'] !== 0 || $b['realisasi'] !== 0,
        ));

        usort($baris, fn (array $a, array $b): int => [$a['unit_code'], $a['month'], $a['subcategory_id']]
            <=> [$b['unit_code'], $b['month'], $b['subcategory_id']]);

        return $baris;
    }

    /**
     * PDO-PGU-03 "terpakai_lain" — total "diajukan" per sub-kategori untuk satu
     * unit, satu tahun, sampai bulan tertentu, tanpa dokumen yang sedang diperiksa.
     *
     * @return array<string,int> subcategory_id => rupiah
     */
    public function submittedTotals(
        string $companyId,
        string $unitId,
        int $year,
        int $monthFrom,
        int $monthTo,
        ?string $excludePdoId = null,
        ?string $excludeSupplementaryId = null,
    ): array {
        $hasil = $this->agregatPengajuan(
            companyId: $companyId,
            year: $year,
            unitIds: [$unitId],
            monthFrom: $monthFrom,
            monthTo: $monthTo,
            finalSaja: false,
            excludePdoId: $excludePdoId,
            excludeSupplementaryId: $excludeSupplementaryId,
        );

        $total = [];

        foreach ($hasil as $row) {
            $total[$row->subcategory_id] = ($total[$row->subcategory_id] ?? 0) + (int) $row->total;
        }

        return $total;
    }

    /**
     * Gabungan PDO bulanan + PDO Tambahan yang belum digabung.
     *
     * Memakai Σ `amount` per baris, bukan `pdo_headers.grand_total_amount`, karena
     * kolom itu sudah dikurangi potongan panjar dan tidak bisa dipecah per
     * sub-kategori.
     *
     * @param  array<int,string>  $unitIds
     * @return array<int,object>
     */
    private function agregatPengajuan(
        string $companyId,
        int $year,
        array $unitIds,
        int $monthFrom,
        int $monthTo,
        bool $finalSaja,
        ?string $excludePdoId = null,
        ?string $excludeSupplementaryId = null,
    ): array {
        $bulanan = DB::table('pdo_details as d')
            ->join('pdo_headers as h', 'h.id', '=', 'd.pdo_header_id')
            ->join('plantation_units as u', 'u.id', '=', 'h.plantation_unit_id')
            ->join('expense_items as i', 'i.id', '=', 'd.expense_item_id')
            ->where('h.company_id', $companyId)
            ->whereIn('h.plantation_unit_id', $unitIds)
            ->where('h.period_year', $year)
            ->whereBetween('h.period_month', [$monthFrom, $monthTo])
            ->whereIn('h.status', $finalSaja ? self::PDO_FINAL_STATUSES : self::PDO_SUBMITTED_STATUSES)
            ->when($excludePdoId !== null, fn (Builder $q) => $q->where('h.id', '!=', $excludePdoId))
            ->select([
                'h.plantation_unit_id as unit_id',
                'u.code as unit_code',
                'i.subcategory_id as subcategory_id',
                'h.period_month as month',
                DB::raw('SUM(d.amount) as total'),
            ])
            ->groupBy('h.plantation_unit_id', 'u.code', 'i.subcategory_id', 'h.period_month');

        $this->kecualikanItem($bulanan, $companyId);

        $tambahan = DB::table('pdo_supplementary_details as sd')
            ->join('pdo_supplementary_headers as sh', 'sh.id', '=', 'sd.pdo_supplementary_header_id')
            ->join('plantation_units as u', 'u.id', '=', 'sh.plantation_unit_id')
            ->join('expense_items as i', 'i.id', '=', 'sd.expense_item_id')
            ->where('sh.company_id', $companyId)
            ->whereIn('sh.plantation_unit_id', $unitIds)
            ->where('sh.period_year', $year)
            ->whereBetween('sh.period_month', [$monthFrom, $monthTo])
            ->whereIn('sh.status', self::SUPPLEMENTARY_SUBMITTED_STATUSES)
            ->when($excludeSupplementaryId !== null, fn (Builder $q) => $q->where('sh.id', '!=', $excludeSupplementaryId))
            ->select([
                'sh.plantation_unit_id as unit_id',
                'u.code as unit_code',
                'i.subcategory_id as subcategory_id',
                'sh.period_month as month',
                DB::raw('SUM(sd.amount) as total'),
            ])
            ->groupBy('sh.plantation_unit_id', 'u.code', 'i.subcategory_id', 'sh.period_month');

        $this->kecualikanItem($tambahan, $companyId);

        // PDO Tambahan yang belum digabung belum punya baris di pdo_details, jadi
        // tidak ada risiko dobel; yang sudah digabung tidak termasuk statusnya.
        // "final" hanya diambil dari PDO bulanan, karena Tambahan baru menjadi final
        // justru dengan cara masuk ke PDO bulanan.
        $hasil = $bulanan->get()->all();

        if (! $finalSaja) {
            $hasil = array_merge($hasil, $tambahan->get()->all());
        }

        return $hasil;
    }

    /**
     * PDO-API-05 "ditransfer" — transfer dana HO → kebun yang sudah `committed`,
     * semua tujuan (rekening kebun, pribadi, vendor). Entri `draft` belum menjadi
     * instruksi transfer, jadi tidak dihitung.
     *
     * Bulan yang dipakai adalah bulan periode PDO, bukan `transfer_date`: PDO
     * ditutup tiap akhir bulan dan dananya ditransfer pada bulan periodenya, jadi
     * keduanya sama — dan memakai periode PDO membuat angka ini sebanding dengan
     * `diajukan` pada baris yang sama.
     *
     * @param  array<int,string>  $unitIds
     * @return array<int,object>
     */
    private function agregatTransfer(string $companyId, int $year, array $unitIds, int $monthFrom, int $monthTo): array
    {
        $query = DB::table('transfer_entries as t')
            ->join('pdo_details as d', 'd.id', '=', 't.pdo_detail_id')
            ->join('pdo_headers as h', 'h.id', '=', 'd.pdo_header_id')
            ->join('plantation_units as u', 'u.id', '=', 'h.plantation_unit_id')
            ->join('expense_items as i', 'i.id', '=', 'd.expense_item_id')
            ->where('h.company_id', $companyId)
            ->whereIn('h.plantation_unit_id', $unitIds)
            ->where('h.period_year', $year)
            ->whereBetween('h.period_month', [$monthFrom, $monthTo])
            ->where('t.status', TransferEntry::STATUS_COMMITTED)
            ->select([
                'h.plantation_unit_id as unit_id',
                'u.code as unit_code',
                'i.subcategory_id as subcategory_id',
                'h.period_month as month',
                DB::raw('SUM(t.amount) as total'),
            ])
            ->groupBy('h.plantation_unit_id', 'u.code', 'i.subcategory_id', 'h.period_month');

        $this->kecualikanItem($query, $companyId);

        return $query->get()->all();
    }

    /**
     * PDO-API-05 "realisasi" — Σ `realization_entries` per sub-kategori, per bulan
     * periode PDO.
     *
     * @param  array<int,string>  $unitIds
     * @return array<int,object>
     */
    private function agregatRealisasi(string $companyId, int $year, array $unitIds, int $monthFrom, int $monthTo): array
    {
        $query = DB::table('realization_entries as r')
            ->join('pdo_details as d', 'd.id', '=', 'r.pdo_detail_id')
            ->join('pdo_headers as h', 'h.id', '=', 'd.pdo_header_id')
            ->join('plantation_units as u', 'u.id', '=', 'h.plantation_unit_id')
            ->join('expense_items as i', 'i.id', '=', 'd.expense_item_id')
            ->where('h.company_id', $companyId)
            ->whereIn('h.plantation_unit_id', $unitIds)
            ->where('h.period_year', $year)
            ->whereBetween('h.period_month', [$monthFrom, $monthTo])
            ->select([
                'h.plantation_unit_id as unit_id',
                'u.code as unit_code',
                'i.subcategory_id as subcategory_id',
                'h.period_month as month',
                DB::raw('SUM(r.amount) as total'),
            ])
            ->groupBy('h.plantation_unit_id', 'u.code', 'i.subcategory_id', 'h.period_month');

        $this->kecualikanItem($query, $companyId);

        return $query->get()->all();
    }

    /**
     * PDO-API-05 / PDO-PGU-09 — item yang tidak pernah masuk hitungan anggaran RKAP:
     * potongan panjar, pengembalian dana, item sistem, dan kategori yang memang
     * tidak dianggarkan di RKAP (default PHD — Pembayaran Hutang Dagang, IS-09).
     *
     * Dipasang ke setiap agregat lewat satu fungsi agar keempat angka pada satu
     * baris selalu menyaring hal yang sama.
     */
    private function kecualikanItem(Builder $query, string $companyId): void
    {
        $kategoriDikecualikan = $this->settings->excludedCategoryCodes($companyId);

        $query->where('i.is_deduction', false)
            ->where('i.is_fund_return', false)
            ->where('i.is_system', false)
            ->whereNull('i.deleted_at')
            ->when($kategoriDikecualikan !== [], fn (Builder $q) => $q->whereNotExists(
                function (Builder $sub) use ($kategoriDikecualikan): void {
                    $sub->from('expense_subcategories as s')
                        ->join('expense_categories as c', 'c.id', '=', 's.category_id')
                        ->whereColumn('s.id', 'i.subcategory_id')
                        ->whereIn('c.code', $kategoriDikecualikan);
                },
            ));
    }
}
