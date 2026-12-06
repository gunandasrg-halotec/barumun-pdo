<?php

namespace App\Services\Integration;

use App\Models\PdoBudgetCheck;
use App\Models\PdoHeader;
use App\Models\PdoSupplementaryHeader;
use App\Models\PlantationUnit;
use App\Models\User;
use App\Services\Settings\RkapBudgetSettings;
use Illuminate\Support\Facades\DB;

/**
 * PDO-PGU-02..05 — pengecekan pagu RKAP untuk satu dokumen PDO.
 *
 * Satuan pemeriksaan adalah dokumen × sub-kategori yang muncul di barisnya
 * (PDO-PGU-02). "Terpakai" dihitung dari angka yang sama dengan yang dilaporkan ke
 * RKAP lewat budget-usage (BudgetUsageService), bukan dari rumus tersendiri —
 * kalau keduanya boleh berbeda, pengguna akan melihat dua angka yang bertentangan
 * untuk hal yang sama.
 */
class PdoBudgetCheckService
{
    public function __construct(
        private readonly RkapBudgetService $rkap = new RkapBudgetService(),
        private readonly BudgetUsageService $usage = new BudgetUsageService(),
        private readonly RkapBudgetSettings $settings = new RkapBudgetSettings(),
    ) {}

    /**
     * PDO-PGU-10 — apakah dokumen ini ikut diperiksa.
     *
     * Dimatikan oleh setelan, oleh periode yang lebih awal dari periode mulai, atau
     * oleh uji coba yang dibatasi ke unit tertentu (IS-PDO-03). Sambungan RKAP yang
     * belum dikonfigurasi TIDAK membuat dokumen keluar dari cakupan: dokumen tetap
     * diperiksa dan hasilnya `tidak_tersedia`, supaya penyetuju tahu bahwa pagu
     * tidak sempat diperiksa, bukan bahwa pagunya aman.
     */
    public function inScope(PdoHeader|PdoSupplementaryHeader $document): bool
    {
        $companyId = $document->company_id;

        if (! $this->settings->enabled($companyId)) {
            return false;
        }

        if (! $this->settings->periodInScope($companyId, (int) $document->period_year, (int) $document->period_month)) {
            return false;
        }

        $hanyaUnit = $this->settings->onlyUnitCodes($companyId);

        if ($hanyaUnit === []) {
            return true;
        }

        $kode = PlantationUnit::whereKey($document->plantation_unit_id)->value('code');

        return $kode !== null && in_array(strtoupper($kode), $hanyaUnit, true);
    }

    /**
     * PDO-API-07 — hitung tanpa menyimpan.
     *
     * @return array<int,array<string,mixed>> satu entri per sub-kategori di dokumen
     */
    public function preview(PdoHeader|PdoSupplementaryHeader $document): array
    {
        $nilaiDokumen = $this->nilaiDokumenPerSubkategori($document);

        if ($nilaiDokumen === []) {
            return [];
        }

        $tahun  = (int) $document->period_year;
        $bulan  = (int) $document->period_month;
        $unitId = $document->plantation_unit_id;

        $unit = PlantationUnit::whereKey($unitId)->first(['id', 'code', 'name']);

        $terpakaiLain = $this->usage->submittedTotals(
            companyId: $document->company_id,
            unitId: $unitId,
            year: $tahun,
            monthFrom: 1,
            monthTo: $bulan,
            excludePdoId: $document instanceof PdoHeader ? $document->id : null,
            excludeSupplementaryId: $document instanceof PdoSupplementaryHeader ? $document->id : null,
        );

        $terpakaiTahunLain = $this->usage->submittedTotals(
            companyId: $document->company_id,
            unitId: $unitId,
            year: $tahun,
            monthFrom: 1,
            monthTo: 12,
            excludePdoId: $document instanceof PdoHeader ? $document->id : null,
            excludeSupplementaryId: $document instanceof PdoSupplementaryHeader ? $document->id : null,
        );

        // Satu panggilan RKAP untuk seluruh dokumen, bukan per sub-kategori.
        $pagu = $this->rkap->pagu($unit?->code ?? $unitId, $tahun, $bulan);

        $hasil = [];

        foreach ($nilaiDokumen as $subcategoryId => $baris) {
            $nilai = (int) $baris['amount'];

            $paguBaris = $pagu['baris'][$subcategoryId] ?? null;

            $paguSdBulan  = (int) ($paguBaris['pagu_sd_bulan'] ?? 0);
            $paguSetahun  = (int) ($paguBaris['pagu_setahun'] ?? 0);
            $lain         = (int) ($terpakaiLain[$subcategoryId] ?? 0);
            $terpakai     = $lain + $nilai;
            $terpakaiTahun = (int) ($terpakaiTahunLain[$subcategoryId] ?? 0) + $nilai;

            $hasil[] = [
                'subcategory_id'   => $subcategoryId,
                'subcategory_code' => $baris['code'],
                'subcategory_name' => $baris['name'],
                'plantation_unit_id' => $unitId,
                'unit_code'        => $unit?->code,
                'period_year'      => $tahun,
                'period_month'     => $bulan,
                'rkap_version_id'   => $pagu['versi']['id'] ?? null,
                'rkap_version_code' => $pagu['versi']['kode'] ?? null,
                'pagu_sd_bulan'    => $paguSdBulan,
                'pagu_setahun'     => $paguSetahun,
                'terpakai_lain'    => $lain,
                'nilai_dokumen'    => $nilai,
                'terpakai'         => $terpakai,
                'terpakai_tahun'   => $terpakaiTahun,
                'sisa_sd_bulan'    => $paguSdBulan - $terpakai,
                'status'           => $this->status($pagu, $paguBaris, $terpakai, $terpakaiTahun, $paguSdBulan, $paguSetahun, $nilai),
            ];
        }

        usort($hasil, fn (array $a, array $b): int => ($a['subcategory_code'] ?? '') <=> ($b['subcategory_code'] ?? ''));

        return $hasil;
    }

    /**
     * PDO-PGU-04 — status satu sub-kategori.
     *
     * Urutannya penting: `tidak_tersedia` lebih dulu karena tanpa pagu tidak ada
     * yang bisa dibandingkan, lalu `di_luar_rkap` untuk sub-kategori yang memang
     * tidak dianggarkan untuk unit itu (FR-PDO-05).
     *
     * @param  array{versi: array{id:?string,kode:?string}|null, baris: array<string,mixed>}|null  $pagu
     * @param  array<string,mixed>|null  $paguBaris
     */
    private function status(
        ?array $pagu,
        ?array $paguBaris,
        int $terpakai,
        int $terpakaiTahun,
        int $paguSdBulan,
        int $paguSetahun,
        int $nilaiDokumen,
    ): string {
        if ($pagu === null) {
            return PdoBudgetCheck::STATUS_TIDAK_TERSEDIA;
        }

        if ($paguBaris === null || ($paguSdBulan === 0 && $paguSetahun === 0)) {
            // Pagu nol diperlakukan sebagai pelampauan dengan pagu 0: baris bernilai
            // positif tidak dapat diajukan sampai RKAP direvisi (FR-PDO-05).
            return $nilaiDokumen > 0 ? PdoBudgetCheck::STATUS_DI_LUAR_RKAP : PdoBudgetCheck::STATUS_AMAN;
        }

        if ($terpakaiTahun > $paguSetahun) {
            return PdoBudgetCheck::STATUS_MELAMPAUI_TAHUN;
        }

        if ($terpakai > $paguSdBulan) {
            return PdoBudgetCheck::STATUS_MELAMPAUI_BULAN;
        }

        return PdoBudgetCheck::STATUS_AMAN;
    }

    /**
     * PDO-PGU-07 — dipanggil endpoint submit sebelum status dokumen berubah.
     *
     * Menolak dengan ERR-PGU-01/02, atau menyimpan hasil pemeriksaan dan
     * mengembalikannya. Harus dipanggil di dalam transaksi yang sama dengan
     * perubahan status, supaya dokumen tidak pernah berpindah status tanpa
     * pemeriksaan yang menyertainya.
     *
     * @param  array<string,string>  $justifications  subcategory_id => alasan
     * @return array<int,array<string,mixed>>
     */
    public function enforce(
        PdoHeader|PdoSupplementaryHeader $document,
        User $actor,
        array $justifications = [],
    ): array {
        if (! $this->inScope($document)) {
            return [];
        }

        $pemeriksaan = $this->preview($document);

        if ($pemeriksaan === []) {
            return [];
        }

        // Dua sebab yang sama-sama memblokir, tetapi jalan keluarnya berbeda, jadi
        // pesannya dibedakan: yang belum punya anggaran cukup disambungkan Manajer
        // Keuangan lewat layar Pemetaan Sub-kategori PDO di RKAP (K-39, FR-PDO-06),
        // sedangkan yang melampaui anggaran setahun memang menuntut revisi RKAP.
        $saring = fn (string $status): array => array_values(array_filter(
            $pemeriksaan,
            fn (array $p): bool => $p['status'] === $status,
        ));

        $diLuarRkap = $saring(PdoBudgetCheck::STATUS_DI_LUAR_RKAP);
        $melampauiTahun = $saring(PdoBudgetCheck::STATUS_MELAMPAUI_TAHUN);

        if ($diLuarRkap !== []) {
            $this->tolak(
                'ERR-PGU-01',
                'Sub-kategori berikut belum memiliki anggaran RKAP untuk unit ini, sehingga belum dapat diajukan: '
                    . $this->daftarNama($diLuarRkap)
                    . '. Hubungi Manajer Keuangan untuk menyambungkannya ke anggaran RKAP, lalu ajukan ulang.',
                [...$diLuarRkap, ...$melampauiTahun],
            );
        }

        if ($melampauiTahun !== []) {
            $this->tolak(
                'ERR-PGU-01',
                'Sub-kategori berikut melampaui anggaran setahun RKAP sehingga belum dapat diajukan: '
                    . $this->daftarNama($melampauiTahun) . '. Ajukan revisi RKAP terlebih dahulu.',
                $melampauiTahun,
            );
        }

        $tanpaJustifikasi = [];

        foreach ($pemeriksaan as $i => $satu) {
            if ($satu['status'] !== PdoBudgetCheck::STATUS_MELAMPAUI_BULAN) {
                continue;
            }

            $alasan = trim((string) ($justifications[$satu['subcategory_id']] ?? ''));

            if (mb_strlen($alasan) < PdoBudgetCheck::MIN_JUSTIFICATION_LENGTH) {
                $tanpaJustifikasi[] = $satu;
                continue;
            }

            $pemeriksaan[$i]['justification'] = $alasan;
        }

        if ($tanpaJustifikasi !== []) {
            $this->tolak(
                'ERR-PGU-02',
                'Justifikasi minimal ' . PdoBudgetCheck::MIN_JUSTIFICATION_LENGTH
                    . ' karakter wajib diisi untuk sub-kategori yang melampaui anggaran s.d. bulan ini: '
                    . $this->daftarNama($tanpaJustifikasi) . '.',
                $tanpaJustifikasi,
            );
        }

        $this->simpan($document, $actor, $pemeriksaan);

        return $pemeriksaan;
    }

    /**
     * BR-PGU-04 — set pemeriksaan lama disimpan sebagai riwayat, bukan ditimpa.
     *
     * @param  array<int,array<string,mixed>>  $pemeriksaan
     */
    private function simpan(PdoHeader|PdoSupplementaryHeader $document, User $actor, array $pemeriksaan): void
    {
        $jenis = $document instanceof PdoHeader
            ? PdoBudgetCheck::DOCUMENT_PDO
            : PdoBudgetCheck::DOCUMENT_SUPPLEMENTARY;

        DB::transaction(function () use ($document, $actor, $pemeriksaan, $jenis): void {
            PdoBudgetCheck::where('document_type', $jenis)
                ->where('document_id', $document->id)
                ->where('is_current', true)
                ->update(['is_current' => false]);

            foreach ($pemeriksaan as $satu) {
                PdoBudgetCheck::create([
                    'document_type'      => $jenis,
                    'document_id'        => $document->id,
                    'plantation_unit_id' => $document->plantation_unit_id,
                    'subcategory_id'     => $satu['subcategory_id'],
                    'period_year'        => $satu['period_year'],
                    'period_month'       => $satu['period_month'],
                    'rkap_version_id'    => $satu['rkap_version_id'],
                    'rkap_version_code'  => $satu['rkap_version_code'],
                    'pagu_sd_bulan'      => $satu['pagu_sd_bulan'],
                    'pagu_setahun'       => $satu['pagu_setahun'],
                    'terpakai_lain'      => $satu['terpakai_lain'],
                    'nilai_dokumen'      => $satu['nilai_dokumen'],
                    'terpakai_tahun'     => $satu['terpakai_tahun'],
                    'status'             => $satu['status'],
                    'justification'      => $satu['justification'] ?? null,
                    'is_current'         => true,
                    'checked_at'         => now(),
                    'checked_by'         => $actor->id,
                ]);
            }
        });
    }

    /**
     * Nilai dokumen per sub-kategori, hanya baris yang ikut diperiksa.
     *
     * Pengecualian item (potongan panjar, pengembalian dana, item sistem, kategori
     * di luar RKAP) memakai aturan yang sama dengan BudgetUsageService lewat query
     * yang sebentuk, agar `nilai_dokumen` dan `terpakai_lain` tidak menyaring hal
     * yang berbeda.
     *
     * @return array<string,array{amount:int, code:?string, name:?string}>
     */
    private function nilaiDokumenPerSubkategori(PdoHeader|PdoSupplementaryHeader $document): array
    {
        $kategoriDikecualikan = $this->settings->excludedCategoryCodes($document->company_id);

        $query = $document instanceof PdoHeader
            ? DB::table('pdo_details as d')->where('d.pdo_header_id', $document->id)
            : DB::table('pdo_supplementary_details as d')->where('d.pdo_supplementary_header_id', $document->id);

        $baris = $query
            ->join('expense_items as i', 'i.id', '=', 'd.expense_item_id')
            ->join('expense_subcategories as s', 's.id', '=', 'i.subcategory_id')
            ->join('expense_categories as c', 'c.id', '=', 's.category_id')
            ->where('i.is_deduction', false)
            ->where('i.is_fund_return', false)
            ->where('i.is_system', false)
            ->whereNull('i.deleted_at')
            ->when($kategoriDikecualikan !== [], fn ($q) => $q->whereNotIn('c.code', $kategoriDikecualikan))
            ->groupBy('i.subcategory_id', 's.code', 's.name')
            ->select([
                'i.subcategory_id as subcategory_id',
                's.code as code',
                's.name as name',
                DB::raw('SUM(d.amount) as amount'),
            ])
            ->get();

        $hasil = [];

        foreach ($baris as $satu) {
            $hasil[$satu->subcategory_id] = [
                'amount' => (int) $satu->amount,
                'code'   => $satu->code,
                'name'   => $satu->name,
            ];
        }

        return $hasil;
    }

    /** @param array<int,array<string,mixed>> $baris */
    private function daftarNama(array $baris): string
    {
        return implode(', ', array_map(
            fn (array $b): string => trim(($b['subcategory_code'] ?? '') . ' ' . ($b['subcategory_name'] ?? '')),
            $baris,
        ));
    }

    /**
     * @param  array<int,array<string,mixed>>  $baris
     * @return never
     */
    private function tolak(string $kode, string $pesan, array $baris): void
    {
        abort(response()->json([
            'success' => false,
            'error'   => [
                'code'    => $kode,
                'message' => $pesan,
                'details' => array_values($baris),
            ],
        ], 422));
    }
}
