<?php

namespace App\Http\Controllers\Budget;

use App\Http\Controllers\Controller;
use App\Models\PdoBudgetCheck;
use App\Models\PdoHeader;
use App\Models\PdoSupplementaryHeader;
use App\Models\Role;
use App\Models\SystemSetting;
use App\Services\Integration\PdoBudgetCheckService;
use App\Services\Settings\RkapBudgetSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * PDO-API-07 / PDO-PGU-06..08 — pratinjau dan riwayat pemeriksaan pagu RKAP.
 *
 * Pratinjau menghitung ulang tanpa menyimpan (dipanggil form PDO tiap kali baris
 * berubah); `current` membaca snapshot yang tersimpan saat dokumen diajukan dan
 * itulah yang dilihat penyetuju — angkanya tidak boleh ikut berubah bila RKAP
 * direvisi setelah pengajuan.
 */
class PdoBudgetCheckController extends Controller
{
    public function __construct(
        private readonly PdoBudgetCheckService $service,
        private readonly RkapBudgetSettings $settings = new RkapBudgetSettings(),
    ) {}

    /**
     * GET /v1/settings/rkap-budget-check — PDO-PGU-10.
     *
     * Setelan peluncuran dipisahkan dari layar Pengaturan Sistem (ADMIN saja)
     * karena yang memutuskan kapan pengecekan dinyalakan adalah MANAJER_KEUANGAN,
     * setelah RKAP tahun berjalan disahkan.
     */
    public function showSettings(Request $request): JsonResponse
    {
        $this->requirePengelolaPagu($request);

        $companyId = $request->user()->company_id;

        return response()->json([
            'success' => true,
            'data'    => [
                'enabled'             => $this->settings->enabled($companyId),
                'start_period'        => implode('-', array_map(
                    fn (int $n): string => str_pad((string) $n, 2, '0', STR_PAD_LEFT),
                    $this->settings->startPeriod($companyId),
                )),
                'excluded_categories' => $this->settings->excludedCategoryCodes($companyId),
                'only_unit_codes'     => $this->settings->onlyUnitCodes($companyId),
                // Tanpa sambungan ke RKAP, menyalakan pengecekan hanya menghasilkan
                // status "tidak tersedia"; layar perlu bisa mengatakan itu di muka.
                'rkap_configured'     => (new \App\Services\Integration\RkapBudgetService())->configured(),
            ],
        ]);
    }

    /** PUT /v1/settings/rkap-budget-check — PDO-PGU-10. */
    public function updateSettings(Request $request): JsonResponse
    {
        $this->requirePengelolaPagu($request);

        $validated = $request->validate([
            'enabled'               => ['sometimes', 'boolean'],
            'start_period'          => ['sometimes', 'string', 'regex:/^\\d{4}-(0[1-9]|1[0-2])$/'],
            'excluded_categories'   => ['sometimes', 'array'],
            'excluded_categories.*' => ['string', 'max:20'],
            'only_unit_codes'       => ['sometimes', 'array'],
            'only_unit_codes.*'     => ['string', 'max:10'],
        ]);

        $peta = [
            'enabled'             => [RkapBudgetSettings::KEY_ENABLED, fn ($v): string => $v ? '1' : '0'],
            'start_period'        => [RkapBudgetSettings::KEY_START_PERIOD, fn ($v): string => (string) $v],
            'excluded_categories' => [RkapBudgetSettings::KEY_EXCLUDED_CATEGORIES, fn ($v): string => json_encode(array_values($v))],
            'only_unit_codes'     => [RkapBudgetSettings::KEY_ONLY_UNIT_CODES, fn ($v): string => json_encode(array_values($v))],
        ];

        foreach ($peta as $masukan => [$kunci, $ubah]) {
            if (! array_key_exists($masukan, $validated)) {
                continue;
            }

            SystemSetting::updateOrCreate(
                ['company_id' => $request->user()->company_id, 'key' => $kunci],
                ['value' => $ubah($validated[$masukan]), 'updated_by' => $request->user()->id],
            );
        }

        return $this->showSettings($request);
    }

    private function requirePengelolaPagu(Request $request): void
    {
        if (! $request->user()?->hasAnyRole([Role::MANAJER_KEUANGAN, Role::DIREKTUR_KEUANGAN, Role::ADMIN])) {
            abort(response()->json([
                'success' => false,
                'error'   => [
                    'code'    => 'FORBIDDEN',
                    'message' => 'Hanya Manajer Keuangan, Direktur Keuangan, atau Admin yang dapat mengubah setelan pengecekan pagu RKAP.',
                ],
            ], 403));
        }
    }

    /** POST /v1/pdo/{pdo}/budget-check/preview */
    public function previewPdo(Request $request, PdoHeader $pdo): JsonResponse
    {
        return $this->preview($pdo);
    }

    /** POST /v1/pdo-supplementary/{supplementary}/budget-check/preview */
    public function previewSupplementary(Request $request, PdoSupplementaryHeader $supplementary): JsonResponse
    {
        return $this->preview($supplementary);
    }

    /** GET /v1/pdo/{pdo}/budget-check */
    public function currentPdo(PdoHeader $pdo): JsonResponse
    {
        return $this->current(PdoBudgetCheck::DOCUMENT_PDO, $pdo->id);
    }

    /** GET /v1/pdo-supplementary/{supplementary}/budget-check */
    public function currentSupplementary(PdoSupplementaryHeader $supplementary): JsonResponse
    {
        return $this->current(PdoBudgetCheck::DOCUMENT_SUPPLEMENTARY, $supplementary->id);
    }

    /**
     * GET /v1/reports/rkap-over-budget — PDO-PGU-10.
     *
     * Laporan "Pelampauan Anggaran RKAP": pemeriksaan terkini berstatus
     * `melampaui_bulan`, `melampaui_tahun`, `di_luar_rkap`, dan `tidak_tersedia`
     * per unit & periode, lengkap dengan justifikasinya. Berbeda dari laporan
     * "Over Budget" yang sudah ada (realisasi > transfer): yang ini membandingkan
     * pengajuan dengan pagu RKAP, bukan realisasi dengan transfer.
     */
    public function overBudgetReport(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'year'          => ['required', 'integer', 'between:1900,9999'],
            'month_from'    => ['sometimes', 'integer', 'between:1,12'],
            'month_to'      => ['sometimes', 'integer', 'between:1,12'],
            'unit_id'       => ['sometimes', 'uuid'],
            'status'        => ['sometimes', 'array'],
            'status.*'      => ['string'],
        ]);

        $status = $validated['status'] ?? [
            PdoBudgetCheck::STATUS_MELAMPAUI_BULAN,
            PdoBudgetCheck::STATUS_MELAMPAUI_TAHUN,
            PdoBudgetCheck::STATUS_DI_LUAR_RKAP,
            PdoBudgetCheck::STATUS_TIDAK_TERSEDIA,
        ];

        $baris = PdoBudgetCheck::with(['subcategory:id,code,name', 'plantationUnit:id,code,name', 'checker:id,full_name'])
            ->where('is_current', true)
            ->where('period_year', $validated['year'])
            ->when(isset($validated['month_from']), fn ($q) => $q->where('period_month', '>=', $validated['month_from']))
            ->when(isset($validated['month_to']), fn ($q) => $q->where('period_month', '<=', $validated['month_to']))
            ->when(isset($validated['unit_id']), fn ($q) => $q->where('plantation_unit_id', $validated['unit_id']))
            ->whereIn('status', $status)
            // Unit yang sedang dibuka kerani dibatasi row-level security di tabel
            // dokumennya; di sini dibatasi lewat daftar unit yang sama.
            ->when(app()->bound('current_unit_ids'), fn ($q) => $q->whereIn('plantation_unit_id', app('current_unit_ids')))
            ->orderBy('period_month')
            ->get()
            ->map(fn (PdoBudgetCheck $c): array => [
                'document_type'     => $c->document_type,
                'document_id'       => $c->document_id,
                'unit_code'         => $c->plantationUnit?->code,
                'unit_name'         => $c->plantationUnit?->name,
                'period_year'       => $c->period_year,
                'period_month'      => $c->period_month,
                'subcategory_code'  => $c->subcategory?->code,
                'subcategory_name'  => $c->subcategory?->name,
                'pagu_sd_bulan'     => $c->pagu_sd_bulan,
                'pagu_setahun'      => $c->pagu_setahun,
                'terpakai'          => $c->terpakai(),
                'terpakai_tahun'    => $c->terpakai_tahun,
                'pelampauan'        => max(0, $c->terpakai() - $c->pagu_sd_bulan),
                'status'            => $c->status,
                'justification'     => $c->justification,
                'rkap_version_code' => $c->rkap_version_code,
                'checked_at'        => $c->checked_at,
                'checked_by'        => $c->checker?->full_name,
            ])->values()->all();

        return response()->json(['success' => true, 'data' => $baris]);
    }

    private function preview(PdoHeader|PdoSupplementaryHeader $document): JsonResponse
    {
        $aktif = $this->service->inScope($document);

        return response()->json([
            'success' => true,
            'data'    => [
                // Form perlu membedakan "diperiksa dan aman" dari "tidak diperiksa":
                // panel anggaran disembunyikan pada kasus kedua, bukan ditampilkan hijau.
                'enabled'      => $aktif,
                'start_period' => implode('-', array_map(
                    fn (int $n): string => str_pad((string) $n, 2, '0', STR_PAD_LEFT),
                    $this->settings->startPeriod($document->company_id),
                )),
                'checks'       => $aktif ? $this->service->preview($document) : [],
            ],
        ]);
    }

    private function current(string $jenis, string $documentId): JsonResponse
    {
        $pemeriksaan = PdoBudgetCheck::with('subcategory:id,code,name')
            ->where('document_type', $jenis)
            ->where('document_id', $documentId)
            ->where('is_current', true)
            ->get()
            ->sortBy(fn (PdoBudgetCheck $c): string => $c->subcategory?->code ?? '')
            ->map(fn (PdoBudgetCheck $c): array => [
                'subcategory_id'    => $c->subcategory_id,
                'subcategory_code'  => $c->subcategory?->code,
                'subcategory_name'  => $c->subcategory?->name,
                'period_year'       => $c->period_year,
                'period_month'      => $c->period_month,
                'rkap_version_id'   => $c->rkap_version_id,
                'rkap_version_code' => $c->rkap_version_code,
                'pagu_sd_bulan'     => $c->pagu_sd_bulan,
                'pagu_setahun'      => $c->pagu_setahun,
                'terpakai_lain'     => $c->terpakai_lain,
                'nilai_dokumen'     => $c->nilai_dokumen,
                'terpakai'          => $c->terpakai(),
                'terpakai_tahun'    => $c->terpakai_tahun,
                'sisa_sd_bulan'     => $c->sisaSdBulan(),
                // Besaran pelampauan ditampilkan apa adanya agar penyetuju tidak
                // perlu menghitung sendiri selisihnya (PDO-PGU-08).
                'pelampauan'        => max(0, $c->terpakai() - $c->pagu_sd_bulan),
                'status'            => $c->status,
                'justification'     => $c->justification,
                'checked_at'        => $c->checked_at,
            ])->values()->all();

        return response()->json(['success' => true, 'data' => $pemeriksaan]);
    }
}
