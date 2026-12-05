<?php

namespace Database\Factories;

use App\Domains\Organizations\Models\Organization;
use App\Domains\Sales\Models\Customer;
use App\Domains\Sales\Models\Order;
use Illuminate\Database\Eloquent\Factories\Factory;

class OrderFactory extends Factory
{
    protected $model = Order::class;

    public function definition(): array
    {
        return [
            'organization_id' => Organization::factory(),
            'order_number' => 'ORD-' . fake()->unique()->numberBetween(10000, 99999),
            'customer_id' => Customer::factory(),
            'status' => 'pending',
            'total_amount' => fake()->randomFloat(2, 50, 2000),
            'currency' => 'USD',
        ];
    }

    /**
     * An order flagged as having outstanding backordered items.
     */
    public function backordered(): static
    {
        return $this->state(fn () => ['backordered_at' => now()]);
    }
}
