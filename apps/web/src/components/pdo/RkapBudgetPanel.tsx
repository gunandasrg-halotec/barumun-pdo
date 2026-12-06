import { useEffect, useMemo, useState } from 'react'
import { useQuery } from '@tanstack/react-query'
import { AlertTriangle, CheckCircle2, HelpCircle, XCircle } from 'lucide-react'
import { api } from '@/lib/api'
import { fmt } from '@/lib/format'
import { Badge } from '@/components/ui/Badge'
import {
  MIN_JUSTIFIKASI,
  type BudgetCheck,
  type BudgetCheckStatus,
  type DocumentType,
} from '@/lib/rkapBudget'

/**
 * PDO-PGU-06/08 — panel "Anggaran RKAP".
 *
 * Dua mode, satu komponen, karena angkanya harus terbaca sama di kedua tempat:
 *  - `form`: pratinjau yang dihitung ulang tiap baris berubah, berikut kolom
 *    justifikasi untuk sub-kategori yang melampaui anggaran s.d. bulan;
 *  - `approval`: snapshot yang tersimpan saat dokumen diajukan. Snapshot sengaja
 *    tidak dihitung ulang — penyetuju harus melihat angka pada saat pengajuan,
 *    bukan angka hari ini (BR-PGU-04).
 */

type PreviewResponse = {
  enabled: boolean
  start_period: string
  checks: BudgetCheck[]
}

const STATUS_META: Record<
  BudgetCheckStatus,
  { label: string; variant: 'ok' | 'warnb' | 'over' | 'draft'; Icon: typeof CheckCircle2 }
> = {
  aman:            { label: 'Aman',                    variant: 'ok',    Icon: CheckCircle2 },
  melampaui_bulan: { label: 'Melampaui bulan ini',     variant: 'warnb', Icon: AlertTriangle },
  melampaui_tahun: { label: 'Melampaui anggaran tahun', variant: 'over',  Icon: XCircle },
  di_luar_rkap:    { label: 'Belum ada anggaran RKAP',  variant: 'over',  Icon: XCircle },
  tidak_tersedia:  { label: 'RKAP tidak tersedia',      variant: 'draft', Icon: HelpCircle },
}

type Props = {
  documentType: DocumentType
  documentId: string
  mode: 'form' | 'approval'
  /**
   * Hanya mode `form`: berubah tiap kali baris dokumen berubah. Perubahannya
   * memicu hitung ulang setelah jeda 1 detik, bukan tiap ketukan tombol.
   */
  refreshKey?: string
  justifications?: Record<string, string>
  onJustificationChange?: (subcategoryId: string, value: string) => void
  onChecksChange?: (checks: BudgetCheck[], enabled: boolean) => void
}

export function RkapBudgetPanel({
  documentType,
  documentId,
  mode,
  refreshKey = '',
  justifications = {},
  onJustificationChange,
  onChecksChange,
}: Props) {
  const [debounced, setDebounced] = useState(refreshKey)

  useEffect(() => {
    if (mode !== 'form') return
    const timer = setTimeout(() => setDebounced(refreshKey), 1000)
    return () => clearTimeout(timer)
  }, [refreshKey, mode])

  const preview = useQuery<PreviewResponse>({
    queryKey: ['budget-check-preview', documentType, documentId, debounced],
    enabled: mode === 'form' && Boolean(documentId),
    queryFn: async () => {
      const res = await api.post(`/${documentType}/${documentId}/budget-check/preview`)
      return res.data.data as PreviewResponse
    },
  })

  const current = useQuery<BudgetCheck[]>({
    queryKey: ['budget-check', documentType, documentId],
    enabled: mode === 'approval' && Boolean(documentId),
    queryFn: async () => {
      const res = await api.get(`/${documentType}/${documentId}/budget-check`)
      return res.data.data as BudgetCheck[]
    },
  })

  const enabled = mode === 'form' ? (preview.data?.enabled ?? false) : true
  const checks = useMemo(
    () => (mode === 'form' ? (preview.data?.checks ?? []) : (current.data ?? [])),
    [mode, preview.data, current.data],
  )

  useEffect(() => {
    onChecksChange?.(checks, enabled)
  }, [checks, enabled, onChecksChange])

  // Pengecekan yang dimatikan atau dokumen di luar periode cakupan tidak
  // menampilkan apa pun: panel hijau kosong akan terbaca sebagai "sudah
  // diperiksa dan aman", padahal belum diperiksa sama sekali.
  if (mode === 'form' && !preview.isLoading && !enabled) return null
  if (mode === 'approval' && !current.isLoading && checks.length === 0) return null

  const memuat = mode === 'form' ? preview.isLoading : current.isLoading

  return (
    <div className="card p-4">
      <div className="flex items-center justify-between mb-3">
        <h3 className="text-sm font-[850] uppercase tracking-wider text-muted">Anggaran RKAP</h3>
        {checks[0]?.rkap_version_code && (
          <span className="text-xs text-muted">Versi {checks[0].rkap_version_code}</span>
        )}
      </div>

      {memuat && <p className="text-sm text-muted">Memeriksa anggaran…</p>}

      {!memuat && checks.length === 0 && (
        <p className="text-sm text-muted">Belum ada baris yang perlu diperiksa terhadap anggaran RKAP.</p>
      )}

      {!memuat && checks.length > 0 && (
        <div className="overflow-x-auto">
          <table className="w-full text-sm">
            <thead>
              <tr className="text-left text-xs uppercase tracking-wider text-muted border-b border-line">
                <th className="py-2 pr-3">Sub-kategori</th>
                <th className="py-2 px-3 text-right">Anggaran s.d. bulan</th>
                <th className="py-2 px-3 text-right">Terpakai</th>
                <th className="py-2 px-3 text-right">Sisa</th>
                <th className="py-2 px-3 text-right">Anggaran setahun</th>
                <th className="py-2 pl-3">Status</th>
              </tr>
            </thead>
            <tbody>
              {checks.map((c) => {
                const meta = STATUS_META[c.status]
                const alasan = justifications[c.subcategory_id] ?? c.justification ?? ''
                const kurang = alasan.trim().length < MIN_JUSTIFIKASI

                return (
                  <tr key={c.subcategory_id} className="border-b border-line last:border-0 align-top">
                    <td className="py-2 pr-3">
                      <div className="font-[700]">{c.subcategory_code}</div>
                      <div className="text-xs text-muted">{c.subcategory_name}</div>

                      {c.status === 'melampaui_bulan' && mode === 'form' && (
                        <div className="mt-2">
                          <textarea
                            className="input w-full text-xs"
                            rows={2}
                            placeholder={`Alasan pelampauan (minimal ${MIN_JUSTIFIKASI} karakter)`}
                            value={justifications[c.subcategory_id] ?? ''}
                            onChange={(e) => onJustificationChange?.(c.subcategory_id, e.target.value)}
                          />
                          {kurang && (
                            <p className="field-error mt-1">Justifikasi wajib diisi sebelum PDO dapat diajukan.</p>
                          )}
                        </div>
                      )}

                      {c.status === 'di_luar_rkap' && (
                        <p className="field-error mt-1">
                          Belum tersambung ke anggaran RKAP. Hubungi Manajer Keuangan untuk
                          menyambungkannya, lalu ajukan ulang.
                        </p>
                      )}

                      {c.justification && mode === 'approval' && (
                        <p className="mt-2 text-xs text-muted whitespace-pre-line">
                          <span className="font-[700]">Justifikasi:</span> {c.justification}
                        </p>
                      )}
                    </td>
                    <td className="py-2 px-3 text-right tabular-nums">{fmt(c.pagu_sd_bulan)}</td>
                    <td className="py-2 px-3 text-right tabular-nums">{fmt(c.terpakai)}</td>
                    <td className="py-2 px-3 text-right tabular-nums">
                      <span className={c.sisa_sd_bulan < 0 ? 'text-red-600 font-[700]' : ''}>
                        {fmt(c.sisa_sd_bulan)}
                      </span>
                    </td>
                    <td className="py-2 px-3 text-right tabular-nums">{fmt(c.pagu_setahun)}</td>
                    <td className="py-2 pl-3">
                      <Badge variant={meta.variant}>
                        <meta.Icon className="w-3 h-3 inline-block mr-1 -mt-px" />
                        {meta.label}
                      </Badge>
                    </td>
                  </tr>
                )
              })}
            </tbody>
          </table>
        </div>
      )}
    </div>
  )
}
