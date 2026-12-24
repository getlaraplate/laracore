<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Install\ApplicationUsers;

use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * The factory {@see PropertyFactoryUser} names with its `$factory` property.
 *
 * @extends Factory<PropertyFactoryUser>
 */
final class PropertyUserFactory extends Factory
{
    protected $model = PropertyFactoryUser::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => 'Made by the property factory',
            'email' => 'property-factory@example.test',
        ];
    }
}
