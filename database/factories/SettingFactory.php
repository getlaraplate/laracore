<?php

declare(strict_types=1);

namespace Laraplate\Core\Database\Factories;

use Faker\Extension\ExtensionNotFound;
use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;
use Laraplate\Core\Casts\SettingTypeEnum;
use Laraplate\Core\Database\Factories\Concerns\HasUniqueFactoryValues;
use Laraplate\Core\Models\Setting;
use Override;

/**
 * @extends Factory<Setting>
 */
final class SettingFactory extends Factory
{
    use HasUniqueFactoryValues;

    /**
     * The name of the factory's corresponding model.
     *
     * @var class-string<Setting>
     */
    protected $model = Setting::class;

    /**
     * @throws BindingResolutionException
     * @throws ExtensionNotFound
     */
    #[Override]
    public function definition(): array
    {
        $type = fake()->randomElement(SettingTypeEnum::cases());

        return [
            // Microseconds, as an integer: the name column is unique and fake()->word()
            // alone collides. Not `microtime(true)` as-is — its decimal point would make
            // the name read as dot-notation, which DatabaseConfigOverlay treats as a
            // config overlay candidate. And not randomNumber(10, true), which cannot work
            // at all: ten strict digits exceed mt_getrandmax().
            'name' => fake()->word() . '-' . (int) (microtime(true) * 1_000_000),
            'value' => match ($type) {
                SettingTypeEnum::Boolean => fake()->boolean(),
                SettingTypeEnum::Integer => fake()->randomNumber(),
                SettingTypeEnum::Float => fake()->randomFloat(),
                SettingTypeEnum::Json => [],
                SettingTypeEnum::Date => new Carbon(fake()->dateTime()),
                default => fake()->text(),
            },
            'encrypted' => fake()->boolean(),
            'choices' => $type === SettingTypeEnum::Json ? fake()->words() : null,
            'type' => $type->value,
            'group_name' => fake()->word(),
            'description' => fake()->text(),
        ];
    }

    /**
     * Skip validation and bypass the HasApprovals save interception so the model is written to the database.
     * Use in tests (and console seeders) where a real row is required.
     */
    public function persistedWithoutApprovalCapture(): static
    {
        return $this->afterMaking(function (Setting $model): void {
            $model->setSkipValidation(true);
            $model->setForcedApprovalUpdate(true);
        });
    }
}
