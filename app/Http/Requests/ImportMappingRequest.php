<?php

declare(strict_types=1);

namespace Laraplate\Core\Http\Requests;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Http\FormRequest;
use Laraplate\Core\Import\Support\ImportAuthorization;
use Laraplate\Core\Models\ImportSession;
use Laraplate\Core\Models\User;

/**
 * Saves the column mapping for an import session: an object of target field name →
 * source column header. The controller further checks that every required field of
 * the target entity is mapped before the import can run.
 */
final class ImportMappingRequest extends FormRequest
{
    /**
     * @throws AuthorizationException
     */
    public function authorize(ImportAuthorization $authorization): bool
    {
        $person = $this->user();
        $session = $this->route('import');

        if (! $person instanceof User || ! $session instanceof ImportSession) {
            return false;
        }

        $authorization->ensureMayImport($person, $session->entity_key);

        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'mapping' => ['required', 'array', 'min:1'],
            'mapping.*' => ['nullable', 'string'],
        ];
    }
}
