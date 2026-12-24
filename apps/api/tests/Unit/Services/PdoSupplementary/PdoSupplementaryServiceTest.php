<?php

namespace Tests\Unit\Services\PdoSupplementary;

use App\Models\Company;
use App\Models\ExpenseCategory;
use App\Models\ExpenseItem;
use App\Models\ExpenseSubcategory;
use App\Models\PdoDetail;
use App\Models\PdoHeader;
use App\Models\PdoSupplementaryApprovalLog;
use App\Models\PdoSupplementaryDetail;
use App\Models\PdoSupplementaryHeader;
use App\Models\PlantationUnit;
use App\Models\Role;
use App\Models\UnitOpeningBalance;
use App\Models\User;
use App\Services\PdoSupplementary\PdoSupplementaryApprovalService;
use App\Services\PdoSupplementary\PdoSupplementaryMergeService;
use App\Services\PdoSupplementary\PdoSupplementaryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class PdoSupplementaryServiceTest extends TestCase
{
    use RefreshDatabase;

    private PdoSupplementaryService $service;
    private PdoSupplementaryApprovalService $approvalService;
    private PdoSupplementaryMergeService $mergeService;

    private string $companyId;
    private PlantationUnit $unit;
    private User $kerani;
    private User $asisten;
    private User $manajerKebun;
    private User $manajerKeuangan;
    private User $direktur;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service         = new PdoSupplementaryService();
        $this->approvalService = new PdoSupplementaryApprovalService();
        $this->mergeService    = new PdoSupplementaryMergeService();

        $this->companyId = Company::factory()->create()->id;
        $this->unit      = PlantationUnit::factory()->create(['company_id' => $this->companyId]);

        $roles = Role::factory()->createMany([
            ['code' => Role::KERANI],
            ['code' => Role::ASISTEN_KEBUN],
            ['code' => Role::MANAJER_KEBUN],
            ['code' => Role::MANAJER_KEUANGAN],
            ['code' => Role::DIREKTUR_KEUANGAN],
        ])->keyBy('code');

        $make = fn ($code) => User::factory()->create([
            'company_id'         => $this->companyId,
            'role_id'            => $roles[$code]->id,
            'plantation_unit_id' => in_array($code, [Role::KERANI, Role::ASISTEN_KEBUN]) ? $this->unit->id : null,
        ]);

        $this->kerani          = $make(Role::KERANI);
        $this->asisten         = $make(Role::ASISTEN_KEBUN);
        $this->manajerKebun    = $make(Role::MANAJER_KEBUN);
        $this->manajerKeuangan = $make(Role::MANAJER_KEUANGAN);
        $this->direktur        = $make(Role::DIREKTUR_KEUANGAN);
    }

    // ─────────────────────────────────────────────────────
    // BR-SUPPL-001: Parent PDO harus final
    // ─────────────────────────────────────────────────────

    public function test_cannot_create_supplementary_if_parent_not_final(): void
    {
        $parentPdo = $this->makeParentPdo(PdoHeader::STATUS_SUBMITTED);

        $this->expectException(\Illuminate\Http\Exceptions\HttpResponseException::class);

        $this->service->create(['parent_pdo_header_id' => $parentPdo->id], $this->kerani);
    }

    public function test_numbering_ignores_longer_unit_codes_with_same_prefix(): void
    {
        $this->unit->update(['code' => 'SS']);
        $other = PlantationUnit::factory()->create(['company_id' => $this->companyId, 'code' => 'SS-RPL']);
        $parent = $this->makeParentPdo(PdoHeader::STATUS_FINAL);
        $prefix = sprintf('PDOT-%04d-%02d-SS-', $parent->period_year, $parent->period_month);

        foreach (['003' => $this->unit, 'RPL-002' => $other] as $suffix => $unit) {
            PdoSupplementaryHeader::create([
                'parent_pdo_header_id' => $parent->id,
                'company_id' => $this->companyId,
                'plantation_unit_id' => $unit->id,
                'created_by' => $this->kerani->id,
                'pdo_number' => $prefix . $suffix,
                'period_year' => $parent->period_year,
                'period_month' => $parent->period_month,
                'status' => PdoSupplementaryHeader::STATUS_FINAL_MERGED,
                'funding_option' => PdoSupplementaryHeader::FUNDING_HO_TRANSFER,
            ]);
        }

        $supp = $this->service->create(['parent_pdo_header_id' => $parent->id], $this->kerani);
        $this->assertSame($prefix . '004', $supp->pdo_number);
    }

    public function test_can_create_supplementary_when_parent_is_final(): void
    {
        $parentPdo = $this->makeParentPdo(PdoHeader::STATUS_FINAL);

        $supp = $this->service->create(['parent_pdo_header_id' => $parentPdo->id], $this->kerani);

        $this->assertEquals(PdoSupplementaryHeader::STATUS_DRAFT, $supp->status);
        $this->assertEquals($parentPdo->id, $supp->parent_pdo_header_id);
        $this->assertStringStartsWith('PDOT-', $supp->pdo_number);
    }

    // ─────────────────────────────────────────────────────
    // BR-SUPPL-002: Satu PDO Tambahan aktif per unit per parent PDO
    // ─────────────────────────────────────────────────────

    public function test_cannot_create_second_active_supplementary_for_same_parent(): void
    {
        $parentPdo = $this->makeParentPdo(PdoHeader::STATUS_FINAL);
        $this->service->create(['parent_pdo_header_id' => $parentPdo->id], $this->kerani);

        $this->expectException(\Illuminate\Http\Exceptions\HttpResponseException::class);

        $this->service->create(['parent_pdo_header_id' => $parentPdo->id], $this->kerani);
    }

    public function test_can_create_new_supplementary_after_previous_is_rejected(): void
    {
        $parentPdo = $this->makeParentPdo(PdoHeader::STATUS_FINAL);
        $supp      = $this->service->create(['parent_pdo_header_id' => $parentPdo->id], $this->kerani);

        // Reject supplementary pertama
        $supp->update(['status' => PdoSupplementaryHeader::STATUS_REJECTED]);

        // Sekarang bisa buat yang baru
        $supp2 = $this->service->create(['parent_pdo_header_id' => $parentPdo->id], $this->kerani);
        $this->assertEquals(PdoSupplementaryHeader::STATUS_DRAFT, $supp2->status);
    }

    // ─────────────────────────────────────────────────────
    // Submit
    // ─────────────────────────────────────────────────────

    public function test_cannot_submit_empty_supplementary(): void
    {
        $parentPdo = $this->makeParentPdo(PdoHeader::STATUS_FINAL);
        $supp      = $this->service->create(['parent_pdo_header_id' => $parentPdo->id], $this->kerani);

        $this->expectException(\Illuminate\Http\Exceptions\HttpResponseException::class);

        $this->approvalService->submit($supp, '2026-06-15', $this->kerani);
    }

    public function test_submit_moves_status_to_submitted(): void
    {
        $supp = $this->makeSupplementaryWithDetail();

        $updated = $this->approvalService->submit($supp, '2026-06-15', $this->kerani);

        $this->assertEquals(PdoSupplementaryHeader::STATUS_SUBMITTED, $updated->status);
    }

    public function test_rejected_supplementary_can_be_resubmitted(): void
    {
        $supp = $this->makeSupplementaryWithDetail(PdoSupplementaryHeader::STATUS_REJECTED);

        $updated = $this->approvalService->submit($supp, '2026-06-16', $this->kerani);

        $this->assertEquals(PdoSupplementaryHeader::STATUS_SUBMITTED, $updated->status);

        // Harus tercatat sebagai resubmit di log
        $this->assertDatabaseHas('pdo_supplementary_approval_logs', [
            'pdo_supplementary_header_id' => $supp->id,
            'action'                      => PdoSupplementaryApprovalLog::ACTION_RESUBMIT,
        ]);
    }

    // ─────────────────────────────────────────────────────
    // funding_option = kas_kebun: butuh 1 approval Manajer Keuangan sebelum final_merged
    // ─────────────────────────────────────────────────────

    private function makeKasKebunSupplementary(?PdoHeader $parentPdo = null, int $amount = 500000): PdoSupplementaryHeader
    {
        $parentPdo ??= $this->makeParentPdo(PdoHeader::STATUS_FINAL);

        $supp = $this->service->create([
            'parent_pdo_header_id' => $parentPdo->id,
            'funding_option'       => PdoSupplementaryHeader::FUNDING_KAS_KEBUN,
        ], $this->kerani);

        $category = ExpenseCategory::factory()->create(['company_id' => $this->companyId]);
        $sub      = ExpenseSubcategory::factory()->create(['category_id' => $category->id]);
        $item     = ExpenseItem::factory()->create(['subcategory_id' => $sub->id, 'is_active' => true]);

        PdoSupplementaryDetail::factory()->create([
            'pdo_supplementary_header_id' => $supp->id,
            'expense_item_id'             => $item->id,
            'amount'                      => $amount,
        ]);

        return $supp;
    }

    public function test_submit_kas_kebun_with_sufficient_balance_goes_to_pending_keuangan_approval(): void
    {
        UnitOpeningBalance::create(['plantation_unit_id' => $this->unit->id, 'amount' => 1000000, 'as_of_date' => '2026-06-01']);

        $parentPdo = $this->makeParentPdo(PdoHeader::STATUS_FINAL);
        $supp      = $this->makeKasKebunSupplementary($parentPdo, 500000);

        $updated = $this->approvalService->submit($supp, '2026-08-05', $this->kerani);

        // Belum merge — menunggu 1 approval Manajer Keuangan.
        $this->assertEquals(PdoSupplementaryHeader::STATUS_PENDING_KEUANGAN_KAS_KEBUN, $updated->status);
        $this->assertNull($updated->merged_at);
        $this->assertDatabaseMissing('pdo_details', ['source_pdo_supplementary_id' => $supp->id]);

        // Tidak melalui tahap approval Asisten/Manajer/Direktur sama sekali — jalurnya
        // beda dari ho_transfer, cuma 1 approver (Manajer Keuangan).
        $this->assertDatabaseMissing('pdo_supplementary_approval_logs', [
            'pdo_supplementary_header_id' => $supp->id,
            'approval_stage'              => PdoSupplementaryHeader::STATUS_REVIEWED_ASISTEN,
        ]);
        $this->assertDatabaseMissing('pdo_supplementary_approval_logs', [
            'pdo_supplementary_header_id' => $supp->id,
            'approval_stage'              => PdoSupplementaryHeader::STATUS_IN_REVIEW_MANAGER,
        ]);
        $this->assertDatabaseMissing('pdo_supplementary_approval_logs', [
            'pdo_supplementary_header_id' => $supp->id,
            'approval_stage'              => PdoSupplementaryHeader::STATUS_IN_REVIEW_DIREKTUR,
        ]);

        // Manajer Keuangan approve → baru sekarang merge terjadi.
        $approved = $this->approvalService->approve($updated, 'Disetujui', $this->manajerKeuangan);

        $this->assertEquals(PdoSupplementaryHeader::STATUS_FINAL_MERGED, $approved->status);
        $this->assertNotNull($approved->merged_at);

        $this->assertDatabaseHas('pdo_details', [
            'pdo_header_id'                => $parentPdo->id,
            'source_pdo_supplementary_id'  => $supp->id,
            'funding_option'               => 'kas_kebun',
        ]);

        // TransferEntry committed ke rek_kebun tetap dibuat sebagai PENANDA kantong,
        // supaya item ini muncul di dropdown realisasi KERANI
        // (availableItemsForActor() mensyaratkan ada transfer ke kantong actor).
        //
        // NOMINALNYA 0: dana kas_kebun diambil dari saldo kas yang sudah ada, tidak
        // ada uang yang benar-benar ditransfer. Mengisi sebesar pengajuan (perilaku
        // lama) menggelembungkan KPI Transfer di Rekap dan kolom "Sudah Ditransfer"
        // di halaman Detail Transfer. Kecukupan dananya divalidasi di depan saat
        // PDOT disubmit, dan item ini dikecualikan dari plafon BR-REAL-002 sehingga
        // nominal 0 di sini tidak memblokir realisasinya.
        $detail = PdoDetail::where('source_pdo_supplementary_id', $supp->id)->firstOrFail();
        $this->assertDatabaseHas('transfer_entries', [
            'pdo_detail_id'        => $detail->id,
            'status'               => 'committed',
            'transfer_destination' => 'rek_kebun',
            'is_auto_generated'    => true,
            'amount'               => 0,
        ]);
    }

    public function test_kas_kebun_pending_keuangan_cannot_be_approved_by_other_roles(): void
    {
        UnitOpeningBalance::create(['plantation_unit_id' => $this->unit->id, 'amount' => 1000000, 'as_of_date' => '2026-06-01']);

        $supp    = $this->makeKasKebunSupplementary(amount: 500000);
        $updated = $this->approvalService->submit($supp, '2026-08-05', $this->kerani);

        foreach ([$this->asisten, $this->manajerKebun, $this->direktur] as $wrongActor) {
            try {
                $this->approvalService->approve($updated, null, $wrongActor);
                $this->fail('Expected HttpResponseException was not thrown for actor ' . $wrongActor->id);
            } catch (\Illuminate\Http\Exceptions\HttpResponseException $e) {
                $this->assertEquals(403, $e->getResponse()->getStatusCode());
            }
        }

        // Masih menunggu, belum ter-merge oleh siapapun yang salah role.
        $this->assertEquals(PdoSupplementaryHeader::STATUS_PENDING_KEUANGAN_KAS_KEBUN, $updated->fresh()->status);
        $this->assertNull($updated->fresh()->merged_at);
    }

    public function test_reject_kas_kebun_pending_keuangan_returns_to_draft_and_resubmittable(): void
    {
        UnitOpeningBalance::create(['plantation_unit_id' => $this->unit->id, 'amount' => 1000000, 'as_of_date' => '2026-06-01']);

        $supp    = $this->makeKasKebunSupplementary(amount: 500000);
        $updated = $this->approvalService->submit($supp, '2026-08-05', $this->kerani);

        $rejected = $this->approvalService->reject($updated, 'Belum perlu bulan ini', $this->manajerKeuangan);

        $this->assertEquals(PdoSupplementaryHeader::STATUS_DRAFT, $rejected->status);
        $this->assertNull($rejected->merged_at);
        $this->assertDatabaseMissing('pdo_details', ['source_pdo_supplementary_id' => $supp->id]);

        // Bisa disubmit ulang, kembali ke status menunggu approval yang sama.
        $resubmitted = $this->approvalService->submit($rejected, '2026-08-06', $this->kerani);
        $this->assertEquals(PdoSupplementaryHeader::STATUS_PENDING_KEUANGAN_KAS_KEBUN, $resubmitted->status);
    }

    public function test_submit_kas_kebun_rejected_when_balance_insufficient(): void
    {
        UnitOpeningBalance::create(['plantation_unit_id' => $this->unit->id, 'amount' => 100000, 'as_of_date' => '2026-06-01']);

        $supp = $this->makeKasKebunSupplementary(amount: 500000);

        try {
            $this->approvalService->submit($supp, '2026-08-05', $this->kerani);
            $this->fail('Expected HttpResponseException was not thrown.');
        } catch (\Illuminate\Http\Exceptions\HttpResponseException $e) {
            $this->assertEquals(422, $e->getResponse()->getStatusCode());
        }

        // Status tidak berubah — tetap draft, tidak ada merge.
        $this->assertEquals(PdoSupplementaryHeader::STATUS_DRAFT, $supp->fresh()->status);
        $this->assertNull($supp->fresh()->merged_at);
    }

    // ─────────────────────────────────────────────────────
    // Approval chain
    // ─────────────────────────────────────────────────────

    public function test_full_approval_chain_leads_to_final_merged(): void
    {
        $supp = $this->makeSupplementaryWithDetail(PdoSupplementaryHeader::STATUS_SUBMITTED);

        $supp = $this->approvalService->approve($supp, null, $this->asisten);
        $this->assertEquals(PdoSupplementaryHeader::STATUS_REVIEWED_ASISTEN, $supp->status);

        $supp = $this->approvalService->approve($supp, null, $this->manajerKebun);
        $this->assertEquals(PdoSupplementaryHeader::STATUS_IN_REVIEW_MANAGER, $supp->status);

        $supp = $this->approvalService->approve($supp, null, $this->manajerKeuangan);
        $this->assertEquals(PdoSupplementaryHeader::STATUS_IN_REVIEW_DIREKTUR, $supp->status);

        $supp = $this->approvalService->approve($supp, 'Disetujui', $this->direktur);
        $this->assertEquals(PdoSupplementaryHeader::STATUS_FINAL_MERGED, $supp->status);
    }

    public function test_direktur_approval_auto_merge_resyncs_parent_grand_total_amount(): void
    {
        $parentPdo = $this->makeParentPdo(PdoHeader::STATUS_FINAL);
        $supp      = $this->makeSupplementaryWithDetail(PdoSupplementaryHeader::STATUS_SUBMITTED, $parentPdo);

        $supp = $this->approvalService->approve($supp, null, $this->asisten);
        $supp = $this->approvalService->approve($supp, null, $this->manajerKebun);
        $supp = $this->approvalService->approve($supp, null, $this->manajerKeuangan);
        $this->approvalService->approve($supp, 'Disetujui', $this->direktur);

        // Direktur approve men-trigger auto-merge (mergeIntoParent) — grand_total_amount
        // parent harus ikut ter-update, bukan hanya via endpoint merge manual.
        $this->assertEquals(500000, $parentPdo->fresh()->grand_total_amount);
    }

    public function test_reject_returns_status_to_draft(): void
    {
        $supp    = $this->makeSupplementaryWithDetail(PdoSupplementaryHeader::STATUS_SUBMITTED);
        $updated = $this->approvalService->reject($supp, 'Anggaran tidak wajar', $this->asisten);

        // Sama seperti PDO Bulanan: reject kembali ke draft (bukan status rejected terpisah)
        // agar KERANI bisa langsung edit dan resubmit.
        $this->assertEquals(PdoSupplementaryHeader::STATUS_DRAFT, $updated->status);
    }

    // ─────────────────────────────────────────────────────
    // BR-MERGE
    // ─────────────────────────────────────────────────────

    public function test_merge_copies_details_to_parent_pdo(): void
    {
        $parentPdo = $this->makeParentPdo(PdoHeader::STATUS_FINAL);
        $supp      = $this->makeSupplementaryWithDetail(PdoSupplementaryHeader::STATUS_FINAL_MERGED, $parentPdo);

        $this->mergeService->merge($supp, $this->manajerKeuangan);

        // pdo_details parent harus bertambah satu baris dengan source_pdo_supplementary_id
        $this->assertDatabaseHas('pdo_details', [
            'pdo_header_id'              => $parentPdo->id,
            'source_pdo_supplementary_id'=> $supp->id,
        ]);

        // merged_at harus ter-set
        $this->assertNotNull($supp->fresh()->merged_at);
    }

    public function test_merge_resyncs_parent_grand_total_amount(): void
    {
        $parentPdo = $this->makeParentPdo(PdoHeader::STATUS_FINAL);
        $supp      = $this->makeSupplementaryWithDetail(PdoSupplementaryHeader::STATUS_FINAL_MERGED, $parentPdo);

        $this->mergeService->merge($supp, $this->manajerKeuangan);

        // grand_total_amount tersimpan di parent harus ikut bertambah 500.000 (amount detail
        // supplementary) setelah merge — bukan tetap 0/stale seperti sebelum fix.
        $this->assertEquals(500000, $parentPdo->fresh()->grand_total_amount);
    }

    public function test_cannot_merge_if_not_final_merged(): void
    {
        $parentPdo = $this->makeParentPdo(PdoHeader::STATUS_FINAL);
        $supp      = $this->makeSupplementaryWithDetail(PdoSupplementaryHeader::STATUS_IN_REVIEW_DIREKTUR, $parentPdo);

        $this->expectException(\Illuminate\Http\Exceptions\HttpResponseException::class);

        $this->mergeService->merge($supp, $this->manajerKeuangan);
    }

    public function test_cannot_merge_twice(): void
    {
        $parentPdo = $this->makeParentPdo(PdoHeader::STATUS_FINAL);
        $supp      = $this->makeSupplementaryWithDetail(PdoSupplementaryHeader::STATUS_FINAL_MERGED, $parentPdo);

        $this->mergeService->merge($supp, $this->manajerKeuangan);

        $this->expectException(\Illuminate\Http\Exceptions\HttpResponseException::class);

        $this->mergeService->merge($supp->fresh(), $this->manajerKeuangan);
    }

    public function test_only_manajer_keuangan_can_merge(): void
    {
        $parentPdo = $this->makeParentPdo(PdoHeader::STATUS_FINAL);
        $supp      = $this->makeSupplementaryWithDetail(PdoSupplementaryHeader::STATUS_FINAL_MERGED, $parentPdo);

        $this->expectException(\Illuminate\Http\Exceptions\HttpResponseException::class);

        $this->mergeService->merge($supp, $this->kerani);
    }

    // ─────────────────────────────────────────────────────
    // HELPERS
    // ─────────────────────────────────────────────────────

    private function makeParentPdo(string $status): PdoHeader
    {
        return PdoHeader::factory()->create([
            'company_id'         => $this->companyId,
            'plantation_unit_id' => $this->unit->id,
            'created_by'         => $this->kerani->id,
            'status'             => $status,
        ]);
    }

    private function makeSupplementaryWithDetail(
        string $status = PdoSupplementaryHeader::STATUS_DRAFT,
        ?PdoHeader $parentPdo = null
    ): PdoSupplementaryHeader {
        $parentPdo ??= $this->makeParentPdo(PdoHeader::STATUS_FINAL);

        $supp = PdoSupplementaryHeader::factory()->create([
            'parent_pdo_header_id' => $parentPdo->id,
            'company_id'           => $this->companyId,
            'plantation_unit_id'   => $this->unit->id,
            'created_by'           => $this->kerani->id,
            'status'               => $status,
            'period_month'         => $parentPdo->period_month,
            'period_year'          => $parentPdo->period_year,
        ]);

        $category = ExpenseCategory::factory()->create(['company_id' => $this->companyId]);
        $sub      = ExpenseSubcategory::factory()->create(['category_id' => $category->id]);
        $item     = ExpenseItem::factory()->create(['subcategory_id' => $sub->id, 'is_active' => true]);

        \App\Models\PdoSupplementaryDetail::factory()->create([
            'pdo_supplementary_header_id' => $supp->id,
            'expense_item_id'             => $item->id,
            'amount'                      => 500000,
        ]);

        return $supp;
    }
}
