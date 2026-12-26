<?php

namespace Tests\Feature\Integration;

use App\Models\Company;
use App\Models\Estate;
use App\Models\PlantationUnit;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * PDO-API-09 — daftar penerima laporan RKAP.
 */
class ReportRecipientsTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;
    private PlantationUnit $unit;
    private User $integrasi;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::factory()->create();
        $kebun = Estate::factory()->create(['company_id' => $this->company->id, 'code' => 'BN']);
        $this->unit = PlantationUnit::factory()->create([
            'company_id' => $this->company->id, 'estate_id' => $kebun->id, 'code' => 'BN',
        ]);

        $this->integrasi = $this->pengguna(Role::INTEGRASI_RKAP);
    }

    private function pengguna(string $kode, array $atribut = []): User
    {
        $peran = Role::where('code', $kode)->first() ?? Role::factory()->create(['code' => $kode]);

        return User::factory()->create($atribut + [
            'role_id'    => $peran->id,
            'company_id' => $this->company->id,
        ]);
    }

    public function test_ditolak_tanpa_token(): void
    {
        $this->getJson('/api/v1/integration/report-recipients')->assertStatus(401);
    }

    public function test_hanya_akun_layanan_yang_boleh(): void
    {
        foreach ([Role::ADMIN, Role::DIREKTUR_OPERASIONAL, Role::MANAJER_KEUANGAN, Role::KERANI] as $kode) {
            Sanctum::actingAs($this->pengguna($kode));
            $this->getJson('/api/v1/integration/report-recipients')->assertStatus(403);
        }
    }

    public function test_mengembalikan_lima_peran_dengan_kolom_yang_ditetapkan_saja(): void
    {
        $asisten = $this->pengguna(Role::ASISTEN_KEBUN, ['plantation_unit_id' => $this->unit->id, 'whatsapp_number' => '628111']);
        foreach ([Role::DIREKTUR_KEUANGAN, Role::DIREKTUR_OPERASIONAL, Role::MANAJER_KEUANGAN, Role::MANAJER_KEBUN] as $kode) {
            $this->pengguna($kode);
        }
        // Di luar lima peran: tidak boleh muncul.
        $this->pengguna(Role::KERANI, ['plantation_unit_id' => $this->unit->id]);
        $this->pengguna(Role::ADMIN);

        Sanctum::actingAs($this->integrasi);
        $res = $this->getJson('/api/v1/integration/report-recipients')->assertOk()->assertJsonPath('success', true);

        $penerima = collect($res->json('data.penerima'));
        $this->assertCount(5, $penerima);
        $this->assertEqualsCanonicalizing([
            Role::DIREKTUR_KEUANGAN, Role::DIREKTUR_OPERASIONAL, Role::MANAJER_KEUANGAN,
            Role::MANAJER_KEBUN, Role::ASISTEN_KEBUN,
        ], $penerima->pluck('peran')->all());

        $baris = $penerima->firstWhere('user_id', $asisten->id);
        $this->assertEqualsCanonicalizing(['user_id', 'nama', 'email', 'peran', 'unit', 'nomor_whatsapp'], array_keys($baris));
        $this->assertSame(['BN'], $baris['unit']);
        $this->assertSame('628111', $baris['nomor_whatsapp']);
    }

    public function test_peran_lintas_unit_mendapat_semua_unit(): void
    {
        PlantationUnit::factory()->create(['company_id' => $this->company->id, 'code' => 'AA']);
        $this->pengguna(Role::DIREKTUR_KEUANGAN);

        Sanctum::actingAs($this->integrasi);
        $this->getJson('/api/v1/integration/report-recipients')
            ->assertOk()
            ->assertJsonPath('data.penerima.0.unit', ['AA', 'BN']);
    }

    public function test_nonaktif_terhapus_dan_perusahaan_lain_tidak_ikut(): void
    {
        $this->pengguna(Role::MANAJER_KEBUN, ['is_active' => false]);
        $this->pengguna(Role::MANAJER_KEUANGAN)->delete();
        $lain = Company::factory()->create();
        $this->pengguna(Role::DIREKTUR_KEUANGAN, ['company_id' => $lain->id]);

        Sanctum::actingAs($this->integrasi);
        $this->getJson('/api/v1/integration/report-recipients')
            ->assertOk()
            ->assertExactJson(['success' => true, 'data' => ['penerima' => []]]);
    }

    public function test_nomor_kosong_dikirim_null(): void
    {
        $this->pengguna(Role::MANAJER_KEUANGAN, ['whatsapp_number' => '']);

        Sanctum::actingAs($this->integrasi);
        $this->getJson('/api/v1/integration/report-recipients')
            ->assertOk()
            ->assertJsonPath('data.penerima.0.nomor_whatsapp', null);
    }
}
