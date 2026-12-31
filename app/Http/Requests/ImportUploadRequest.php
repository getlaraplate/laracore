<?php

declare(strict_types=1);

namespace Laraplate\Core\Http\Requests;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Laraplate\Core\Import\Enums\ImportSourceFormat;
use Laraplate\Core\Import\Support\EntityImporterRegistry;
use Laraplate\Core\Import\Support\ImportAuthorization;
use Laraplate\Core\Models\User;

/**
 * Starts a bulk import: an uploaded file and the target entity to import it into.
 * The entity must be one registered in the {@see EntityImporterRegistry}, and the
 * file extension must be a supported source format.
 */
final class ImportUploadRequest extends FormRequest
{
    /**
     * An entity the person may not import and one that is not registered get the same answer; only a superadmin, who may
     * import them all, is told that the key names none.
     *
     * @throws AuthorizationException
     */
    public function authorize(ImportAuthorization $authorization): bool
    {
        $person = $this->user();

        if (! $person instanceof User) {
            return false;
        }

        $entity_key = $this->input('entity_key');

        if (is_string($entity_key) && $entity_key !== '') {
            $authorization->ensureMayImport($person, $entity_key);
        }

        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'file' => ['required', 'file', 'mimes:' . implode(',', ImportSourceFormat::values()) . ',txt', 'max:51200'],
            'entity_key' => ['required', 'string', Rule::in(array_keys(app(EntityImporterRegistry::class)->all()))],
            'options' => ['sometimes', 'array'],
            'options.delimiter' => ['sometimes', 'string', 'size:1'],
        ];
    }
}
