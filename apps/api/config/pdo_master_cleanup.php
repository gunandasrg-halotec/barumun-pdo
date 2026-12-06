<?php

/**
 * PDO-MST-01..09 — rencana perapian master biaya, sebagai data.
 *
 * Tujuannya (K-04, IS-14): setiap baris RKAP dapat dipetakan ke SATU sub-kategori
 * PDO yang tepat, sehingga pagu per sub-kategori bermakna.
 *
 * Isi berkas ini sengaja bukan kode: nama dan kode akhir sub-kategori baru serta
 * cara menggabungkan nama ganda ditetapkan tim keuangan saat meninjau laporan
 * `--dry-run` (isu terbuka IS-PDO-02). Mengubahnya tidak perlu menyentuh perintah
 * `pdo:rapikan-master`, dan menjalankan ulang perintahnya aman karena setiap
 * langkah memeriksa keadaan sekarang lebih dulu.
 *
 * Semua pencocokan memakai KODE, bukan nama: nama item mengandung salah ketik yang
 * justru sedang diperbaiki di sini.
 */
return [

    /*
     * PDO-MST-01/02 — sub-kategori yang harus ada.
     * `category` adalah kode kategori induk. Sub-kategori yang sudah ada dengan
     * kode yang sama dibiarkan apa adanya (hanya namanya disamakan).
     */
    'subcategories' => [
        ['category' => 'BUL', 'code' => 'BUL-JJU', 'name' => 'JALAN, JEMBATAN & SALURAN AIR UTAMA'],
        ['category' => 'BUL', 'code' => 'BUL-ATK', 'name' => 'PERLENGKAPAN, PERALATAN KECIL & ATK'],
        ['category' => 'BUL', 'code' => 'BUL-PJK', 'name' => 'PAJAK'],
        ['category' => 'BUL', 'code' => 'BUL-PNR', 'name' => 'PENERANGAN'],
        ['category' => 'BUL', 'code' => 'BUL-AIR', 'name' => 'AIR'],
        ['category' => 'BKR', 'code' => 'BKR-BPJ', 'name' => 'BPJS'],
    ],

    /*
     * PDO-MST-02/03/04 — item yang pindah sub-kategori.
     * `item` = kode item sekarang; `to` = kode sub-kategori tujuan, atau `to_name`
     * bila yang diketahui baru namanya (dipakai untuk sub-kategori lama yang
     * kodenya belum dipastikan tim keuangan); `new_code` (opsional) = kode item
     * setelah pindah, mengikuti induk barunya.
     *
     * Item DIPINDAH, bukan diganti item baru, supaya `pdo_details.expense_item_id`
     * lama tetap menunjuk item yang sama dan riwayat tidak terputus (PDO-MST-10).
     */
    'move_items' => [
        ['item' => 'BUL-BNT-012', 'to' => 'BKR-BPJ', 'new_code' => 'BKR-BPJ-001'],
        // Kode sub-kategori tujuan belum dipastikan, jadi dicocokkan per nama.
        // Perintah berhenti dan melapor bila namanya tidak unik atau tidak ada.
        ['item' => 'BUL-OPR-001', 'to_name' => 'ANGKUTAN, PERJALANAN, DAN PENGINAPAN'],
        ['item' => 'BUL-BPR-001', 'to' => 'BUL-PNR'],
    ],

    /*
     * PDO-MST-05 — salah ketik nama. Dicocokkan per kode agar tidak mengenai item
     * lain yang kebetulan bernama mirip.
     */
    'rename_items' => [
        // ['item' => 'XXX-YYY-001', 'name' => 'PEMELIHARAAN RUMAH'],
    ],

    'rename_subcategories' => [
        // ['code' => 'XXX-YYY', 'name' => 'PEMELIHARAAN KANTOR & BANGUNAN'],
    ],

    /*
     * PDO-MST-06 — kode item yang tidak sesuai kategori induknya. Kode lama dicatat
     * di `notes` item, bukan dibuang, supaya dokumen lama masih bisa ditelusuri.
     */
    'recode_items' => [
        // ['item' => 'BUL-CSR-001', 'new_code' => 'LLN-CSR-001'],
    ],

    /*
     * PDO-MST-03 — sub-kategori yang dinonaktifkan SETELAH kosong. Perintah menolak
     * menonaktifkan sub-kategori yang masih punya item aktif, dan melaporkannya.
     */
    'deactivate_subcategories_if_empty' => [
        'BUL-OPR',
    ],

];
