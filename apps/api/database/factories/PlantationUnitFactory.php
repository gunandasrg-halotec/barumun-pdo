<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\Estate;
use App\Models\PlantationUnit;
use Illuminate\Database\Eloquent\Factories\Factory;

class PlantationUnitFactory extends Factory
{
    protected $model = PlantationUnit::class;

    public function definition(): array
    {
        return [
            'company_id' => Company::factory(),
            // PDO-KBN-01: setiap unit wajib berada di satu kebun (K-38). Uji yang
            // tidak peduli kebun tetap mendapat satu, di perusahaan yang sama.
            'estate_id'  => fn (array $atribut) => Estate::factory()->create([
                'company_id' => $atribut['company_id'],
            ])->id,
            'code'       => strtoupper($this->faker->unique()->lexify('??')),
            'name'       => 'Kebun ' . $this->faker->city(),
            'is_active'  => true,
        ];
    }
}
