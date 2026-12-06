<?php

namespace Tests\Feature\Integration;

use App\Models\Company;
use App\Models\ExpenseCategory;
use App\Models\ExpenseItem;
use App\Models\ExpenseSubcategory;
use App\Models\PdoDetail;
use App\Models\PdoHeader;
use App\Models\PdoSupplementaryDetail;
use App\Models\PdoSupplementaryHeader;
use App\Models\PlantationUnit;
use App\Models\User;
use App\Services\Integration\BudgetUsageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * PDO-API-05 — definisi angka serapan.
 *
 * Yang diuji di sini adalah hal-hal yang mudah salah dan mahal bila salah:
 * status mana yang dihitung, dan apa yang tidak boleh dihitung dua kali.
 */
class BudgetUsageTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;
    private PlantationUnit $unit;
    private ExpenseSubcategory $subkategori;
    private ExpenseItem $item;
    private User $kerani;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::factory()->create();
        $this->unit    = PlantationUnit::factory()->create(['company_id' => $this->company->id, 'code' => 'KP']);

        $kategori = ExpenseCategory::factory()->create(['company_id' => $this->company->id, 'code' => 'BUL']);
        $this->subkategori = ExpenseSubcategory::factory()->create(['category_id' => $kategori->id]);
        $this->item = ExpenseItem::factory()->create(['subcategory_id' => $this->subkategori->id]);

        $this->kerani = User::factory()->create(['company_id' => $this->company->id]);
    }

    private function pdo(string $status, int $month = 3): PdoHeader
    {
        return PdoHeader::factory()->create([
            'company_id'         => $this->company->id,
            'plantation_unit_id' => $this->unit->id,
            'created_by'         => $this->kerani->id,
            'period_month'       => $month,
            'period_year'        => 2027,
            'status'             => $status,
        ]);
    }

    private function baris(PdoHeader $pdo, int $amount, ?ExpenseItem $item = null): PdoDetail
    {
        return PdoDetail::factory()->create([
            'pdo_header_id'   => $pdo->id,
            'expense_item_id' => ($item ?? $this->item)->id,
            'amount'          => $amount,
        ]);
    }

    private function serapan(): array
    {
        return app(BudgetUsageService::class)->rows(
            companyId: $this->company->id,
            year: 2027,
            unitIds: [$this->unit->id],
            monthFrom: 1,
            monthTo: 12,
        );
    }

    public function test_draf_tidak_dihitung_sebagai_diajukan(): void
    {
        $this->baris($this->pdo(PdoHeader::STATUS_DRAFT), 5_000_000);

        $this->assertSame([], $this->serapan());
    }

    public function test_status_dalam_rantai_approval_dihitung_sebagai_diajukan(): void
    {
        $this->baris($this->pdo(PdoHeader::STATUS_SUBMITTED), 1_000_000);
        $this->baris($this->pdo(PdoHeader::STATUS_IN_REVIEW_DIREKTUR, 4), 2_000_000);

        $total = array_sum(array_column($this->serapan(), 'diajukan'));

        $this->assertSame(3_000_000, $total);
    }

    /** `final` adalah bagian dari `diajukan`, bukan angka terpisah. */
    public function test_final_adalah_bagian_dari_diajukan(): void
    {
        $this->baris($this->pdo(PdoHeader::STATUS_SUBMITTED), 1_000_000);
        $this->baris($this->pdo(PdoHeader::STATUS_FINAL, 4), 2_000_000);

        $baris = $this->serapan();

        $this->assertSame(3_000_000, array_sum(array_column($baris, 'diajukan')));
        $this->assertSame(2_000_000, array_sum(array_column($baris, 'final')));
    }

    /**
     * PDO Tambahan yang sudah `final_merged` barisnya sudah pindah ke pdo_details,
     * jadi menghitungnya lagi berarti dobel.
     */
    public function test_pdo_tambahan_final_merged_tidak_dihitung_dua_kali(): void
    {
        $induk = $this->pdo(PdoHeader::STATUS_FINAL);

        $tambahan = PdoSupplementaryHeader::factory()->create([
            'parent_pdo_header_id' => $induk->id,
            'company_id'           => $this->company->id,
            'plantation_unit_id'   => $this->unit->id,
            'created_by'           => $this->kerani->id,
            'period_month'         => $induk->period_month,
            'period_year'          => 2027,
            'status'               => PdoSupplementaryHeader::STATUS_FINAL_MERGED,
        ]);

        PdoSupplementaryDetail::factory()->create([
            'pdo_supplementary_header_id' => $tambahan->id,
            'expense_item_id'             => $this->item->id,
            'amount'                      => 2_000_000,
        ]);

        // Baris hasil penggabungan, sebagaimana dibuat alur merge.
        PdoDetail::factory()->create([
            'pdo_header_id'               => $induk->id,
            'expense_item_id'             => $this->item->id,
            'amount'                      => 2_000_000,
            'source_pdo_supplementary_id' => $tambahan->id,
        ]);

        $this->assertSame(2_000_000, array_sum(array_column($this->serapan(), 'diajukan')));
    }

    public function test_pdo_tambahan_yang_belum_digabung_ikut_dihitung(): void
    {
        $induk = $this->pdo(PdoHeader::STATUS_FINAL);

        $tambahan = PdoSupplementaryHeader::factory()->create([
            'parent_pdo_header_id' => $induk->id,
            'company_id'           => $this->company->id,
            'plantation_unit_id'   => $this->unit->id,
            'created_by'           => $this->kerani->id,
            'period_month'         => $induk->period_month,
            'period_year'          => 2027,
            'status'               => PdoSupplementaryHeader::STATUS_SUBMITTED,
        ]);

        PdoSupplementaryDetail::factory()->create([
            'pdo_supplementary_header_id' => $tambahan->id,
            'expense_item_id'             => $this->item->id,
            'amount'                      => 2_000_000,
        ]);

        $this->assertSame(2_000_000, array_sum(array_column($this->serapan(), 'diajukan')));
    }

    /** PDO-API-05: potongan panjar dan pengembalian dana tidak membebani pagu. */
    public function test_potongan_panjar_dan_pengembalian_dana_dikecualikan(): void
    {
        $pdo = $this->pdo(PdoHeader::STATUS_SUBMITTED);

        $potongan = ExpenseItem::factory()->create([
            'subcategory_id' => $this->subkategori->id,
            'is_deduction'   => true,
        ]);
        $pengembalian = ExpenseItem::factory()->create([
            'subcategory_id'  => $this->subkategori->id,
            'is_fund_return'  => true,
        ]);

        $this->baris($pdo, 1_000_000);
        $this->baris($pdo, 400_000, $potongan);
        $this->baris($pdo, 300_000, $pengembalian);

        $this->assertSame(1_000_000, array_sum(array_column($this->serapan(), 'diajukan')));
    }

    /** PDO-PGU-09 / IS-09: kategori PHD tidak dianggarkan di RKAP. */
    public function test_kategori_yang_dikecualikan_tidak_dihitung(): void
    {
        $phd = ExpenseCategory::factory()->create(['company_id' => $this->company->id, 'code' => 'PHD']);
        $subPhd = ExpenseSubcategory::factory()->create(['category_id' => $phd->id]);
        $itemPhd = ExpenseItem::factory()->create(['subcategory_id' => $subPhd->id]);

        $pdo = $this->pdo(PdoHeader::STATUS_SUBMITTED);
        $this->baris($pdo, 1_000_000);
        $this->baris($pdo, 9_000_000, $itemPhd);

        $this->assertSame(1_000_000, array_sum(array_column($this->serapan(), 'diajukan')));
    }

    /** Kombinasi tanpa angka sama sekali tidak dicantumkan. */
    public function test_baris_kosong_tidak_dicantumkan(): void
    {
        $this->baris($this->pdo(PdoHeader::STATUS_SUBMITTED), 0);

        $this->assertSame([], $this->serapan());
    }
}
