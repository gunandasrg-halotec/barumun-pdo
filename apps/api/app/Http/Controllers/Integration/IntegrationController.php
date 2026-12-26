<?php

namespace App\Http\Controllers\Integration;

use App\Http\Controllers\Controller;
use App\Http\Requests\Integration\BudgetUsageRequest;
use App\Models\Estate;
use App\Models\ExpenseSubcategory;
use App\Models\PlantationUnit;
use App\Models\Role;
use App\Models\User;
use App\Services\Integration\BudgetUsageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * PDO-API-02..04 — endpoint baca untuk server MCP `barumun-pdo`.
 *
 * Kontrak ditetapkan di SRS Tool MCP PDO v1.0 (PDO-MCP-01..03, PDO-MCP-K-01) dan
 * docs/API-SPEC-Integrasi-RKAP-v0.1.md. Tiga hal yang mengikat:
 *
 * - respons selalu objek JSON di dalam amplop {"success": true, "data": {...}} —
 *   klien MCP menolak array telanjang di root;
 * - daftar kosong tetap 200, bukan 404/403;
 * - 403 hanya berarti akunnya tidak berhak.
 *
 * `budget_usage` (PDO-API-04/05) kini ada: definisinya ditetapkan di SRS
 * Penyempurnaan PDO v1.0 §5 dan diterjemahkan di BudgetUsageService.
 */
class IntegrationController extends Controller
{
    /** PDO-API-09: peran yang menerima laporan berkala RKAP. */
    private const PERAN_PENERIMA_LAPORAN = [
        Role::DIREKTUR_KEUANGAN,
        Role::DIREKTUR_OPERASIONAL,
        Role::MANAJER_KEUANGAN,
        Role::MANAJER_KEBUN,
        Role::ASISTEN_KEBUN,
    ];

    /**
     * GET /v1/integration/estates — PDO-API-02.
     *
     * Kebun kini dibaca dari tabel `estates` (PDO-KBN-01), bukan diturunkan dari
     * `linked_unit_id`. Kebun = lokasi fisik yang memiliki anggaran sendiri (K-38),
     * dan lokasi bukan sesuatu yang bisa disimpulkan dari kolom relasi: KP-TERNAK
     * dan SS-RPL ditunjuk induknya, sedangkan BN dan JM tidak menunjuk siapa pun
     * justru karena keduanya kebun yang berbeda.
     *
     * Karena pengelompokannya data, perubahan keputusan cukup mengubah barisnya —
     * itulah yang terjadi pada K-38 (menutup X-04 dan IS-PDO-01). Pengelompokan ini
     * tidak mengubah hak akses siapa pun selama `shared_unit_access` mati.
     */
    public function estates(Request $request): JsonResponse
    {
        if (! $this->berhak($request)) {
            return $this->tidakBerhak();
        }

        $kebun = Estate::query()
            ->where('company_id', $request->user()->company_id)
            ->with(['units' => fn ($q) => $q->orderBy('code')])
            ->orderByRaw("CASE WHEN code = 'HO' THEN 1 ELSE 0 END")
            ->orderBy('code')
            ->get()
            ->map(fn (Estate $e): array => [
                'id'        => $e->id,
                'code'      => $e->code,
                'name'      => $e->name,
                'is_active' => $e->is_active,
                'units'     => $e->units->map(fn (PlantationUnit $u): array => [
                    'id'        => $u->id,
                    'code'      => $u->code,
                    'name'      => $u->name,
                    'is_active' => $u->is_active,
                ])->values()->all(),
            ])->values()->all();

        // Tidak ada kelompok "tanpa kebun": `plantation_units.estate_id` NOT NULL
        // (PDO-KBN-01, K-38), sehingga setiap unit pasti muncul di salah satu kebun
        // dan daftar ini selalu lengkap sebagai daftar unit yang ada.

        return response()->json(['success' => true, 'data' => ['kebun' => $kebun]]);
    }

    /**
     * GET /v1/integration/subcategories?include_inactive=0|1 — PDO-API-04.
     *
     * `include_inactive` dikirim MCP sebagai `0`/`1`, selalu ada.
     */
    public function subcategories(Request $request): JsonResponse
    {
        if (! $this->berhak($request)) {
            return $this->tidakBerhak();
        }

        $query = ExpenseSubcategory::query()
            ->with('category:id,code,name')
            ->withCount('items')
            ->orderBy('display_order')
            ->orderBy('code');

        if (! $request->boolean('include_inactive')) {
            $query->where('is_active', true);
        }

        $subkategori = $query->get()->map(fn (ExpenseSubcategory $s): array => [
            'id'         => $s->id,
            'code'       => $s->code,
            'name'       => $s->name,
            'is_active'  => $s->is_active,
            'item_count' => (int) $s->items_count,
            'category'   => $s->category === null ? null : [
                'id'   => $s->category->id,
                'code' => $s->category->code,
                'name' => $s->category->name,
            ],
        ])->values()->all();

        return response()->json(['success' => true, 'data' => ['subkategori' => $subkategori]]);
    }

    /**
     * GET /v1/integration/roles — PDO-API-03.
     */
    public function roles(Request $request): JsonResponse
    {
        if (! $this->berhak($request)) {
            return $this->tidakBerhak();
        }

        $peran = Role::orderBy('code')->get(['id', 'code', 'name', 'description'])
            ->map(fn (Role $r): array => [
                'id'          => $r->id,
                'code'        => $r->code,
                'name'        => $r->name,
                'description' => $r->description,
                'is_active'   => true,
            ])->values()->all();

        // SRS Penyempurnaan PDO menamai kunci ini `roles`, sedangkan klien MCP yang
        // sudah rilis membaca `peran`. Keduanya dikirim dengan isi yang sama supaya
        // tidak ada klien yang perlu dirilis ulang berbarengan dengan PDO.
        return response()->json(['success' => true, 'data' => ['peran' => $peran, 'roles' => $peran]]);
    }

    /**
     * GET /v1/integration/whoami — PDO-API-01.
     *
     * Satu-satunya endpoint integrasi yang terbuka untuk semua pengguna
     * terautentikasi: RKAP memakainya saat login untuk mengetahui peran dan
     * cakupan unit pemilik token (SRS RKAP SRS-05).
     */
    public function whoami(Request $request): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $this->akses($request->user())]);
    }

    /**
     * GET /v1/integration/users/{user}/access — PDO-API-08.
     *
     * Dipakai RKAP menyegarkan peran & cakupan pengguna tiap 60 menit tanpa harus
     * menyimpan token pengguna (JOB-03, K-28). Hanya akun layanan yang boleh,
     * karena ia membaca data pengguna lain.
     */
    public function userAccess(Request $request, string $user): JsonResponse
    {
        if (! $request->user()?->hasRole(Role::INTEGRASI_RKAP)) {
            return $this->tidakBerhak();
        }

        $target = User::with(['role', 'plantationUnit.estate'])->find($user);

        if ($target === null) {
            return response()->json([
                'success' => false,
                'error'   => ['code' => 'NOT_FOUND', 'message' => 'Pengguna tidak ditemukan.'],
            ], 404);
        }

        return response()->json(['success' => true, 'data' => $this->akses($target)]);
    }

    /**
     * GET /v1/integration/report-recipients — PDO-API-09 (K-53, K-54).
     *
     * Penerima laporan berkala RKAP: pengguna aktif berperan Direktur Keuangan,
     * Direktur Operasional, Manajer Keuangan, Manajer Kebun, atau Asisten Kebun.
     * Hanya akun layanan (INTEGRASI_RKAP) yang boleh — ADMIN dan peran lain
     * ditolak, karena endpoint ini membuka nomor WhatsApp orang lain. Tidak ada
     * kolom selain yang ditetapkan SRS; `nomor_whatsapp` kosong dikirim null.
     * Pengguna yang dihapus (soft delete) atau nonaktif tidak ikut.
     */
    public function reportRecipients(Request $request): JsonResponse
    {
        if (! $request->user()?->hasRole(Role::INTEGRASI_RKAP)) {
            return $this->tidakBerhak();
        }

        $companyId = $request->user()->company_id;

        $semuaUnit = null;
        $penerima  = User::query()
            ->where('company_id', $companyId)
            ->where('is_active', true)
            ->whereHas('role', fn ($q) => $q->whereIn('code', self::PERAN_PENERIMA_LAPORAN))
            ->with(['role', 'plantationUnit.estate'])
            ->orderBy('full_name')
            ->orderBy('id')
            ->get()
            ->map(function (User $u) use ($companyId, &$semuaUnit): array {
                $unitIds = $u->accessibleUnitIds();

                if ($unitIds === null) {
                    $semuaUnit ??= PlantationUnit::query()
                        ->where('company_id', $companyId)->orderBy('code')->pluck('code')->all();
                    $unit = $semuaUnit;
                } else {
                    $unit = PlantationUnit::query()
                        ->where('company_id', $companyId)->whereIn('id', $unitIds)
                        ->orderBy('code')->pluck('code')->all();
                }

                $nomor = trim((string) $u->whatsapp_number);

                return [
                    'user_id'        => $u->id,
                    'nama'           => $u->full_name,
                    'email'          => $u->email,
                    'peran'          => $u->role?->code,
                    'unit'           => array_values($unit),
                    'nomor_whatsapp' => $nomor === '' ? null : $nomor,
                ];
            })->values()->all();

        return response()->json(['success' => true, 'data' => ['penerima' => $penerima]]);
    }

    /**
     * GET /v1/integration/budget-usage — PDO-API-04.
     *
     * Semua parameter wajib; validasinya di BudgetUsageRequest. Angkanya
     * didefinisikan PDO-API-05 dan dihitung BudgetUsageService, yang juga dipakai
     * pengecekan pagu PDO-PGU-03 — agar "terpakai" di PDO dan "diajukan" di RKAP
     * tidak pernah berbeda.
     */
    public function budgetUsage(BudgetUsageRequest $request, BudgetUsageService $service): JsonResponse
    {
        if (! $this->berhak($request)) {
            return $this->tidakBerhak();
        }

        $tahun = (int) $request->validated('year');

        $baris = $service->rows(
            companyId: $request->user()->company_id,
            year: $tahun,
            unitIds: $request->validated('units'),
            monthFrom: (int) $request->validated('month_from'),
            monthTo: (int) $request->validated('month_to'),
        );

        return response()->json(['success' => true, 'data' => ['year' => $tahun, 'rows' => $baris]]);
    }

    /**
     * Bentuk jawaban bersama PDO-API-01 dan PDO-API-08.
     *
     * Cakupan unit diambil dari User::accessibleUnitIds() — sumber yang sama dengan
     * yang dipakai row-level security PDO — sehingga RKAP tidak pernah memberi
     * seseorang lebih luas daripada yang benar-benar ia punya di PDO.
     *
     * @return array<string,mixed>
     */
    private function akses(User $pengguna): array
    {
        $unitIds = $pengguna->accessibleUnitIds();

        $unit = PlantationUnit::query()
            ->where('company_id', $pengguna->company_id)
            ->when($unitIds !== null, fn ($q) => $q->whereIn('id', $unitIds))
            ->with('estate:id,code')
            ->orderBy('code')
            ->get(['id', 'code', 'estate_id']);

        return [
            'id'            => $pengguna->id,
            'name'          => $pengguna->full_name,
            'email'         => $pengguna->email,
            'role_code'     => $pengguna->role?->code,
            'unit_ids'      => $unit->pluck('id')->values()->all(),
            'unit_codes'    => $unit->pluck('code')->values()->all(),
            'estate_codes'  => $unit->pluck('estate.code')->filter()->unique()->values()->all(),
            // Peran lintas unit tidak terikat daftar unit; RKAP memakai penanda ini
            // untuk membedakan "semua unit" dari "kebetulan semua unit terdaftar".
            'all_units'     => $unitIds === null,
            'is_active'     => (bool) $pengguna->is_active,
        ];
    }

    /**
     * PDO-ROL-02: akun integrasi, ADMIN, dan peran keuangan/direksi yang boleh
     * membaca lintas unit. ADMIN tetap diizinkan selama instans MCP produksi masih
     * memakai akun ADMIN (peralihan PDO-ROL-03).
     */
    private function berhak(Request $request): bool
    {
        return $request->user()?->hasAnyRole(Role::INTEGRATION_READER_ROLES) === true;
    }

    private function tidakBerhak(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'error'   => ['code' => 'FORBIDDEN', 'message' => 'Akun integrasi tidak berhak.'],
        ], 403);
    }
}
