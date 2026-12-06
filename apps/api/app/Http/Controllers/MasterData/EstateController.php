<?php

namespace App\Http\Controllers\MasterData;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Estate;
use App\Models\PlantationUnit;
use App\Models\Role;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * PDO-KBN-01..03 — layar admin Kebun.
 *
 * Kebun adalah dimensi pelaporan; satu-satunya setelannya yang menyentuh hak akses
 * adalah `shared_unit_access` (PDO-KBN-03), yang karena itu dicatat ke audit log
 * secara terpisah dan tidak dapat diubah oleh siapa pun selain ADMIN.
 */
class EstateController extends Controller
{
    /** GET /v1/estates — dibuka untuk semua pengguna; dipakai pilihan filter laporan. */
    public function index(Request $request): JsonResponse
    {
        $kebun = Estate::where('company_id', $request->user()->company_id)
            ->withCount('units')
            ->orderByRaw("CASE WHEN code = 'HO' THEN 1 ELSE 0 END")
            ->orderBy('code')
            ->get()
            ->map(fn (Estate $e): array => [
                'id'                 => $e->id,
                'code'               => $e->code,
                'name'               => $e->name,
                'is_active'          => $e->is_active,
                'shared_unit_access' => $e->shared_unit_access,
                'unit_count'         => (int) $e->units_count,
            ])->values()->all();

        return response()->json(['success' => true, 'data' => $kebun]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->requireAdmin($request);

        $data = $request->validate($this->rules($request));

        $kebun = Estate::create($data + ['company_id' => $request->user()->company_id]);

        AuditLog::record(
            actor: $request->user(),
            entityType: 'estates',
            entityId: $kebun->id,
            action: 'INSERT',
            oldValues: null,
            newValues: $kebun->toArray(),
        );

        return response()->json(['success' => true, 'data' => $kebun, 'message' => 'Kebun berhasil dibuat.'], 201);
    }

    public function update(Request $request, Estate $estate): JsonResponse
    {
        $this->requireAdmin($request);
        $this->requireSameCompany($request, $estate);

        $data = $request->validate($this->rules($request, $estate));

        $lama = $estate->toArray();
        $estate->update($data);

        AuditLog::record(
            actor: $request->user(),
            entityType: 'estates',
            entityId: $estate->id,
            action: 'UPDATE',
            oldValues: $lama,
            newValues: $estate->fresh()->toArray(),
        );

        return response()->json(['success' => true, 'data' => $estate->fresh(), 'message' => 'Kebun berhasil diperbarui.']);
    }

    /**
     * Kebun yang masih menaungi unit tidak dihapus: `plantation_units.estate_id`
     * memakai restrictOnDelete, dan menghapusnya akan membuat unit kehilangan
     * kelompok pelaporannya tanpa jejak. Pindahkan unitnya lebih dulu.
     */
    public function destroy(Request $request, Estate $estate): JsonResponse
    {
        $this->requireAdmin($request);
        $this->requireSameCompany($request, $estate);

        $jumlah = PlantationUnit::where('estate_id', $estate->id)->count();

        if ($jumlah > 0) {
            return response()->json([
                'success' => false,
                'error'   => [
                    'code'    => 'ESTATE_IN_USE',
                    'message' => "Kebun ini masih menaungi {$jumlah} unit. Pindahkan unitnya terlebih dahulu.",
                ],
            ], 409);
        }

        $lama = $estate->toArray();
        $estate->delete();

        AuditLog::record(
            actor: $request->user(),
            entityType: 'estates',
            entityId: $lama['id'],
            action: 'DELETE',
            oldValues: $lama,
            newValues: null,
        );

        return response()->json(['success' => true, 'message' => 'Kebun berhasil dihapus.']);
    }

    /** @return array<string,mixed> */
    private function rules(Request $request, ?Estate $estate = null): array
    {
        $wajib = $estate === null ? 'required' : 'sometimes';

        return [
            'code' => [
                $wajib, 'string', 'max:10',
                Rule::unique('estates', 'code')
                    ->where('company_id', $request->user()->company_id)
                    ->ignore($estate?->id),
            ],
            'name'               => [$wajib, 'string', 'max:255'],
            'is_active'          => ['sometimes', 'boolean'],
            // PDO-KBN-03: menyalakan ini memperluas akses KERANI/ASISTEN ke seluruh
            // unit sekebun. Sejak K-38 hanya relevan bagi kebun ber-unit jamak
            // (Kota Pinang, Sosa); default mati.
            'shared_unit_access' => ['sometimes', 'boolean'],
        ];
    }

    private function requireAdmin(Request $request): void
    {
        if (! $request->user()?->hasRole(Role::ADMIN)) {
            abort(response()->json([
                'success' => false,
                'error'   => ['code' => 'FORBIDDEN', 'message' => 'Hanya ADMIN yang dapat mengelola Kebun.'],
            ], 403));
        }
    }

    private function requireSameCompany(Request $request, Estate $estate): void
    {
        if ($estate->company_id !== $request->user()->company_id) {
            abort(response()->json([
                'success' => false,
                'error'   => ['code' => 'FORBIDDEN', 'message' => 'Kebun ini bukan milik perusahaan Anda.'],
            ], 403));
        }
    }
}
