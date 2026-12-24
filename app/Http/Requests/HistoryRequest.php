<?php

declare(strict_types=1);

namespace Laraplate\Core\Http\Requests;

use Laraplate\Core\Casts\HistoryRequestData;
use Laraplate\Core\Support\CrudReadCaps;
use Override;

/**
 * @property ?int $limit
 */
final class HistoryRequest extends DetailRequest
{
    #[Override]
    public function rules(): array
    {
        return parent::rules() + [
            'limit' => ['integer', 'min:1', 'max:' . CrudReadCaps::history(), 'nullable'],
        ];
    }

    #[Override]
    public function parsed(): HistoryRequestData
    {
        /** @phpstan-ignore method.notFound */
        return new HistoryRequestData($this, $this->resolveMainEntity(), $this->validated(), $this->primaryKey, $this->input('module'));
    }
}
