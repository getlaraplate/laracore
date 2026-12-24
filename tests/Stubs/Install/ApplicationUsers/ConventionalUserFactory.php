<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Install\ApplicationUsers;

use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * The factory Laravel's naming gives for {@see ConventionalUser} once a test points the naming at this folder.
 *
 * @extends Factory<ConventionalUser>
 */
final class ConventionalUserFactory extends Factory
{
    protected $model = ConventionalUser::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => 'Made by the conventional factory',
            'email' => 'conventional-factory@example.test',
        ];
    }
}
