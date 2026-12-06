<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * PDO-KBN-01 — kebun, pengelompok unit untuk pelaporan RKAP.
 *
 * Bukan aturan akses: lihat PDO-KBN-02. Satu-satunya pengaruhnya pada akses
 * adalah `shared_unit_access` (PDO-KBN-03), yang default mati.
 */
class Estate extends Model
{
    use HasFactory, HasUuids;

    protected $primaryKey = 'id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'company_id',
        'code',
        'name',
        'is_active',
        'shared_unit_access',
    ];

    protected function casts(): array
    {
        return [
            'is_active'          => 'boolean',
            'shared_unit_access' => 'boolean',
        ];
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function units(): HasMany
    {
        return $this->hasMany(PlantationUnit::class);
    }
}
