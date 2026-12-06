<?php

namespace App\Http\Requests\Integration;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * PDO-API-04 — parameter `GET /v1/integration/budget-usage`.
 *
 * Semua parameter wajib; tidak ada default. Klien MCP mengirim array sebagai
 * `units[]` berulang dan boolean sebagai `1`/`0` (PDO-API-U-02), jadi aturan di
 * sini ditulis untuk bentuk itu, bukan untuk JSON body.
 */
class BudgetUsageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string,mixed> */
    public function rules(): array
    {
        return [
            'year'       => ['required', 'integer', 'between:1900,9999'],
            // Batas 100 unit menjaga agar satu panggilan tidak menarik seluruh
            // riwayat perusahaan sekaligus; PDO sendiri hanya punya segelintir unit.
            'units'      => ['required', 'array', 'min:1', 'max:100'],
            'units.*'    => ['uuid'],
            'month_from' => ['required', 'integer', 'between:1,12'],
            'month_to'   => ['required', 'integer', 'between:1,12'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $dari = $this->input('month_from');
            $sampai = $this->input('month_to');

            if (is_numeric($dari) && is_numeric($sampai) && (int) $sampai < (int) $dari) {
                $validator->errors()->add('month_to', 'month_to harus lebih besar atau sama dengan month_from.');
            }
        });
    }

    /** @return array<string,string> */
    public function attributes(): array
    {
        return [
            'units'   => 'daftar unit',
            'units.*' => 'id unit',
        ];
    }
}
