<?php

namespace Tests\Feature\PDO;

use App\Models\Company;
use App\Models\ExpenseCategory;
use App\Models\ExpenseItem;
use App\Models\ExpenseSubcategory;
use App\Models\PdoBudgetCheck;
use App\Models\PdoDetail;
use App\Models\PdoHeader;
use App\Models\PlantationUnit;
use App\Models\Role;
use App\Models\SystemSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * PDO-PGU-03..07 — pengecekan pagu RKAP saat submit PDO.
 *
 * Uji penerimaan SRS §8 butir 5: Rp 10 jt s.d. bulan dan Rp 50 jt setahun —
 * Rp 9 jt aman; Rp 12 jt tanpa justifikasi ERR-PGU-02, dengan justifikasi lolos;
 * total tahun lewat Rp 50 jt ERR-PGU-01; sub-kategori tanpa pagu ditolak; RKAP
 * mati tetap bisa diajukan dengan penanda `tidak_tersedia`.
 */
class RkapBudgetCheckTest extends TestCase
{
    use RefreshDatabase;

    private const MCP_URL = 'https://rkap.test/mcp';

    private Company $company;
    private PlantationUnit $unit;
    private ExpenseSubcategory $subkategori;
    private ExpenseItem $item;
    private User $kerani;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.rkap_mcp.url' => self::MCP_URL, 'services.rkap_mcp.token' => 'token-uji']);

        $this->company = Company::factory()->create();
        $this->unit    = PlantationUnit::factory()->create(['company_id' => $this->company->id, 'code' => 'KP']);

        $kategori = ExpenseCategory::factory()->create(['company_id' => $this->company->id, 'code' => 'BUL']);
        $this->subkategori = ExpenseSubcategory::factory()->create(['category_id' => $kategori->id]);
        $this->item = ExpenseItem::factory()->create(['subcategory_id' => $this->subkategori->id]);

        $peran = Role::factory()->create(['code' => Role::KERANI]);
        $this->kerani = User::factory()->create([
            'role_id'            => $peran->id,
            'plantation_unit_id' => $this->unit->id,
            'company_id'         => $this->company->id,
        ]);

        $this->setel('rkap_budget_check_enabled', '1');
        $this->setel('rkap_budget_check_start_period', '2027-01');
        $this->setel('rkap_budget_check_excluded_categories', '["PHD"]');
        $this->setel('rkap_budget_check_only_unit_codes', '[]');
    }

    private function setel(string $key, string $value): void
    {
        SystemSetting::create(['company_id' => $this->company->id, 'key' => $key, 'value' => $value]);
    }

    /** Jawaban tool `get_pagu` sesuai SRS RKAP RKT-01. */
    private function palsukanPagu(int $paguSdBulan, int $paguSetahun): void
    {
        Http::fake([self::MCP_URL => Http::response([
            'jsonrpc' => '2.0',
            'id'      => 1,
            'result'  => ['content' => [[
                'type' => 'text',
                'text' => json_encode([
                    'versi' => ['id' => 'v-1', 'kode' => 'RKAP-2027-R0'],
                    'unit'  => 'KP',
                    'tahun' => 2027,
                    'baris' => [[
                        'subcategory_id'   => $this->subkategori->id,
                        'subcategory_name' => $this->subkategori->name,
                        'pagu_sd_bulan'    => $paguSdBulan,
                        'pagu_setahun'     => $paguSetahun,
                    ]],
                ]),
            ]]],
        ])]);
    }

    private function pdoDraf(int $amount): PdoHeader
    {
        $pdo = PdoHeader::factory()->create([
            'company_id'         => $this->company->id,
            'plantation_unit_id' => $this->unit->id,
            'created_by'         => $this->kerani->id,
            'period_month'       => 3,
            'period_year'        => 2027,
            'status'             => PdoHeader::STATUS_DRAFT,
        ]);

        PdoDetail::factory()->create([
            'pdo_header_id'   => $pdo->id,
            'expense_item_id' => $this->item->id,
            'amount'          => $amount,
            'description'     => 'Uji pagu',
        ]);

        return $pdo;
    }

    private function ajukan(PdoHeader $pdo, array $justifikasi = [])
    {
        Sanctum::actingAs($this->kerani);

        return $this->postJson("/api/v1/pdo/{$pdo->id}/submit", [
            'submission_date'       => '2027-03-05',
            'budget_justifications' => $justifikasi,
        ]);
    }

    public function test_pengajuan_di_bawah_pagu_bulan_lolos_dan_tercatat_aman(): void
    {
        $this->palsukanPagu(10_000_000, 50_000_000);
        $pdo = $this->pdoDraf(9_000_000);

        $this->ajukan($pdo)->assertOk();

        $this->assertDatabaseHas('pdo_budget_checks', [
            'document_id' => $pdo->id,
            'status'      => PdoBudgetCheck::STATUS_AMAN,
            'is_current'  => true,
        ]);
        $this->assertSame(PdoHeader::STATUS_SUBMITTED, $pdo->fresh()->status);
    }

    public function test_melampaui_pagu_bulan_tanpa_justifikasi_ditolak(): void
    {
        $this->palsukanPagu(10_000_000, 50_000_000);
        $pdo = $this->pdoDraf(12_000_000);

        $this->ajukan($pdo)
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'ERR-PGU-02');

        // Transaksi harus utuh: tidak ada perubahan status, tidak ada snapshot.
        $this->assertSame(PdoHeader::STATUS_DRAFT, $pdo->fresh()->status);
        $this->assertDatabaseCount('pdo_budget_checks', 0);
    }

    public function test_melampaui_pagu_bulan_dengan_justifikasi_lolos(): void
    {
        $this->palsukanPagu(10_000_000, 50_000_000);
        $pdo = $this->pdoDraf(12_000_000);

        $this->ajukan($pdo, [$this->subkategori->id => 'Perbaikan jalan mendesak setelah banjir.'])
            ->assertOk();

        $this->assertDatabaseHas('pdo_budget_checks', [
            'document_id' => $pdo->id,
            'status'      => PdoBudgetCheck::STATUS_MELAMPAUI_BULAN,
        ]);
        $this->assertSame(
            'Perbaikan jalan mendesak setelah banjir.',
            PdoBudgetCheck::where('document_id', $pdo->id)->value('justification'),
        );
    }

    public function test_justifikasi_terlalu_pendek_sama_dengan_tidak_ada(): void
    {
        $this->palsukanPagu(10_000_000, 50_000_000);
        $pdo = $this->pdoDraf(12_000_000);

        $this->ajukan($pdo, [$this->subkategori->id => 'banjir'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'ERR-PGU-02');
    }

    public function test_melampaui_pagu_setahun_tidak_dapat_diajukan(): void
    {
        $this->palsukanPagu(10_000_000, 50_000_000);
        $pdo = $this->pdoDraf(51_000_000);

        $this->ajukan($pdo, [$this->subkategori->id => 'Alasan apa pun tidak membuka blokir ini.'])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'ERR-PGU-01');

        $this->assertSame(PdoHeader::STATUS_DRAFT, $pdo->fresh()->status);
    }

    /** FR-PDO-05: sub-kategori tanpa pagu diperlakukan sebagai pagu 0. */
    public function test_sub_kategori_tanpa_pagu_ditolak(): void
    {
        Http::fake([self::MCP_URL => Http::response([
            'jsonrpc' => '2.0',
            'id'      => 1,
            'result'  => ['content' => [[
                'type' => 'text',
                'text' => json_encode(['versi' => ['id' => 'v-1', 'kode' => 'RKAP-2027-R0'], 'baris' => []]),
            ]]],
        ])]);

        $pdo = $this->pdoDraf(1_000_000);

        $this->ajukan($pdo)->assertStatus(422)->assertJsonPath('error.code', 'ERR-PGU-01');
    }

    /** NFR-06: RKAP mati tidak boleh memblokir pengajuan. */
    public function test_rkap_tidak_tersedia_tetap_dapat_diajukan_dengan_penanda(): void
    {
        Http::fake([self::MCP_URL => Http::response('', 500)]);

        $pdo = $this->pdoDraf(9_000_000);

        $this->ajukan($pdo)->assertOk();

        $this->assertDatabaseHas('pdo_budget_checks', [
            'document_id'     => $pdo->id,
            'status'          => PdoBudgetCheck::STATUS_TIDAK_TERSEDIA,
            'rkap_version_id' => null,
        ]);
    }

    /** PDO-PGU-10: periode sebelum periode mulai tidak diperiksa sama sekali. */
    public function test_periode_sebelum_periode_mulai_tidak_diperiksa(): void
    {
        Http::fake();

        $pdo = $this->pdoDraf(99_000_000);
        $pdo->update(['period_year' => 2026, 'period_month' => 12]);

        $this->ajukan($pdo)->assertOk();

        $this->assertDatabaseCount('pdo_budget_checks', 0);
        Http::assertNothingSent();
    }

    /** Pengecekan mati berarti perilaku PDO persis seperti sebelum rilis ini. */
    public function test_pengecekan_yang_dimatikan_tidak_memanggil_rkap(): void
    {
        Http::fake();
        SystemSetting::where('company_id', $this->company->id)
            ->where('key', 'rkap_budget_check_enabled')
            ->update(['value' => '0']);

        $this->ajukan($this->pdoDraf(99_000_000))->assertOk();

        $this->assertDatabaseCount('pdo_budget_checks', 0);
        Http::assertNothingSent();
    }

    /** BR-PGU-04: pengajuan ulang menyisakan riwayat, bukan menimpanya. */
    public function test_pengajuan_ulang_menandai_pemeriksaan_lama_bukan_menimpanya(): void
    {
        $this->palsukanPagu(10_000_000, 50_000_000);
        $pdo = $this->pdoDraf(9_000_000);

        $this->ajukan($pdo)->assertOk();

        // Dikembalikan untuk revisi, lalu diajukan lagi.
        // refresh() wajib: pengajuan pertama mengubah status lewat HTTP, sedangkan
        // $pdo di memori masih memegang nilai lama 'draft'. Tanpa refresh, update()
        // menganggap atribut tidak kotor dan tidak menulis apa pun, sehingga baris
        // di basis data tetap 'submitted' dan pengajuan kedua ditolak 409.
        $pdo->refresh();
        $pdo->update(['status' => PdoHeader::STATUS_DRAFT]);
        $this->ajukan($pdo)->assertOk();

        $this->assertSame(2, PdoBudgetCheck::where('document_id', $pdo->id)->count());
        $this->assertSame(1, PdoBudgetCheck::where('document_id', $pdo->id)->where('is_current', true)->count());
    }

    /** PDO-API-07: pratinjau tidak menyimpan apa pun. */
    public function test_pratinjau_menghitung_tanpa_menyimpan(): void
    {
        $this->palsukanPagu(10_000_000, 50_000_000);
        $pdo = $this->pdoDraf(12_000_000);

        Sanctum::actingAs($this->kerani);

        $this->postJson("/api/v1/pdo/{$pdo->id}/budget-check/preview")
            ->assertOk()
            ->assertJsonPath('data.enabled', true)
            ->assertJsonPath('data.checks.0.status', PdoBudgetCheck::STATUS_MELAMPAUI_BULAN);

        $this->assertDatabaseCount('pdo_budget_checks', 0);
    }
}
