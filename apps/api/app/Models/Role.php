<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Role extends Model
{
    use HasFactory, HasUuids;

    public $timestamps = false;
    protected $primaryKey = 'id';
    public $incrementing = false;
    protected $keyType = 'string';

    const CREATED_AT = 'created_at';
    const UPDATED_AT = null;

    protected $fillable = ['name', 'code', 'description'];

    // Konstanta kode role untuk dipakai di seluruh aplikasi
    const ADMIN               = 'ADMIN';
    const KERANI              = 'KERANI';
    const ASISTEN_KEBUN       = 'ASISTEN_KEBUN';
    const MANAJER_KEBUN       = 'MANAJER_KEBUN';
    const MANAJER_KEUANGAN    = 'MANAJER_KEUANGAN';
    const STAFF_KEUANGAN      = 'STAFF_KEUANGAN';
    const DIREKTUR_KEUANGAN   = 'DIREKTUR_KEUANGAN';
    const STAFF_PURCHASING    = 'STAFF_PURCHASING';

    // Akun server MCP: hanya baca, lintas unit (PDO-ROL-02).
    const INTEGRASI_RKAP      = 'INTEGRASI_RKAP';

    // PDO-ROL-01: penyetuju RKAP. Di PDO hanya baca seluruh unit dan tidak
    // masuk rantai persetujuan PDO; ada agar yang bersangkutan dapat login
    // ke RKAP memakai akun PDO (PRD RKAP §4, K-15).
    const DIREKTUR_OPERASIONAL = 'DIREKTUR_OPERASIONAL';

    // Role yang approval PDO
    const APPROVER_ROLES = [
        self::ASISTEN_KEBUN,
        self::MANAJER_KEBUN,
        self::MANAJER_KEUANGAN,
        self::DIREKTUR_KEUANGAN,
    ];

    // Role yang tidak terikat ke satu unit (HO / lintas unit)
    const CROSS_UNIT_ROLES = [
        self::ADMIN,
        self::MANAJER_KEBUN,
        self::MANAJER_KEUANGAN,
        self::STAFF_KEUANGAN,
        self::DIREKTUR_KEUANGAN,
        self::STAFF_PURCHASING,
        self::DIREKTUR_OPERASIONAL,
        self::INTEGRASI_RKAP,
    ];

    /**
     * PDO-ROL-01/02: peran yang di PDO hanya boleh membaca. Tidak muncul sebagai
     * pilihan penyetuju, tidak menerima notifikasi WA, dan setiap permintaan
     * tulis ditolak 403 oleh EnsureReadOnlyRole.
     */
    const READ_ONLY_ROLES = [
        self::DIREKTUR_OPERASIONAL,
        self::INTEGRASI_RKAP,
    ];

    /**
     * PDO-ROL-02: peran yang boleh memanggil /v1/integration/*.
     * ADMIN tetap diizinkan selama instans MCP produksi masih memakai akun ADMIN
     * (peralihan PDO-ROL-03).
     */
    const INTEGRATION_READER_ROLES = [
        self::INTEGRASI_RKAP,
        self::ADMIN,
        self::MANAJER_KEUANGAN,
        self::DIREKTUR_KEUANGAN,
        self::DIREKTUR_OPERASIONAL,
    ];

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }
}
