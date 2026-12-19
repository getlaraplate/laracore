<?php

declare(strict_types=1);

namespace Laraplate\Core\Http\Requests;

use Illuminate\Foundation\Auth\User;
use Illuminate\Foundation\Http\FormRequest;
use Lab404\Impersonate\Impersonate;
use Laraplate\Core\Enums\CoreTables;

/**
 * @property int $user
 */
final class ImpersonationRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        /** @var User|null $user */
        $user = auth()->user();

        return $user && class_uses_trait($user, Impersonate::class) && $user->canImpersonate();
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array|string>
     */
    public function rules(): array
    {
        return [
            'user' => ['required', 'number', 'exists:' . CoreTables::Users->value . ',id'],
        ];
    }
}
