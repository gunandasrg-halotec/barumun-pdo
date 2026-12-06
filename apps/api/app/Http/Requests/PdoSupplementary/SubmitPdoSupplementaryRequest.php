<?php

namespace App\Http\Requests\PdoSupplementary;

use App\Models\Role;
use Illuminate\Foundation\Http\FormRequest;

class SubmitPdoSupplementaryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->hasRole(Role::KERANI) ?? false;
    }

    public function rules(): array
    {
        return [
            'submission_date' => ['required', 'date'],
            // PDO-PGU-06/BR-PGU-02: alasan per sub-kategori yang melampaui anggaran
            // s.d. bulan. Dikirim sebagai objek {subcategory_id: alasan}; panjang
            // minimumnya diperiksa PdoBudgetCheckService, bukan di sini, supaya
            // pesan galatnya ikut menyebut sub-kategori mana yang kurang.
            'budget_justifications'   => ['sometimes', 'array'],
            'budget_justifications.*' => ['string', 'max:2000'],
        ];
    }
}
