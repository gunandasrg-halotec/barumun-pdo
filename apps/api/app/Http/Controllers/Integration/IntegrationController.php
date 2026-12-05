<?php

namespace App\Http\Controllers\Integration;

use App\Http\Controllers\Controller;
use App\Models\ExpenseSubcategory;
use App\Models\PlantationUnit;
use App\Models\Role;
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
 * `budget_usage` (PDO-API-05/06) sengaja belum ada di sini: definisi "anggaran
 * final" belum ditetapkan pemilik produk (§4.4 API-SPEC).
 */
class IntegrationController extends Controller
{
    /**
     * GET /v1/integration/estates — PDO-API-02.
     *
     * `linked_unit_id` menunjuk dari kebun ke unit satelitnya, bukan sebaliknya:
     * KP → KP-TERNAK dan SS → SS-RPL. Satelit dibuat agar pekerjaan tertentu punya
     * anggaran dan realisasi dana operasional sendiri (SS-RPL untuk replanting di
     * Sosa), jadi ia bukan kebun berdiri sendiri. Maka kebun = unit yang tidak
     * ditunjuk unit lain, dan `units` = unit itu sendiri + satelitnya.
     *
     * BN dan JM adalah dua kebun **berbeda** yang kebetulan dikelola asisten kebun
     * dan kerani yang sama — bukan satu kebun berisi dua unit. Uji penerimaan SRS
     * Tool MCP PDO §5 yang menulis "Binanga = {BN, JM}" karena itu tidak sesuai
     * keadaan sebenarnya; lihat isu X-04 di repositori dokumen RKAP.
     */
    public function estates(Request $request): JsonResponse
    {
        if (! $this->berhak($request)) {
            return $this->tidakBerhak();
        }

        $unit = PlantationUnit::where('company_id', $request->user()->company_id)
            ->orderByRaw("CASE WHEN code = 'HO' THEN 1 ELSE 0 END")
            ->orderBy('code')
            ->get(['id', 'code', 'name', 'linked_unit_id', 'is_active']);

        $satelit = $unit->pluck('linked_unit_id')->filter()->unique()->flip();
        $perId = $unit->keyBy('id');

        $kebun = $unit
            ->reject(fn (PlantationUnit $u): bool => $satelit->has($u->id))
            ->map(function (PlantationUnit $induk) use ($perId): array {
                $anggota = collect([$induk]);
                if ($induk->linked_unit_id !== null && $perId->has($induk->linked_unit_id)) {
                    $anggota->push($perId->get($induk->linked_unit_id));
                }

                return [
                    'id'        => $induk->id,
                    'code'      => $induk->code,
                    'name'      => $induk->name,
                    'is_active' => $induk->is_active,
                    'units'     => $anggota->map(fn (PlantationUnit $u): array => [
                        'id'        => $u->id,
                        'code'      => $u->code,
                        'name'      => $u->name,
                        'is_active' => $u->is_active,
                    ])->values()->all(),
                ];
            })->values()->all();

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

        return response()->json(['success' => true, 'data' => ['peran' => $peran]]);
    }

    /**
     * Hanya akun integrasi dan ADMIN yang boleh membaca endpoint ini.
     * ADMIN tetap diizinkan karena instans MCP yang berjalan sekarang masih
     * memakai akun ADMIN sampai akun INTEGRASI_RKAP dibuat (§5 API-SPEC).
     */
    private function berhak(Request $request): bool
    {
        $pengguna = $request->user();

        return $pengguna !== null
            && ($pengguna->hasRole(Role::INTEGRASI_RKAP) || $pengguna->hasRole(Role::ADMIN));
    }

    private function tidakBerhak(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'error'   => ['code' => 'FORBIDDEN', 'message' => 'Akun integrasi tidak berhak.'],
        ], 403);
    }
}
