<?php

namespace App\Services\Integration;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * PDO-PGU-01 — klien `barumun-rkap.get_pagu` (SRS RKAP RKT-01).
 *
 * PDO tidak menyimpan salinan tabel anggaran RKAP (K-01); pagu selalu dibaca dari
 * RKAP, dengan cache Redis pendek agar form PDO yang menghitung ulang tiap kali
 * baris berubah tidak membanjiri RKAP.
 *
 * Kegagalan apa pun — mati, lambat, token salah, belum ada versi Berlaku — selalu
 * menjadi `null`, tidak pernah exception: pengecekan pagu tidak boleh menghalangi
 * pengajuan PDO bila RKAP sedang tidak dapat dihubungi (PDO-PGU-04
 * `tidak_tersedia`, NFR-06).
 */
class RkapBudgetService
{
    /** NFR-06: batas waktu 2 detik, termasuk sambungan. */
    private const TIMEOUT_SECONDS = 2;

    private const CACHE_TTL_SECONDS = 300;

    /**
     * Pagu satu unit untuk satu tahun, apa adanya dari RKAP.
     *
     * @return array{
     *     versi: array{id:?string, kode:?string}|null,
     *     baris: array<string,array{pagu_sd_bulan:int, pagu_setahun:int, subcategory_name:?string}>
     * }|null  null bila RKAP tidak dapat dihubungi atau belum ada versi Berlaku
     */
    public function pagu(string $unitCodeOrId, int $year, int $month): ?array
    {
        $kunci = sprintf('rkap:pagu:%s:%d:%d', $unitCodeOrId, $year, $month);

        // Hasil "tidak tersedia" sengaja TIDAK di-cache: bila RKAP baru saja
        // dinyalakan kembali, pengguna tidak perlu menunggu cache kedaluwarsa.
        $tersimpan = Cache::get($kunci);

        if (is_array($tersimpan)) {
            return $tersimpan;
        }

        $hasil = $this->ambilDariRkap($unitCodeOrId, $year, $month);

        if ($hasil !== null) {
            Cache::put($kunci, $hasil, self::CACHE_TTL_SECONDS);
        }

        return $hasil;
    }

    /** Pengecekan pagu hanya berjalan bila sambungan ke RKAP sudah dikonfigurasi. */
    public function configured(): bool
    {
        return $this->url() !== '' && $this->token() !== '';
    }

    /**
     * @return array{versi: array{id:?string, kode:?string}|null, baris: array<string,array{pagu_sd_bulan:int, pagu_setahun:int, subcategory_name:?string}>}|null
     */
    private function ambilDariRkap(string $unitCodeOrId, int $year, int $month): ?array
    {
        if (! $this->configured()) {
            return null;
        }

        try {
            // Server MCP RKAP berjalan tanpa sesi (`sessionIdGenerator: undefined`)
            // dan membuat instans baru tiap permintaan, sehingga `initialize` tidak
            // bisa diwariskan antar permintaan: `tools/call` dikirim langsung.
            // Header Origin sengaja tidak dikirim — RKAP menolak permintaan ber-Origin.
            $respons = Http::timeout(self::TIMEOUT_SECONDS)
                ->connectTimeout(self::TIMEOUT_SECONDS)
                ->withToken($this->token())
                ->withHeaders(['Accept' => 'application/json, text/event-stream'])
                ->post($this->url(), [
                    'jsonrpc' => '2.0',
                    'id'      => 1,
                    'method'  => 'tools/call',
                    'params'  => [
                        'name'      => 'get_pagu',
                        'arguments' => ['unit' => $unitCodeOrId, 'year' => $year, 'month' => $month],
                    ],
                ]);

            if ($respons->failed()) {
                return null;
            }

            $isi = $this->uraikanJawaban($respons->body());

            return $isi === null ? null : $this->bentukPagu($isi);
        } catch (Throwable $e) {
            Log::warning('Pagu RKAP tidak dapat dibaca.', [
                'unit'  => $unitCodeOrId,
                'year'  => $year,
                'month' => $month,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Jawaban Streamable HTTP bisa berupa JSON biasa atau aliran SSE, tergantung
     * header Accept yang diterima server. Keduanya ditangani agar PDO tidak ikut
     * rusak bila RKAP mengubah `enableJsonResponse`.
     *
     * @return array<string,mixed>|null  isi `result.content[0].text` yang sudah diurai
     */
    private function uraikanJawaban(string $body): ?array
    {
        $amplop = json_decode($body, true);

        if (! is_array($amplop)) {
            // SSE: ambil muatan `data:` terakhir yang berupa JSON-RPC.
            foreach (array_reverse(preg_split('/\r?\n/', $body) ?: []) as $baris) {
                if (str_starts_with($baris, 'data:')) {
                    $calon = json_decode(trim(substr($baris, 5)), true);

                    if (is_array($calon) && isset($calon['result'])) {
                        $amplop = $calon;
                        break;
                    }
                }
            }
        }

        if (! is_array($amplop) || isset($amplop['error'])) {
            return null;
        }

        $result = $amplop['result'] ?? null;

        if (! is_array($result) || ($result['isError'] ?? false) === true) {
            return null;
        }

        $teks = $result['content'][0]['text'] ?? null;

        if (! is_string($teks)) {
            return null;
        }

        $isi = json_decode($teks, true);

        return is_array($isi) ? $isi : null;
    }

    /**
     * RKT-01 menjawab `{versi, unit, tahun, baris: [{subcategory_id, subcategory_name,
     * bulan[12], pagu_sd_bulan, pagu_setahun}]}`, dan `{versi: null}` bila belum ada
     * versi Berlaku. Tanpa versi Berlaku tidak ada pagu yang mengikat, jadi
     * diperlakukan sama dengan RKAP tidak tersedia (PDO-PGU-04).
     *
     * @param  array<string,mixed>  $isi
     * @return array{versi: array{id:?string, kode:?string}|null, baris: array<string,array{pagu_sd_bulan:int, pagu_setahun:int, subcategory_name:?string}>}|null
     */
    private function bentukPagu(array $isi): ?array
    {
        $versi = $isi['versi'] ?? null;

        if (! is_array($versi)) {
            return null;
        }

        $baris = [];

        foreach ($isi['baris'] ?? [] as $satu) {
            if (! is_array($satu) || ! isset($satu['subcategory_id']) || ! is_string($satu['subcategory_id'])) {
                continue;
            }

            $baris[$satu['subcategory_id']] = [
                'pagu_sd_bulan'    => (int) round((float) ($satu['pagu_sd_bulan'] ?? 0)),
                'pagu_setahun'     => (int) round((float) ($satu['pagu_setahun'] ?? 0)),
                'subcategory_name' => isset($satu['subcategory_name']) && is_string($satu['subcategory_name'])
                    ? $satu['subcategory_name']
                    : null,
            ];
        }

        return [
            'versi' => [
                'id'   => isset($versi['id']) ? (string) $versi['id'] : null,
                'kode' => isset($versi['kode']) ? (string) $versi['kode'] : null,
            ],
            'baris' => $baris,
        ];
    }

    private function url(): string
    {
        return trim((string) config('services.rkap_mcp.url'));
    }

    private function token(): string
    {
        return trim((string) config('services.rkap_mcp.token'));
    }
}
