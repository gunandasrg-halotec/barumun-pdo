<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * PDO-PGU-05 — satu baris pemeriksaan pagu RKAP untuk satu sub-kategori pada satu
 * dokumen. Lihat migrasi 2026_12_06_000003 untuk alasan ini disimpan sebagai
 * snapshot, bukan dihitung ulang saat ditampilkan.
 */
class PdoBudgetCheck extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $primaryKey = 'id';

    public $incrementing = false;

    protected $keyType = 'string';

    const DOCUMENT_PDO           = 'pdo';
    const DOCUMENT_SUPPLEMENTARY = 'pdo_supplementary';

    // PDO-PGU-04
    const STATUS_AMAN            = 'aman';
    const STATUS_MELAMPAUI_BULAN = 'melampaui_bulan';
    const STATUS_MELAMPAUI_TAHUN = 'melampaui_tahun';
    const STATUS_DI_LUAR_RKAP    = 'di_luar_rkap';
    const STATUS_TIDAK_TERSEDIA  = 'tidak_tersedia';

    /** Panjang minimum justifikasi pelampauan bulan (BR-PGU-02). */
    const MIN_JUSTIFICATION_LENGTH = 10;

    protected $fillable = [
        'document_type',
        'document_id',
        'plantation_unit_id',
        'subcategory_id',
        'period_year',
        'period_month',
        'rkap_version_id',
        'rkap_version_code',
        'pagu_sd_bulan',
        'pagu_setahun',
        'terpakai_lain',
        'nilai_dokumen',
        'terpakai_tahun',
        'status',
        'justification',
        'is_current',
        'checked_at',
        'checked_by',
    ];

    protected function casts(): array
    {
        return [
            'period_year'    => 'integer',
            'period_month'   => 'integer',
            'pagu_sd_bulan'  => 'integer',
            'pagu_setahun'   => 'integer',
            'terpakai_lain'  => 'integer',
            'nilai_dokumen'  => 'integer',
            'terpakai_tahun' => 'integer',
            'is_current'     => 'boolean',
            'checked_at'     => 'datetime',
        ];
    }

    public function subcategory(): BelongsTo
    {
        return $this->belongsTo(ExpenseSubcategory::class, 'subcategory_id');
    }

    public function plantationUnit(): BelongsTo
    {
        return $this->belongsTo(PlantationUnit::class);
    }

    public function checker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'checked_by');
    }

    /** Status yang menghalangi pengajuan sama sekali (BR-PGU-03). */
    public function memblokir(): bool
    {
        return in_array($this->status, [self::STATUS_MELAMPAUI_TAHUN, self::STATUS_DI_LUAR_RKAP], true);
    }

    /** Status yang boleh diajukan tetapi menuntut justifikasi (BR-PGU-02). */
    public function butuhJustifikasi(): bool
    {
        return $this->status === self::STATUS_MELAMPAUI_BULAN;
    }

    /** Terpakai termasuk dokumen yang sedang diperiksa (PDO-PGU-03). */
    public function terpakai(): int
    {
        return $this->terpakai_lain + $this->nilai_dokumen;
    }

    public function sisaSdBulan(): int
    {
        return $this->pagu_sd_bulan - $this->terpakai();
    }
}
