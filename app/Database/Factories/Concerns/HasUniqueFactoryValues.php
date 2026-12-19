<?php

declare(strict_types=1);

namespace Laraplate\Core\Database\Factories\Concerns;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

trait HasUniqueFactoryValues
{
    protected int $maxAttempts = 10;

    /**
     * Generate a unique value using faker with database fallback.
     *
     * @param  callable  $fakerCall  The faker callable(e.g., fn() => fake()->unique()->email())
     * @param  callable(): string  $fakerCall  Produces one candidate value per call
     * @param  class-string<Model>|null  $modelClass  The model class to check uniqueness against
     * @param  string|null  $column  The column to check for uniqueness
     * @param  int  $maxAttempts  Maximum attempts before using fallback
     */
    protected function uniqueValue(
        callable $fakerCall,
        ?string $modelClass = null,
        ?string $column = null,
        ?int $maxAttempts = null,
    ): string {
        $maxAttempts ??= $this->maxAttempts;

        $attempting_values = [];

        for ($i = 0; $i < $maxAttempts; $i++) {
            $attempting_values[] = $fakerCall();
        }

        $attempting_values = array_unique($attempting_values);

        $attempts = count($attempting_values);

        while ($attempts <= $maxAttempts) {
            $available = $maxAttempts - $attempts;
            array_push($attempting_values, ...$this->generateFallbackValues($available, $fakerCall));
            $attempts += $available;

            // If model and column are provided, verify database uniqueness (skip when DB not ready, e.g. test bootstrap)
            if ($modelClass && $column) {
                try {
                    $resolver = $modelClass::getConnectionResolver();

                    if ($resolver === null) {
                        break;
                    }
                    $already_existing_values = $modelClass::query()->whereIn($column, $attempting_values)->select($column)->pluck($column)->unique()->toArray();
                    $attempting_values = array_diff($attempting_values, $already_existing_values);
                } catch (Throwable) {
                    break;
                }

                if (count($attempting_values) > 0) {
                    break;
                }
                throw_if($attempts >= $maxAttempts, RuntimeException::class, 'Failed to generate a unique value after ' . $maxAttempts . ' attempts');
            } else {
                break;
            }
        }

        $value = head($attempting_values);

        // The loop above always pushes at least one candidate, so an empty list here
        // would mean every one of them collided and was diffed away.
        throw_unless(is_string($value), RuntimeException::class, 'Failed to generate a unique value after ' . $maxAttempts . ' attempts');

        return $value;
    }

    /**
     * Generate a unique slug from a name.
     *
     * @param  string  $name  The base name
     * @param  class-string<Model>|null  $modelClass  The model class to check uniqueness
     * @param  string  $column  The slug column name
     */
    protected function uniqueSlug(
        string $name,
        ?string $modelClass = null,
        string $column = 'slug',
        ?int $maxAttempts = null,
    ): string {
        return $this->uniqueValue(
            static fn () => Str::slug($name),
            $modelClass,
            $column,
            $maxAttempts,
        );
    }

    /**
     * Generate a unique email.
     *
     * @param  class-string<Model>|null  $modelClass  The model class to check uniqueness
     * @param  callable|null  $fakerCall  The faker callable(e.g., fn() => fake()->unique()->email())
     * @param  string|null  $column  The column to check for uniqueness
     */
    protected function uniqueEmail(?string $modelClass = null, ?callable $fakerCall = null, ?string $column = 'email', ?int $maxAttempts = null): string
    {
        return $this->uniqueValue(
            $fakerCall ?? static fn () => fake()->unique()->email(),
            $modelClass,
            $column,
            $maxAttempts,
        );
    }

    /**
     * Generate a unique phone number.
     *
     * @param  class-string<Model>|null  $modelClass  The model class to check uniqueness
     */
    protected function uniquePhoneNumber(?string $modelClass = null, ?int $maxAttempts = null): string
    {
        return $this->uniqueValue(
            static fn () => fake()->unique()->phoneNumber(),
            $modelClass,
            'phone',
            $maxAttempts,
        );
    }

    /**
     * Generate a unique URL.
     *
     * @param  class-string<Model>|null  $modelClass  The model class to check uniqueness
     */
    protected function uniqueUrl(?string $modelClass = null, ?int $maxAttempts = null): string
    {
        return $this->uniqueValue(
            static fn () => fake()->unique()->url(),
            $modelClass,
            'url',
            $maxAttempts,
        );
    }

    /**
     * @param  callable(): string  $fakerCall
     * @return list<string>
     */
    private function generateFallbackValues(int $total, callable $fakerCall): array
    {
        $fallback_values = [];

        for ($i = 0; $i < $total; $i++) {
            $fallback_values[] = $this->generateFallbackValue($fakerCall);
        }

        return $fallback_values;
    }

    /**
     * Generate a fallback value when unique() is exhausted.
     *
     * @param  callable  $fakerCall  The original faker callable
     */
    /**
     * @param  callable(): string  $fakerCall
     */
    private function generateFallbackValue(callable $fakerCall): string
    {
        $timestamp = now()->timestamp;
        $random = fake()->numberBetween(1000, 9999);
        $unique_id = uniqid('', true);

        // Try to get a base value from faker without unique
        try {
            // Remove unique() from the callable if possible
            $base_value = $fakerCall();

            // If it's an email-like value, extract the base
            if (str_contains((string) $base_value, '@')) {
                [$local, $domain] = explode('@', (string) $base_value, 2);

                return "{$local}_{$unique_id}@{$domain}";
            }

            return "{$base_value}_{$unique_id}";
        } catch (Throwable) {
            // Ultimate fallback
            return "generated_{$timestamp}_{$random}_{$unique_id}";
        }
    }
}
