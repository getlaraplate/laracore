<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Overrides;

use Illuminate\Foundation\Http\FormRequest;

abstract class AbstractModuleDocFormRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, string>
     */
    public function rules(): array
    {
        return ['id' => 'required'];
    }
}
