import { describe, it, expect } from 'vitest'
import { blokirPengajuan, butuhJustifikasi, MIN_JUSTIFIKASI, pesanBlokir, type BudgetCheck } from './rkapBudget'

const check = (status: BudgetCheck['status']): BudgetCheck => ({
  subcategory_id: status,
  subcategory_code: 'X',
  subcategory_name: 'X',
  pagu_sd_bulan: 0,
  pagu_setahun: 0,
  terpakai_lain: 0,
  nilai_dokumen: 0,
  terpakai: 0,
  terpakai_tahun: 0,
  sisa_sd_bulan: 0,
  status,
})

describe('aturan pagu RKAP di layar', () => {
  const semua: BudgetCheck[] = [
    check('aman'),
    check('melampaui_bulan'),
    check('melampaui_tahun'),
    check('di_luar_rkap'),
    check('tidak_tersedia'),
  ]

  it('memblokir pengajuan hanya untuk pelampauan tahun dan sub-kategori di luar RKAP', () => {
    expect(blokirPengajuan(semua).map((c) => c.status)).toEqual(['melampaui_tahun', 'di_luar_rkap'])
  })

  // K-39: kerani harus tahu harus menghubungi siapa, bukan hanya bahwa dia terhalang.
  it('menyuruh menghubungi Manajer Keuangan bila sub-kategori belum punya anggaran', () => {
    expect(pesanBlokir([check('di_luar_rkap')])).toMatch(/Hubungi Manajer Keuangan/)
    expect(pesanBlokir([check('melampaui_tahun')])).toMatch(/revisi RKAP/)
    // Bila keduanya ada, yang bisa diselesaikan tanpa revisi disebut lebih dulu.
    expect(pesanBlokir([check('melampaui_tahun'), check('di_luar_rkap')])).toMatch(/Hubungi Manajer Keuangan/)
    expect(pesanBlokir([])).toBeUndefined()
  })

  it('tidak memblokir saat RKAP tidak tersedia — pengajuan diteruskan dengan penanda (NFR-06)', () => {
    expect(blokirPengajuan([check('tidak_tersedia')])).toEqual([])
    expect(butuhJustifikasi([check('tidak_tersedia')])).toEqual([])
  })

  it('menuntut justifikasi hanya untuk pelampauan bulan berjalan', () => {
    expect(butuhJustifikasi(semua).map((c) => c.status)).toEqual(['melampaui_bulan'])
  })

  it('memakai batas panjang justifikasi yang sama dengan server', () => {
    expect(MIN_JUSTIFIKASI).toBe(10)
  })
})
