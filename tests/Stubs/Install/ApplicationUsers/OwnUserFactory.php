<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Install\ApplicationUsers;

use Illuminate\Database\Eloquent\Factories\Factory;
use Laraplate\Core\Models\User;

/**
 * The application's own user factory, with defaults Core's factory never produces.
 *
 * @extends Factory<User>
 */
final class OwnUserFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => 'Made by the application factory',
            'email' => 'application-factory@example.test',
        ];
    }
}
