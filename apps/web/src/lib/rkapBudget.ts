/**
 * PDO-PGU-04/06 — bentuk data dan aturan baca pemeriksaan pagu RKAP.
 *
 * Dipisahkan dari RkapBudgetPanel karena dipakai juga oleh halaman form untuk
 * memutuskan apakah tombol Ajukan boleh aktif.
 */

export type BudgetCheckStatus =
  | 'aman'
  | 'melampaui_bulan'
  | 'melampaui_tahun'
  | 'di_luar_rkap'
  | 'tidak_tersedia'

export type BudgetCheck = {
  subcategory_id: string
  subcategory_code: string | null
  subcategory_name: string | null
  pagu_sd_bulan: number
  pagu_setahun: number
  terpakai_lain: number
  nilai_dokumen: number
  terpakai: number
  terpakai_tahun: number
  sisa_sd_bulan: number
  pelampauan?: number
  status: BudgetCheckStatus
  justification?: string | null
  rkap_version_code?: string | null
}

export type DocumentType = 'pdo' | 'pdo-supplementary'

/** BR-PGU-02: panjang minimum justifikasi, sama dengan yang diperiksa server. */
export const MIN_JUSTIFIKASI = 10

/** BR-PGU-03 / FR-PDO-05: status yang menghalangi pengajuan sama sekali. */
export function blokirPengajuan(checks: BudgetCheck[]): BudgetCheck[] {
  return checks.filter((c) => c.status === 'melampaui_tahun' || c.status === 'di_luar_rkap')
}

/**
 * FR-PDO-05 / K-39 — dua sebab yang sama-sama memblokir, tetapi jalan keluarnya
 * berbeda. Sub-kategori yang belum punya anggaran cukup disambungkan Manajer
 * Keuangan ke baris anggaran RKAP; yang melampaui anggaran setahun menuntut
 * revisi RKAP. Teksnya sama dengan pesan ERR-PGU-01 dari server.
 */
export function pesanBlokir(blockers: BudgetCheck[]): string | undefined {
  if (blockers.length === 0) return undefined

  return blockers.some((c) => c.status === 'di_luar_rkap')
    ? 'Ada sub-kategori yang belum memiliki anggaran RKAP. Hubungi Manajer Keuangan untuk menyambungkannya ke anggaran RKAP, lalu ajukan ulang.'
    : 'Ada sub-kategori yang melampaui anggaran setahun RKAP. Perlu revisi RKAP terlebih dahulu.'
}

/** BR-PGU-02: status yang boleh diajukan tetapi menuntut justifikasi. */
export function butuhJustifikasi(checks: BudgetCheck[]): BudgetCheck[] {
  return checks.filter((c) => c.status === 'melampaui_bulan')
}
