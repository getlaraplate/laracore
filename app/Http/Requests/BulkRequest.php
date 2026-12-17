<?php

declare(strict_types=1);

namespace Modules\Core\Http\Requests;

use Illuminate\Validation\Rule;
use Modules\Core\Casts\BulkRequestData;
use Modules\Core\Support\CrudReadCaps;
use Override;

/**
 * One operation over many records of an entity (spec 2026-12-14-bulk-operations-with-per-record-outcome-design.md).
 */
final class BulkRequest extends CrudRequest
{
    /**
     * @var list<string>
     */
    public const array OPERATIONS = ['update', 'activate', 'inactivate', 'delete'];

    /**
     * @return array<string, mixed>
     */
    #[Override]
    public function rules(): array
    {
        // A whole number written as one: `integer` alone lets `true`, `5.0` and " 5" through.
        $key_rules = $this->model?->getKeyType() === 'int' ? ['integer', 'regex:/^-?\d+$/'] : ['string'];

        return [
            ...parent::rules(),
            'operation' => ['required', 'string', Rule::in(self::OPERATIONS)],
            'ids' => ['required', 'array', 'min:1', 'max:' . CrudReadCaps::bulkIds()],
            'ids.*' => ['required', ...$key_rules],
            'changes' => ['required_if:operation,update', 'array'],
        ];
    }

    #[Override]
    public function parsed(): BulkRequestData
    {
        return new BulkRequestData($this, $this->resolveMainEntity(), $this->safe()->all(), $this->primaryKey, $this->resolveModule());
    }
}
