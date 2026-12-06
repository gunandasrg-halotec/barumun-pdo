<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\ExpenseCategory;
use App\Models\ExpenseItem;
use App\Models\ExpenseSubcategory;
use App\Models\PdoHeader;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * PDO-MST-01..10 — perapian master biaya menjelang impor RKAP 2027.
 *
 * Dijalankan sebagai migrasi data idempoten, bukan lewat layar, supaya urutan yang
 * sama dapat diulang di staging lalu di produksi dan hasilnya dapat dibandingkan.
 *
 * Dua sifat yang disengaja:
 *  - Item DIPINDAH (ubah `subcategory_id`), tidak diganti item baru, sehingga
 *    `pdo_details.expense_item_id` lama tetap menunjuk item yang sama dan riwayat
 *    tidak terputus. Konsekuensinya laporan per sub-kategori untuk bulan lampau
 *    ikut mengikuti struktur baru — ini harus diumumkan sebelum dijalankan.
 *  - `--dry-run` adalah default. Tidak ada yang berubah tanpa `--apply`.
 */
class RapikanMasterBiayaCommand extends Command
{
    protected $signature = 'pdo:rapikan-master
        {--apply : Jalankan perubahan. Tanpa opsi ini perintah hanya melaporkan rencana.}
        {--company= : Kode perusahaan. Default: semua perusahaan.}
        {--force : Lanjutkan walau ada item yang dipakai PDO berstatus draf (ERR-MST-01).}
        {--export-mapping= : Tulis pemetaan kanonik sub-kategori ke berkas CSV (PDO-MST-08).}';

    protected $description = 'Rapikan master biaya sesuai SRS Penyempurnaan PDO §4 (PDO-MST). Default: laporan saja (--dry-run).';

    /** @var array<int,array{aksi:string,objek:string,dari:string,ke:string}> */
    private array $rencana = [];

    /** @var array<int,string> */
    private array $peringatan = [];

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');

        $kategori = $this->kategoriPerusahaan();

        if ($kategori === []) {
            $this->error('Tidak ada kategori biaya untuk perusahaan yang diminta.');

            return self::FAILURE;
        }

        $rencana = config('pdo_master_cleanup');

        $this->susunSubkategoriBaru($rencana['subcategories'] ?? [], $kategori);
        $this->susunPemindahanItem($rencana['move_items'] ?? []);
        $this->susunPenggantianNamaItem($rencana['rename_items'] ?? []);
        $this->susunPenggantianNamaSubkategori($rencana['rename_subcategories'] ?? []);
        $this->susunPenggantianKodeItem($rencana['recode_items'] ?? []);
        $this->susunPenonaktifanSubkategori($rencana['deactivate_subcategories_if_empty'] ?? []);

        $this->laporkan();

        if ($this->option('export-mapping') !== null) {
            $this->tulisPemetaan((string) $this->option('export-mapping'));
        }

        if ($this->rencana === []) {
            $this->info('Tidak ada perubahan yang perlu dijalankan — master biaya sudah sesuai rencana.');

            return self::SUCCESS;
        }

        if (! $apply) {
            $this->newLine();
            $this->comment('Mode laporan (--dry-run). Jalankan ulang dengan --apply setelah laporan ini disetujui tim keuangan.');

            return self::SUCCESS;
        }

        $terkunci = $this->itemPadaPdoDraf();

        if ($terkunci !== [] && ! $this->option('force')) {
            $this->newLine();
            $this->error('ERR-MST-01: item berikut sedang dipakai PDO berstatus draf, jalankan ulang setelah PDO itu diajukan atau dihapus:');

            foreach ($terkunci as $baris) {
                $this->line('  - ' . $baris);
            }

            $this->comment('Gunakan --force bila perubahan tetap ingin dijalankan sekarang.');

            return self::FAILURE;
        }

        return $this->jalankan();
    }

    // ─────────────────────────────────────────────────────────────────────
    // PENYUSUNAN RENCANA — tidak mengubah apa pun
    // ─────────────────────────────────────────────────────────────────────

    /** @return array<string,ExpenseCategory> kode kategori => kategori */
    private function kategoriPerusahaan(): array
    {
        $kode = $this->option('company');

        $companyIds = DB::table('companies')
            ->when($kode !== null, fn ($q) => $q->where('code', $kode))
            ->pluck('id');

        return ExpenseCategory::whereIn('company_id', $companyIds)
            ->get()
            ->keyBy('code')
            ->all();
    }

    /**
     * @param  array<int,array<string,string>>  $daftar
     * @param  array<string,ExpenseCategory>  $kategori
     */
    private function susunSubkategoriBaru(array $daftar, array $kategori): void
    {
        foreach ($daftar as $satu) {
            $induk = $kategori[$satu['category']] ?? null;

            if ($induk === null) {
                $this->peringatan[] = "Kategori {$satu['category']} tidak ada; sub-kategori {$satu['code']} dilewati.";
                continue;
            }

            $ada = ExpenseSubcategory::where('category_id', $induk->id)
                ->where('code', $satu['code'])
                ->first();

            if ($ada === null) {
                $this->rencana[] = [
                    'aksi'  => 'buat sub-kategori',
                    'objek' => $satu['code'],
                    'dari'  => '—',
                    'ke'    => $satu['name'] . ' (kategori ' . $satu['category'] . ')',
                ];
                continue;
            }

            if ($ada->name !== $satu['name']) {
                $this->rencana[] = [
                    'aksi'  => 'ubah nama sub-kategori',
                    'objek' => $satu['code'],
                    'dari'  => $ada->name,
                    'ke'    => $satu['name'],
                ];
            }
        }
    }

    /** @param array<int,array<string,string>> $daftar */
    private function susunPemindahanItem(array $daftar): void
    {
        foreach ($daftar as $satu) {
            $item = $this->cariItem($satu['item']);

            if ($item === null) {
                $this->peringatan[] = "Item {$satu['item']} tidak ditemukan; pemindahan dilewati.";
                continue;
            }

            $tujuan = $this->cariSubkategoriTujuan($satu);

            if ($tujuan === null) {
                continue;
            }

            if ($item->subcategory_id !== $tujuan->id) {
                $this->rencana[] = [
                    'aksi'  => 'pindah item',
                    'objek' => $item->code . ' ' . $item->name,
                    'dari'  => $item->subcategory?->code ?? '—',
                    'ke'    => $tujuan->code,
                ];
            }

            $kodeBaru = $satu['new_code'] ?? null;

            if ($kodeBaru !== null && $item->code !== $kodeBaru) {
                $this->rencana[] = [
                    'aksi'  => 'ubah kode item',
                    'objek' => $item->name,
                    'dari'  => $item->code,
                    'ke'    => $kodeBaru,
                ];
            }
        }
    }

    /** @param array<int,array<string,string>> $daftar */
    private function susunPenggantianNamaItem(array $daftar): void
    {
        foreach ($daftar as $satu) {
            $item = $this->cariItem($satu['item']);

            if ($item === null) {
                $this->peringatan[] = "Item {$satu['item']} tidak ditemukan; penggantian nama dilewati.";
                continue;
            }

            if ($item->name !== $satu['name']) {
                $this->rencana[] = [
                    'aksi'  => 'ubah nama item',
                    'objek' => $item->code,
                    'dari'  => $item->name,
                    'ke'    => $satu['name'],
                ];
            }
        }
    }

    /** @param array<int,array<string,string>> $daftar */
    private function susunPenggantianNamaSubkategori(array $daftar): void
    {
        foreach ($daftar as $satu) {
            $sub = ExpenseSubcategory::where('code', $satu['code'])->first();

            if ($sub === null) {
                $this->peringatan[] = "Sub-kategori {$satu['code']} tidak ditemukan; penggantian nama dilewati.";
                continue;
            }

            if ($sub->name !== $satu['name']) {
                $this->rencana[] = [
                    'aksi'  => 'ubah nama sub-kategori',
                    'objek' => $sub->code,
                    'dari'  => $sub->name,
                    'ke'    => $satu['name'],
                ];
            }
        }
    }

    /** @param array<int,array<string,string>> $daftar */
    private function susunPenggantianKodeItem(array $daftar): void
    {
        foreach ($daftar as $satu) {
            $item = $this->cariItem($satu['item']);

            if ($item === null) {
                $this->peringatan[] = "Item {$satu['item']} tidak ditemukan; penggantian kode dilewati.";
                continue;
            }

            if ($item->code !== $satu['new_code']) {
                $this->rencana[] = [
                    'aksi'  => 'ubah kode item',
                    'objek' => $item->name,
                    'dari'  => $item->code,
                    'ke'    => $satu['new_code'],
                ];
            }
        }
    }

    /** @param array<int,string> $daftar */
    private function susunPenonaktifanSubkategori(array $daftar): void
    {
        foreach ($daftar as $kode) {
            $sub = ExpenseSubcategory::where('code', $kode)->first();

            if ($sub === null || ! $sub->is_active) {
                continue;
            }

            // Jumlah item dihitung SETELAH pemindahan di atas dijalankan; di mode
            // laporan angkanya masih keadaan sekarang, jadi disebut apa adanya.
            $sisa = ExpenseItem::where('subcategory_id', $sub->id)->where('is_active', true)->count();

            $this->rencana[] = [
                'aksi'  => 'nonaktifkan sub-kategori bila kosong',
                'objek' => $sub->code,
                'dari'  => "aktif, {$sisa} item aktif saat ini",
                'ke'    => 'nonaktif bila tidak ada item aktif tersisa',
            ];
        }
    }

    // ─────────────────────────────────────────────────────────────────────
    // PELAKSANAAN
    // ─────────────────────────────────────────────────────────────────────

    private function jalankan(): int
    {
        $rencana = config('pdo_master_cleanup');
        $kategori = $this->kategoriPerusahaan();

        try {
            DB::transaction(function () use ($rencana, $kategori): void {
                foreach ($rencana['subcategories'] ?? [] as $satu) {
                    $induk = $kategori[$satu['category']] ?? null;

                    if ($induk === null) {
                        continue;
                    }

                    $sub = ExpenseSubcategory::firstOrNew([
                        'category_id' => $induk->id,
                        'code'        => $satu['code'],
                    ]);

                    $lama = $sub->exists ? $sub->toArray() : null;
                    $sub->name = $satu['name'];
                    $sub->is_active = true;
                    $sub->save();

                    $this->catat('expense_subcategories', $sub->id, $lama === null ? 'INSERT' : 'UPDATE', $lama, $sub->toArray());
                }

                foreach ($rencana['move_items'] ?? [] as $satu) {
                    $item = $this->cariItem($satu['item']);
                    $tujuan = $item === null ? null : $this->cariSubkategoriTujuan($satu);

                    if ($item === null || $tujuan === null) {
                        continue;
                    }

                    $lama = $item->toArray();
                    $item->subcategory_id = $tujuan->id;

                    if (isset($satu['new_code']) && $item->code !== $satu['new_code']) {
                        $item->notes = $this->tambahCatatan($item->notes, "Kode lama: {$item->code}");
                        $item->code = $satu['new_code'];
                    }

                    $item->save();
                    $this->catat('expense_items', $item->id, 'UPDATE', $lama, $item->toArray());
                }

                foreach ($rencana['rename_items'] ?? [] as $satu) {
                    $this->ubahItem($satu['item'], fn (ExpenseItem $i) => $i->name = $satu['name']);
                }

                foreach ($rencana['recode_items'] ?? [] as $satu) {
                    $this->ubahItem($satu['item'], function (ExpenseItem $i) use ($satu): void {
                        $i->notes = $this->tambahCatatan($i->notes, "Kode lama: {$i->code}");
                        $i->code = $satu['new_code'];
                    });
                }

                foreach ($rencana['rename_subcategories'] ?? [] as $satu) {
                    $sub = ExpenseSubcategory::where('code', $satu['code'])->first();

                    if ($sub === null || $sub->name === $satu['name']) {
                        continue;
                    }

                    $lama = $sub->toArray();
                    $sub->name = $satu['name'];
                    $sub->save();
                    $this->catat('expense_subcategories', $sub->id, 'UPDATE', $lama, $sub->toArray());
                }

                foreach ($rencana['deactivate_subcategories_if_empty'] ?? [] as $kode) {
                    $sub = ExpenseSubcategory::where('code', $kode)->first();

                    if ($sub === null || ! $sub->is_active) {
                        continue;
                    }

                    $sisa = ExpenseItem::where('subcategory_id', $sub->id)->where('is_active', true)->count();

                    if ($sisa > 0) {
                        $this->peringatan[] = "Sub-kategori {$kode} masih punya {$sisa} item aktif; tidak dinonaktifkan.";
                        continue;
                    }

                    $lama = $sub->toArray();
                    $sub->is_active = false;
                    $sub->save();
                    $this->catat('expense_subcategories', $sub->id, 'UPDATE', $lama, $sub->toArray());
                }
            });
        } catch (\Throwable $e) {
            $this->error('Perapian dibatalkan, tidak ada perubahan yang tersimpan: ' . $e->getMessage());

            return self::FAILURE;
        }

        $this->newLine();
        $this->info('Perapian master biaya selesai. Setiap perubahan tercatat di audit_logs.');

        foreach ($this->peringatan as $pesan) {
            $this->warn('  ' . $pesan);
        }

        return self::SUCCESS;
    }

    private function ubahItem(string $kode, callable $ubah): void
    {
        $item = $this->cariItem($kode);

        if ($item === null) {
            return;
        }

        $lama = $item->toArray();
        $ubah($item);

        if (! $item->isDirty()) {
            return;
        }

        $item->save();
        $this->catat('expense_items', $item->id, 'UPDATE', $lama, $item->toArray());
    }

    // ─────────────────────────────────────────────────────────────────────
    // PEMETAAN KANONIK (PDO-MST-08)
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Menulis daftar sub-kategori aktif beserta kategorinya sebagai CSV, bahan
     * dasar `DOCS/data/pemetaan_subkategori_rkap_pdo.csv`. Kolom `pusat_biaya_rkap`
     * dan `kelompok_rkap` sengaja dibiarkan kosong: isinya keputusan tim keuangan,
     * bukan sesuatu yang dapat disimpulkan dari master PDO.
     */
    private function tulisPemetaan(string $path): void
    {
        $baris = ExpenseSubcategory::with('category:id,code,name')
            ->where('is_active', true)
            ->get()
            ->sortBy(fn (ExpenseSubcategory $s): string => ($s->category?->code ?? '') . $s->code);

        $berkas = fopen($path, 'w');

        if ($berkas === false) {
            $this->error("Tidak dapat menulis {$path}.");

            return;
        }

        fputcsv($berkas, ['pusat_biaya_rkap', 'kelompok_rkap', 'subkategori_code', 'subkategori_name', 'kategori_code', 'kategori_name']);

        foreach ($baris as $sub) {
            fputcsv($berkas, ['', '', $sub->code, $sub->name, $sub->category?->code, $sub->category?->name]);
        }

        fclose($berkas);

        $this->info("Pemetaan sub-kategori ditulis ke {$path} ({$baris->count()} baris).");
    }

    // ─────────────────────────────────────────────────────────────────────
    // PEMBANTU
    // ─────────────────────────────────────────────────────────────────────

    private function cariItem(string $kode): ?ExpenseItem
    {
        return ExpenseItem::with('subcategory:id,code')->where('code', $kode)->first();
    }

    /** @param array<string,string> $satu */
    private function cariSubkategoriTujuan(array $satu): ?ExpenseSubcategory
    {
        if (isset($satu['to'])) {
            $tujuan = ExpenseSubcategory::where('code', $satu['to'])->first();

            if ($tujuan === null) {
                $this->peringatan[] = "Sub-kategori tujuan {$satu['to']} tidak ada; item {$satu['item']} tidak dipindah.";
            }

            return $tujuan;
        }

        $kandidat = ExpenseSubcategory::where('name', $satu['to_name'] ?? '')->get();

        if ($kandidat->count() !== 1) {
            $this->peringatan[] = "Sub-kategori tujuan dengan nama \"{$satu['to_name']}\" ditemukan {$kandidat->count()} kali; "
                . "item {$satu['item']} tidak dipindah. Tetapkan kodenya di config/pdo_master_cleanup.php.";

            return null;
        }

        return $kandidat->first();
    }

    /**
     * ERR-MST-01 — item yang sedang dipakai PDO draf. Memindahkannya tidak merusak
     * data (baris PDO menyimpan snapshot sendiri), tetapi kerani yang sedang
     * menyusun draf akan melihat sub-kategori barisnya berubah di tengah jalan.
     *
     * @return array<int,string>
     */
    private function itemPadaPdoDraf(): array
    {
        $kode = array_column(config('pdo_master_cleanup')['move_items'] ?? [], 'item');

        if ($kode === []) {
            return [];
        }

        return DB::table('pdo_details as d')
            ->join('expense_items as i', 'i.id', '=', 'd.expense_item_id')
            ->join('pdo_headers as h', 'h.id', '=', 'd.pdo_header_id')
            ->whereIn('i.code', $kode)
            ->where('h.status', PdoHeader::STATUS_DRAFT)
            ->distinct()
            ->pluck(DB::raw("i.code || ' pada PDO ' || h.pdo_number"))
            ->all();
    }

    private function tambahCatatan(?string $catatan, string $tambahan): string
    {
        $bersih = trim((string) $catatan);

        return $bersih === '' ? $tambahan : $bersih . "\n" . $tambahan;
    }

    /**
     * @param  array<string,mixed>|null  $lama
     * @param  array<string,mixed>  $baru
     */
    private function catat(string $entitas, string $id, string $aksi, ?array $lama, array $baru): void
    {
        AuditLog::create([
            'actor_user_id' => null,
            'entity_type'   => $entitas,
            'entity_id'     => $id,
            'action'        => $aksi,
            'old_values'    => $lama,
            'new_values'    => $baru,
        ]);
    }

    private function laporkan(): void
    {
        $this->info('PDO-MST — rencana perapian master biaya');
        $this->newLine();

        if ($this->rencana === []) {
            $this->line('  (tidak ada perubahan)');
        } else {
            $this->table(['Aksi', 'Objek', 'Sebelum', 'Sesudah'], array_map(
                fn (array $r): array => [$r['aksi'], $r['objek'], $r['dari'], $r['ke']],
                $this->rencana,
            ));
        }

        foreach ($this->peringatan as $pesan) {
            $this->warn('  ' . $pesan);
        }
    }
}
