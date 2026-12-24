<?php

declare(strict_types=1);

namespace Laraplate\Core\Console\Concerns;

use Illuminate\Support\Facades\Validator;

trait HasCommandUtils
{
    private function validationCallback(string $attribute, string $value, array $validations): ?string
    {
        if (! array_key_exists($attribute, $validations)) {
            return null;
        }

        $validator = Validator::make([$attribute => $value], array_filter($validations, fn ($k): bool => $k === $attribute, ARRAY_FILTER_USE_KEY))->stopOnFirstFailure(true);

        if (! $validator->passes()) {
            return $validator->messages()->first();
        }

        return null;
    }
}
