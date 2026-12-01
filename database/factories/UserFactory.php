<?php

namespace Database\Factories;

use App\Models\JoinedRoom;
use App\Models\MessageRoom;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends \Illuminate\Database\Eloquent\Factories\Factory<\App\Models\User>
 */
class UserFactory extends Factory
{
    public function definition(): array
    {
        return [
            'role' => User::ROLE_INVITEE,
            'display_name' => fake()->name(),
            'note' => fake()->word(),
            'current_room_id' => null,
        ];
    }

    public function owner(): static
    {
        return $this->state(fn () => [
            'role' => User::ROLE_OWNER,
            'email' => fake()->safeEmail(),
            'note' => null,
        ]);
    }

    /** 已加入這幾間房,照給的順序(決策 13vsz-2a) */
    public function joined(MessageRoom ...$rooms): static
    {
        return $this->afterCreating(function (User $user) use ($rooms) {
            foreach ($rooms as $room) {
                JoinedRoom::join($user->id, $room->id);
            }
        });
    }
}
