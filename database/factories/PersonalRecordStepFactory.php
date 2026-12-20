<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Activity;
use App\Models\PersonalRecordStep;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PersonalRecordStep>
 */
class PersonalRecordStepFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'category' => '5km',
            'value_sec' => fake()->randomFloat(2, 1500, 2400),
            'activity_id' => null,
            'set_at' => fake()->dateTimeBetween('-1 year', 'now'),
        ];
    }

    public function forActivity(Activity $activity): static
    {
        return $this->state(fn (): array => [
            'activity_id' => $activity->id,
            'user_id' => $activity->user_id,
        ]);
    }
}
