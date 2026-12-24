<?php

declare(strict_types=1);

namespace Laraplate\Core\Actions\Fortify;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Laravel\Fortify\Contracts\CreatesNewUsers;
use Override;

final class CreateNewUser implements CreatesNewUsers
{
    use PasswordValidationRules;

    /**
     * Validate and create a newly registered user.
     *
     * {@inheritdoc}
     */
    #[Override]
    public function create(array $input): \Illuminate\Database\Eloquent\Model
    {
        $user_class = user_class();
        Validator::make($input, [
            'name' => ['required', 'string', 'max:255'],
            'email' => [
                'required',
                'string',
                'email',
                'max:255',
                Rule::unique($user_class),
            ],
            'password' => $this->passwordRules(),
        ])->validate();

        return $user_class::query()->create([
            'name' => $input['name'],
            'username' => $input['username'] ?? null,
            'email' => $input['email'],
            'password' => $input['password'],
        ]);
    }
}
