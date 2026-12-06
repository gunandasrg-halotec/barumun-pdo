<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\Estate;
use Illuminate\Database\Eloquent\Factories\Factory;

class EstateFactory extends Factory
{
    protected $model = Estate::class;

    public function definition(): array
    {
        return [
            'company_id'         => Company::factory(),
            'code'               => strtoupper($this->faker->unique()->lexify('???')),
            'name'               => 'Kebun ' . $this->faker->city(),
            'is_active'          => true,
            'shared_unit_access' => false,
        ];
    }
}
