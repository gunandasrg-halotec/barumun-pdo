<?php

namespace App\Http\Controllers\MasterData;

use App\Http\Controllers\Controller;
use App\Http\Requests\MasterData\UpdatePlantationUnitPayrollMappingRequest;
use App\Models\PlantationUnit;
use App\Services\MasterData\MasterDataService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PlantationUnitController extends Controller
{
    public function __construct(private readonly MasterDataService $service) {}

    public function index(Request $request): JsonResponse
    {
        $query = PlantationUnit::where('company_id', $request->user()->company_id)
            ->where('is_active', true)
            ->with('estate:id,code,name')
            ->orderByRaw("CASE WHEN code = 'HO' THEN 1 ELSE 0 END")
            ->orderBy('code');

        if ($request->boolean('exclude_ho')) {
            $query->where('code', '!=', 'HO');
        }

        return response()->json([
            'success' => true,
            // PDO-MCP-K-01: `is_active` wajib ikut; tool list_units MCP menolak unit tanpa field ini.
            // PDO-KBN-01: estate_id ikut agar layar admin Unit Kebun dapat menampilkan
            // dan mengubah kebunnya.
            'data'    => $query->get(['id', 'code', 'name', 'is_active', 'estate_id', 'payroll_estate_external_id', 'account_code_kas_kebun']),
        ]);
    }

    public function updatePayrollEstateMapping(
        UpdatePlantationUnitPayrollMappingRequest $request,
        PlantationUnit $plantationUnit,
    ): JsonResponse {
        if ($plantationUnit->company_id !== $request->user()->company_id) {
            return response()->json([
                'success' => false,
                'error'   => ['code' => 'FORBIDDEN', 'message' => 'Anda tidak berhak memperbarui unit ini.'],
            ], 403);
        }

        $updated = $this->service->updatePlantationUnitPayrollMapping(
            $plantationUnit,
            $request->validated(),
            $request->user()
        );

        return response()->json([
            'success' => true,
            'data'    => $updated,
            'message' => 'Payroll Estate Mapping berhasil diperbarui.',
        ]);
    }
}
