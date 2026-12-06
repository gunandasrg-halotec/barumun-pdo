<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PlantationUnit extends Model
{
    use HasFactory, HasUuids;

    protected $primaryKey = 'id';
    public $incrementing = false;
    protected $keyType = 'string';

    /**
     * Pengecualian BR-PDO-001: unit yang boleh punya lebih dari 1 PDO Bulanan
     * dalam periode (bulan/tahun) yang sama, dan semuanya boleh berstatus final.
     * Unit lain tetap dibatasi 1 PDO Bulanan per bulan.
     */
    public const MULTI_MONTHLY_PDO_UNIT_CODES = ['SS-RPL'];

    /**
     * Unit yang PDO-nya TIDAK ikut ditutup otomatis (pdo:auto-close tanggal 1).
     * PDO unit ini tetap bisa ditutup manual oleh Manajer Keuangan.
     */
    public const AUTO_CLOSE_EXEMPT_UNIT_CODES = ['SS-RPL'];

    protected $fillable = [
        'company_id',
        'estate_id',
        'linked_unit_id',
        'code',
        'name',
        'payroll_estate_external_id',
        'account_code_kas_kebun',
        'is_active',
    ];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /** PDO-KBN-01: kebun tempat unit ini bernaung (dimensi pelaporan). */
    public function estate(): BelongsTo
    {
        return $this->belongsTo(Estate::class);
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function pdoHeaders(): HasMany
    {
        return $this->hasMany(PdoHeader::class);
    }

    /**
     * Unit kedua yang otomatis accessible untuk KERANI/ASISTEN_KEBUN yang
     * terikat ke unit ini — mis. "Sosa Replanting" di-link dari "Sosa".
     */
    public function linkedUnit(): BelongsTo
    {
        return $this->belongsTo(PlantationUnit::class, 'linked_unit_id');
    }

    /** Lihat MULTI_MONTHLY_PDO_UNIT_CODES. */
    public function allowsMultipleMonthlyPdo(): bool
    {
        return in_array($this->code, self::MULTI_MONTHLY_PDO_UNIT_CODES, true);
    }
}
