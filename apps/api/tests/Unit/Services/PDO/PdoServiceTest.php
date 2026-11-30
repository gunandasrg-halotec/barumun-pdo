<?php

namespace Tests\Unit\Services\PDO;

use App\Models\Company;
use App\Models\ExpenseCategory;
use App\Models\ExpenseItem;
use App\Models\ExpenseSubcategory;
use App\Models\PdoDetail;
use App\Models\PdoHeader;
use App\Models\PdoSupplementaryHeader;
use App\Models\PlantationUnit;
use App\Models\RealizationEntry;
use App\Models\Role;
use App\Models\TransferEntry;
use App\Models\User;
use App\Services\PDO\PdoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class PdoServiceTest extends TestCase
{
    use RefreshDatabase;

    private PdoService $service;
    private User $kerani;
    private PlantationUnit $unit;
    private string $companyId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service   = new PdoService();
        $this->companyId = Company::factory()->create()->id;

        $keraniRole   = Role::factory()->create(['code' => Role::KERANI]);
        $this->unit   = PlantationUnit::factory()->create(['company_id' => $this->companyId]);
        $this->kerani = User::factory()->create([
            'company_id'         => $this->companyId,
            'role_id'            => $keraniRole->id,
            'plantation_unit_id' => $this->unit->id,
        ]);
    }

    // ─────────────────────────────────────────────────────
    // BR-PDO-001: Satu PDO per unit per bulan/tahun
    // ─────────────────────────────────────────────────────

    public function test_cannot_create_duplicate_pdo_for_same_unit_and_period(): void
    {
        $this->service->createPdo([
            'plantation_unit_id' => $this->unit->id,
            'period_month'       => 6,
            'period_year'        => 2026,
        ], $this->kerani);

        $this->expectException(\Illuminate\Http\Exceptions\HttpResponseException::class);

        $this->service->createPdo([
            'plantation_unit_id' => $this->unit->id,
            'period_month'       => 6,
            'period_year'        => 2026,
        ], $this->kerani);
    }

    public function test_ss_rpl_can_have_multiple_final_pdo_in_same_period(): void
    {
        $rpl = PlantationUnit::factory()->create(['company_id' => $this->companyId, 'code' => 'SS-RPL']);
        $period = ['plantation_unit_id' => $rpl->id, 'period_month' => 6, 'period_year' => 2026];

        $pdo1 = $this->service->createPdo($period, $this->kerani);
        $pdo1->update(['status' => PdoHeader::STATUS_FINAL]);

        $pdo2 = $this->service->createPdo($period, $this->kerani);
        $pdo2->update(['status' => PdoHeader::STATUS_FINAL]);

        $this->assertNotEquals($pdo1->pdo_number, $pdo2->pdo_number);
        $this->assertSame(2, PdoHeader::withoutGlobalScopes()
            ->where('plantation_unit_id', $rpl->id)
            ->where('period_month', 6)->where('period_year', 2026)
            ->where('status', PdoHeader::STATUS_FINAL)
            ->count());
    }

    public function test_other_units_still_limited_to_one_pdo_per_period_when_copying(): void
    {
        $source = $this->service->createPdo([
            'plantation_unit_id' => $this->unit->id,
            'period_month'       => 6,
            'period_year'        => 2026,
        ], $this->kerani);

        $this->expectException(\Illuminate\Http\Exceptions\HttpResponseException::class);

        $this->service->createPdoFromExisting([
            'source_pdo_id'      => $source->id,
            'plantation_unit_id' => $this->unit->id,
            'period_month'       => 6,
            'period_year'        => 2026,
        ], $this->kerani);
    }

    public function test_can_create_pdo_for_different_periods(): void
    {
        $pdo1 = $this->service->createPdo([
            'plantation_unit_id' => $this->unit->id,
            'period_month'       => 5,
            'period_year'        => 2026,
        ], $this->kerani);

        $pdo2 = $this->service->createPdo([
            'plantation_unit_id' => $this->unit->id,
            'period_month'       => 6,
            'period_year'        => 2026,
        ], $this->kerani);

        $this->assertNotEquals($pdo1->id, $pdo2->id);
    }

    // ─────────────────────────────────────────────────────
    // BR-PDO-002: Template otomatis dari item rutin
    // ─────────────────────────────────────────────────────

    public function test_creates_pdo_with_routine_items_as_template(): void
    {
        $this->createRoutineItem('A1-001', 'Gaji Manager');
        $this->createRoutineItem('A1-002', 'Gaji Staff');

        $pdo = $this->service->createPdo([
            'plantation_unit_id' => $this->unit->id,
            'period_month'       => 6,
            'period_year'        => 2026,
        ], $this->kerani);

        $this->assertEquals(2, $pdo->details()->count());
        $this->assertEquals(0, $pdo->details()->first()->amount); // amount=0, diisi KERANI
    }

    public function test_pdo_without_routine_items_starts_empty(): void
    {
        // Tidak ada routine items
        $pdo = $this->service->createPdo([
            'plantation_unit_id' => $this->unit->id,
            'period_month'       => 7,
            'period_year'        => 2026,
        ], $this->kerani);

        $this->assertEquals(0, $pdo->details()->count());
    }

    public function test_non_routine_items_not_included_in_template(): void
    {
        $this->createRoutineItem('A1-001', 'Gaji Rutin');
        $this->createNonRoutineItem('B1-001', 'Biaya Tidak Rutin');

        $pdo = $this->service->createPdo([
            'plantation_unit_id' => $this->unit->id,
            'period_month'       => 8,
            'period_year'        => 2026,
        ], $this->kerani);

        $this->assertEquals(1, $pdo->details()->count());
        $this->assertEquals('Gaji Rutin', $pdo->details()->first()->description);
    }

    public function test_routine_item_snapshots_account_unit_rate(): void
    {
        $category = ExpenseCategory::factory()->create(['company_id' => $this->companyId]);
        $sub      = ExpenseSubcategory::factory()->create(['category_id' => $category->id]);
        $item     = ExpenseItem::factory()->create([
            'subcategory_id'         => $sub->id,
            'code'                   => 'A1-001',
            'name'                   => 'Gaji Manager',
            'is_routine'             => true,
            'is_active'              => true,
            'default_account_number' => '5101001',
            'default_unit'           => 'Orang',
            'default_rate'           => 15000000,
        ]);

        $pdo    = $this->service->createPdo(['plantation_unit_id' => $this->unit->id, 'period_month' => 9, 'period_year' => 2026], $this->kerani);
        $detail = $pdo->details()->first();

        $this->assertEquals('5101001', $detail->account_number);
        $this->assertEquals('Orang', $detail->unit);
        $this->assertEquals(15000000, $detail->rate);
    }

    // ─────────────────────────────────────────────────────
    // BR-PDO-003: Hanya bisa edit saat draft
    // ─────────────────────────────────────────────────────

    public function test_cannot_edit_pdo_not_in_draft(): void
    {
        $pdo = PdoHeader::factory()->create([
            'company_id'         => $this->companyId,
            'plantation_unit_id' => $this->unit->id,
            'created_by'         => $this->kerani->id,
            'status'             => PdoHeader::STATUS_SUBMITTED,
        ]);

        $this->expectException(\Illuminate\Http\Exceptions\HttpResponseException::class);

        $this->service->updatePdo($pdo, ['notes' => 'coba ubah'], $this->kerani);
    }

    public function test_cannot_delete_pdo_not_in_draft(): void
    {
        $pdo = PdoHeader::factory()->create([
            'company_id'         => $this->companyId,
            'plantation_unit_id' => $this->unit->id,
            'created_by'         => $this->kerani->id,
            'status'             => PdoHeader::STATUS_SUBMITTED,
        ]);

        $this->expectException(\Illuminate\Http\Exceptions\HttpResponseException::class);

        $this->service->deletePdo($pdo, $this->kerani);
    }

    // ─────────────────────────────────────────────────────
    // PDO Details — snapshot & audit
    // ─────────────────────────────────────────────────────

    public function test_add_detail_snapshots_item_fields(): void
    {
        $category = ExpenseCategory::factory()->create(['company_id' => $this->companyId]);
        $sub      = ExpenseSubcategory::factory()->create(['category_id' => $category->id]);
        $item     = ExpenseItem::factory()->create([
            'subcategory_id'         => $sub->id,
            'default_account_number' => '5102001',
            'default_unit'           => 'Liter',
            'default_rate'           => 10000,
            'is_active'              => true,
        ]);

        $pdo    = $this->makeDraftPdo();
        $detail = $this->service->addDetail($pdo, [
            'expense_item_id' => $item->id,
            'description'     => 'Pembelian BBM',
            'amount'          => 500000,
        ], $this->kerani);

        $this->assertEquals('5102001', $detail->account_number);
        $this->assertEquals('Liter', $detail->unit);
        $this->assertEquals(10000, $detail->rate);
    }

    public function test_pdo_number_format_correct(): void
    {
        $pdo = $this->service->createPdo([
            'plantation_unit_id' => $this->unit->id,
            'period_month'       => 6,
            'period_year'        => 2026,
        ], $this->kerani);

        $this->assertMatchesRegularExpression('/^PDO-2026-06-.+-\d{3}$/', $pdo->pdo_number);
    }

    public function test_list_pdo_includes_two_fund_position_columns(): void
    {
        $pdo = PdoHeader::factory()->create([
            'company_id'         => $this->companyId,
            'plantation_unit_id' => $this->unit->id,
            'created_by'         => $this->kerani->id,
            'status'             => PdoHeader::STATUS_DRAFT,
            // Periode dipatok supaya deterministik; PdoHeaderFactory memilih bulan/tahun
            // ACAK 2024-2026.
            'period_year'         => now()->year,
            'period_month'        => now()->month,
        ]);

        $detail = PdoDetail::factory()->create([
            'pdo_header_id' => $pdo->id,
            'amount'        => 900000,
        ]);

        TransferEntry::factory()->create([
            'pdo_detail_id' => $detail->id,
            'recorded_by'   => $this->kerani->id,
            'amount'        => 700000,
        ]);

        RealizationEntry::factory()->create([
            'pdo_detail_id' => $detail->id,
            'recorded_by'   => $this->kerani->id,
            'amount'        => 250000,
        ]);

        // Total Pengajuan dibaca dari kolom tersimpan grand_total_amount — di produksi
        // selalu disinkronkan PdoService; PdoDetail::factory() melewati jalur itu.
        $this->service->syncGrandTotal($pdo);

        $row = $this->service->listPdo()->getCollection()->firstWhere('id', $pdo->id);

        $this->assertNotNull($row);
        $this->assertEquals(900000, (int) $row->total_amount);
        $this->assertEquals(700000, (int) $row->total_transferred);
        $this->assertEquals(250000, (int) $row->total_realized);

        // Dua sudut pandang posisi dana — TANPA saldo awal kas kebun: Daftar PDO adalah
        // rekap PER PDO, kas berjalan ada di Buku Kas Kebun.
        $this->assertEquals(200000, (int) $row->belum_ditransfer);      // 900.000 − 700.000
        $this->assertEquals(450000, (int) $row->saldo_atas_transfer);   // 700.000 − 250.000
    }

    public function test_list_pdo_saldo_not_inflated_by_unrealized_deduction(): void
    {
        $pdo = PdoHeader::factory()->create([
            'company_id'         => $this->companyId,
            'plantation_unit_id' => $this->unit->id,
            'created_by'         => $this->kerani->id,
            'status'             => PdoHeader::STATUS_DRAFT,
            // Periode dipatok supaya deterministik; PdoHeaderFactory memilih bulan/tahun
            // ACAK 2024-2026.
            'period_year'         => now()->year,
            'period_month'        => now()->month,
        ]);

        $detail = PdoDetail::factory()->create(['pdo_header_id' => $pdo->id, 'amount' => 8_894_864]);
        TransferEntry::factory()->create(['pdo_detail_id' => $detail->id, 'amount' => 8_894_864, 'transfer_destination' => 'rek_kebun']);

        $dedItem   = \App\Models\ExpenseItem::factory()->create(['is_deduction' => true]);
        $dedDetail = PdoDetail::factory()->create(['pdo_header_id' => $pdo->id, 'expense_item_id' => $dedItem->id, 'amount' => 4_500_000]);
        TransferEntry::factory()->create([
            'pdo_detail_id' => $dedDetail->id, 'amount' => -4_500_000, 'transfer_destination' => 'rek_kebun',
            'entry_source' => 'system', 'is_auto_generated' => true,
        ]);

        $row = $this->service->listPdo()->getCollection()->firstWhere('id', $pdo->id);

        $this->assertNotNull($row);
        $this->assertEquals(4_394_864, (int) $row->total_transferred);
        $this->assertEquals(0, (int) $row->total_realized);
        $this->assertEquals(4_394_864, (int) $row->saldo_atas_transfer);
    }

    /**
     * Regresi PDO Juli: potongan harus dinetkan penuh begitu realisasinya tercatat.
     * Pernah rusak (KP saldo −7.026.778 dari seharusnya 4.073.222) saat netting
     * dihapus total demi memperbaiki kasus "belum ada realisasi" di atas.
     *
     * Kategori dibuat EKSPLISIT: di produksi item POTONGAN PANJAR selalu berada di
     * kategori yang sama dengan pekerjaan yang dipotongnya, dan netting memang
     * di-clamp per kategori (lihat PdoService::effectiveRealizedSql()). Kalau
     * memakai factory polos, tiap item mendapat kategori sendiri-sendiri sehingga
     * skenarionya tidak mewakili data nyata.
     */
    public function test_list_pdo_nets_deduction_fully_once_realized(): void
    {
        $pdo = PdoHeader::factory()->create([
            'company_id'         => $this->companyId,
            'plantation_unit_id' => $this->unit->id,
            'created_by'         => $this->kerani->id,
            'status'             => PdoHeader::STATUS_DRAFT,
            // Periode dipatok supaya deterministik; PdoHeaderFactory memilih bulan/tahun
            // ACAK 2024-2026.
            'period_year'         => now()->year,
            'period_month'        => now()->month,
        ]);

        $cat = ExpenseCategory::factory()->create(['company_id' => $this->companyId]);
        $sub = ExpenseSubcategory::factory()->create(['category_id' => $cat->id]);

        $item   = ExpenseItem::factory()->create(['subcategory_id' => $sub->id]);
        $detail = PdoDetail::factory()->create(['pdo_header_id' => $pdo->id, 'expense_item_id' => $item->id, 'amount' => 5_000_000]);
        TransferEntry::factory()->create(['pdo_detail_id' => $detail->id, 'amount' => 4_000_000, 'transfer_destination' => 'rek_kebun']);
        RealizationEntry::factory()->create([
            'pdo_detail_id'  => $detail->id,
            'amount'         => 5_000_000,
            'funding_source' => RealizationEntry::FUNDING_KAS_KEBUN,
        ]);

        // Potongan di KATEGORI YANG SAMA — persis seperti data produksi.
        $dedItem   = ExpenseItem::factory()->create(['subcategory_id' => $sub->id, 'is_deduction' => true]);
        $dedDetail = PdoDetail::factory()->create(['pdo_header_id' => $pdo->id, 'expense_item_id' => $dedItem->id, 'amount' => 1_000_000]);
        TransferEntry::factory()->create([
            'pdo_detail_id' => $dedDetail->id, 'amount' => -1_000_000, 'transfer_destination' => 'rek_kebun',
            'entry_source' => 'system', 'is_auto_generated' => true,
        ]);

        $row = $this->service->listPdo()->getCollection()->firstWhere('id', $pdo->id);

        $this->assertNotNull($row);
        $this->assertEquals(3_000_000, (int) $row->total_transferred);  // 4.000.000 − 1.000.000
        $this->assertEquals(4_000_000, (int) $row->total_realized);     // 5.000.000 − 1.000.000
        $this->assertEquals(-1_000_000, (int) $row->saldo_atas_transfer);
    }

    /**
     * Kredit potongan TIDAK boleh melewati batas kategori — kategori yang tidak punya
     * panjar sama sekali tetap menampilkan realisasinya utuh. Skop ini WAJIB sama
     * dengan RecapQueryService, kalau tidak Daftar PDO dan Rekap Buku Kas akan
     * menampilkan angka Realisasi berbeda untuk PDO yang sama (kasus KP Agustus 2026:
     * Daftar PDO 27.718.000 vs Rekap 30.615.000 saat clamp masih PDO-wide).
     */
    public function test_list_pdo_deduction_does_not_consume_other_category_realization(): void
    {
        $pdo = PdoHeader::factory()->create([
            'company_id'         => $this->companyId,
            'plantation_unit_id' => $this->unit->id,
            'created_by'         => $this->kerani->id,
            'status'             => PdoHeader::STATUS_DRAFT,
            // Periode dipatok supaya deterministik; PdoHeaderFactory memilih bulan/tahun
            // ACAK 2024-2026.
            'period_year'         => now()->year,
            'period_month'        => now()->month,
        ]);

        // Kategori A: realisasi 5.000.000, tanpa panjar.
        $catA  = ExpenseCategory::factory()->create(['company_id' => $this->companyId]);
        $subA  = ExpenseSubcategory::factory()->create(['category_id' => $catA->id]);
        $itemA = ExpenseItem::factory()->create(['subcategory_id' => $subA->id]);
        $detA  = PdoDetail::factory()->create(['pdo_header_id' => $pdo->id, 'expense_item_id' => $itemA->id, 'amount' => 5_000_000]);
        TransferEntry::factory()->create(['pdo_detail_id' => $detA->id, 'amount' => 5_000_000, 'transfer_destination' => 'rek_kebun']);
        RealizationEntry::factory()->create([
            'pdo_detail_id'  => $detA->id,
            'amount'         => 5_000_000,
            'funding_source' => RealizationEntry::FUNDING_KAS_KEBUN,
        ]);

        // Kategori B: panjar 1.000.000 yang belum direalisasi sama sekali.
        $catB    = ExpenseCategory::factory()->create(['company_id' => $this->companyId]);
        $subB    = ExpenseSubcategory::factory()->create(['category_id' => $catB->id]);
        $dedItem = ExpenseItem::factory()->create(['subcategory_id' => $subB->id, 'is_deduction' => true]);
        $dedDet  = PdoDetail::factory()->create(['pdo_header_id' => $pdo->id, 'expense_item_id' => $dedItem->id, 'amount' => 1_000_000]);
        TransferEntry::factory()->create([
            'pdo_detail_id' => $dedDet->id, 'amount' => -1_000_000, 'transfer_destination' => 'rek_kebun',
            'entry_source' => 'system', 'is_auto_generated' => true,
        ]);

        $row = $this->service->listPdo()->getCollection()->firstWhere('id', $pdo->id);

        $this->assertNotNull($row);
        $this->assertEquals(4_000_000, (int) $row->total_transferred); // 5.000.000 − 1.000.000
        // Realisasi kategori A tetap UTUH; kredit kategori B tertahan sampai
        // realisasinya masuk (kalau ikut termakan, hasilnya 4.000.000).
        $this->assertEquals(5_000_000, (int) $row->total_realized);
        $this->assertEquals(-1_000_000, (int) $row->saldo_atas_transfer);
    }

    // ─────────────────────────────────────────────────────
    // Pengajuan breakdown — modal drill-down Daftar PDO
    // ─────────────────────────────────────────────────────

    public function test_pengajuan_breakdown_splits_bulanan_and_merged_tambahan(): void
    {
        $pdo = $this->makeDraftPdo();

        // Baris Bulanan asli (tanpa source_pdo_supplementary_id)
        PdoDetail::factory()->create(['pdo_header_id' => $pdo->id, 'amount' => 280_000_000]);

        $supp = PdoSupplementaryHeader::factory()->create([
            'parent_pdo_header_id' => $pdo->id,
            'company_id'           => $this->companyId,
            'plantation_unit_id'   => $this->unit->id,
            'created_by'           => $this->kerani->id,
            'pdo_number'           => 'PDOT-2026-06-XX-0001',
            'merged_at'            => now(),
        ]);

        // Baris hasil merge PDO Tambahan
        PdoDetail::factory()->create([
            'pdo_header_id'                => $pdo->id,
            'source_pdo_supplementary_id'  => $supp->id,
            'amount'                       => 20_943_365,
        ]);

        $result = $this->service->pengajuanBreakdown($pdo->id);

        $this->assertEquals(300_943_365, $result['total_amount']);
        $this->assertCount(2, $result['breakdown']);
        $this->assertEquals('bulanan', $result['breakdown'][0]['type']);
        $this->assertEquals(280_000_000, $result['breakdown'][0]['amount']);
        $this->assertEquals('tambahan', $result['breakdown'][1]['type']);
        $this->assertEquals('PDOT-2026-06-XX-0001', $result['breakdown'][1]['pdo_number']);
        $this->assertEquals(20_943_365, $result['breakdown'][1]['amount']);
    }

    public function test_pengajuan_breakdown_total_matches_grand_total_amount(): void
    {
        $pdo = $this->makeDraftPdo();
        PdoDetail::factory()->create(['pdo_header_id' => $pdo->id, 'amount' => 500_000]);
        $this->service->syncGrandTotal($pdo);

        $result = $this->service->pengajuanBreakdown($pdo->id);

        $this->assertEquals($pdo->fresh()->grand_total_amount, $result['total_amount']);
    }

    // ─────────────────────────────────────────────────────
    // HELPERS
    // ─────────────────────────────────────────────────────

    private function createRoutineItem(string $code, string $name): ExpenseItem
    {
        $category = ExpenseCategory::factory()->create(['company_id' => $this->companyId]);
        $sub      = ExpenseSubcategory::factory()->create(['category_id' => $category->id]);

        return ExpenseItem::factory()->create([
            'subcategory_id' => $sub->id,
            'code'           => $code,
            'name'           => $name,
            'is_routine'     => true,
            'is_active'      => true,
        ]);
    }

    private function createNonRoutineItem(string $code, string $name): ExpenseItem
    {
        $category = ExpenseCategory::factory()->create(['company_id' => $this->companyId]);
        $sub      = ExpenseSubcategory::factory()->create(['category_id' => $category->id]);

        return ExpenseItem::factory()->create([
            'subcategory_id' => $sub->id,
            'code'           => $code,
            'name'           => $name,
            'is_routine'     => false,
            'is_active'      => true,
        ]);
    }

    private function makeDraftPdo(): PdoHeader
    {
        return PdoHeader::factory()->create([
            'company_id'         => $this->companyId,
            'plantation_unit_id' => $this->unit->id,
            'created_by'         => $this->kerani->id,
            'status'             => PdoHeader::STATUS_DRAFT,
        ]);
    }
}
