<?php

namespace Tests\Feature\Integration;

use App\Models\Estate;
use App\Models\PlantationUnit;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * PDO-ROL-02, PDO-API-01/02/06/08 — akun layanan integrasi dan endpoint bacanya.
 */
class IntegrationEndpointTest extends TestCase
{
    use RefreshDatabase;

    private User $integrasi;
    private Estate $kebun;
    private PlantationUnit $unit;

    protected function setUp(): void
    {
        parent::setUp();

        // Peran INTEGRASI_RKAP sudah disisipkan migrasi
        // 2026_12_06_000001_add_rkap_integration_roles, dan `roles.code` unik.
        // Membuatnya lagi lewat factory melanggar batasan itu, jadi ambil yang ada.
        $peran = Role::where('code', Role::INTEGRASI_RKAP)->firstOrFail();

        // K-38: kebun = lokasi fisik beranggaran sendiri; Binanga beranggotakan unit BN saja.
        $this->kebun = Estate::factory()->create(['code' => 'BN', 'name' => 'Binanga']);
        $this->unit  = PlantationUnit::factory()->create([
            'code'       => 'BN',
            'company_id' => $this->kebun->company_id,
            'estate_id'  => $this->kebun->id,
        ]);

        $this->integrasi = User::factory()->create([
            'role_id'            => $peran->id,
            'plantation_unit_id' => null,
            'company_id'         => $this->kebun->company_id,
        ]);
    }

    public function test_akun_integrasi_boleh_membaca_daftar_kebun(): void
    {
        Sanctum::actingAs($this->integrasi);

        $this->getJson('/api/v1/integration/estates')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.kebun.0.code', 'BN')
            ->assertJsonPath('data.kebun.0.units.0.code', 'BN');
    }

    /**
     * PDO-API-U-02: `data` wajib objek JSON. Klien MCP menolak array telanjang,
     * jadi bentuk ini adalah bagian dari kontrak, bukan selera.
     */
    public function test_data_selalu_objek_bukan_array_telanjang(): void
    {
        Sanctum::actingAs($this->integrasi);

        foreach (['estates', 'subcategories?include_inactive=0', 'roles'] as $path) {
            $data = $this->getJson("/api/v1/integration/{$path}")->assertOk()->json('data');

            $this->assertIsArray($data);
            $this->assertFalse(array_is_list($data), "data pada {$path} tidak boleh array telanjang");
        }
    }

    /**
     * SRS menamai kunci ini `roles`, klien MCP yang sudah rilis membaca `peran`.
     * Keduanya harus ada dan isinya sama.
     */
    public function test_daftar_peran_dikirim_dengan_dua_nama_kunci(): void
    {
        Sanctum::actingAs($this->integrasi);

        $data = $this->getJson('/api/v1/integration/roles')->assertOk()->json('data');

        $this->assertArrayHasKey('roles', $data);
        $this->assertArrayHasKey('peran', $data);
        $this->assertSame($data['peran'], $data['roles']);
    }

    /** PDO-ROL-02 / ERR-INT-01: akun layanan tidak boleh menulis apa pun. */
    public function test_akun_integrasi_ditolak_pada_setiap_permintaan_tulis(): void
    {
        Sanctum::actingAs($this->integrasi);

        $this->postJson('/api/v1/pdo', [
            'plantation_unit_id' => $this->unit->id,
            'period_month'       => 1,
            'period_year'        => 2027,
        ])->assertStatus(403)->assertJsonPath('error.code', 'ERR-INT-01');

        // Endpoint tanpa route model binding sengaja dipilih: binding dijalankan
        // sebelum middleware rute, jadi id karangan akan menjawab 404 lebih dulu
        // dan menyembunyikan hal yang sedang diuji.
        $this->postJson('/api/v1/expense-categories', ['code' => 'X', 'name' => 'X'])
            ->assertStatus(403)->assertJsonPath('error.code', 'ERR-INT-01');

        $this->postJson('/api/v1/users', ['full_name' => 'X'])
            ->assertStatus(403)->assertJsonPath('error.code', 'ERR-INT-01');
    }

    /** PDO-ROL-01: Direktur Operasional juga baca-saja, tetapi tetap boleh melihat. */
    public function test_direktur_operasional_boleh_membaca_tetapi_tidak_menulis(): void
    {
        // Sama seperti INTEGRASI_RKAP: migrasi 2026_12_06_000001 sudah menyisipkannya.
        $peran = Role::where('code', Role::DIREKTUR_OPERASIONAL)->firstOrFail();

        $direktur = User::factory()->create([
            'role_id'            => $peran->id,
            'plantation_unit_id' => null,
            'company_id'         => $this->kebun->company_id,
        ]);

        Sanctum::actingAs($direktur);

        $this->getJson('/api/v1/plantation-units')->assertOk();

        $this->postJson('/api/v1/pdo', [
            'plantation_unit_id' => $this->unit->id,
            'period_month'       => 1,
            'period_year'        => 2027,
        ])->assertStatus(403)->assertJsonPath('error.code', 'ERR-INT-01');
    }

    /** PDO-API-01: cakupan unit yang dilaporkan ke RKAP. */
    public function test_whoami_melaporkan_peran_dan_cakupan_unit(): void
    {
        $keraniRole = Role::factory()->create(['code' => Role::KERANI]);

        $kerani = User::factory()->create([
            'role_id'            => $keraniRole->id,
            'plantation_unit_id' => $this->unit->id,
            'company_id'         => $this->kebun->company_id,
        ]);

        Sanctum::actingAs($kerani);

        $this->getJson('/api/v1/integration/whoami')
            ->assertOk()
            ->assertJsonPath('data.role_code', Role::KERANI)
            ->assertJsonPath('data.unit_codes', ['BN'])
            ->assertJsonPath('data.estate_codes', ['BN'])
            ->assertJsonPath('data.all_units', false);
    }

    /** PDO-API-08: hanya akun layanan yang boleh membaca akses pengguna lain. */
    public function test_akses_pengguna_lain_hanya_untuk_akun_integrasi(): void
    {
        $keraniRole = Role::factory()->create(['code' => Role::KERANI]);
        $kerani = User::factory()->create([
            'role_id'            => $keraniRole->id,
            'plantation_unit_id' => $this->unit->id,
            'company_id'         => $this->kebun->company_id,
        ]);

        Sanctum::actingAs($this->integrasi);
        $this->getJson("/api/v1/integration/users/{$kerani->id}/access")
            ->assertOk()
            ->assertJsonPath('data.role_code', Role::KERANI);

        Sanctum::actingAs($kerani);
        $this->getJson("/api/v1/integration/users/{$kerani->id}/access")->assertStatus(403);
    }

    /** PDO-KBN-03: akses sekebun hanya berlaku bila setelannya dinyalakan. */
    public function test_shared_unit_access_memperluas_cakupan_hanya_saat_dinyalakan(): void
    {
        $tetangga = PlantationUnit::factory()->create([
            'code'       => 'JM',
            'company_id' => $this->kebun->company_id,
            'estate_id'  => $this->kebun->id,
        ]);

        $keraniRole = Role::factory()->create(['code' => Role::KERANI]);
        $kerani = User::factory()->create([
            'role_id'            => $keraniRole->id,
            'plantation_unit_id' => $this->unit->id,
            'company_id'         => $this->kebun->company_id,
        ]);

        $this->assertSame([$this->unit->id], $kerani->fresh()->accessibleUnitIds());

        $this->kebun->update(['shared_unit_access' => true]);

        $cakupan = $kerani->fresh()->accessibleUnitIds();
        sort($cakupan);
        $harapan = [$this->unit->id, $tetangga->id];
        sort($harapan);

        $this->assertSame($harapan, $cakupan);
    }
}
