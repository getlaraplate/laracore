<?php

declare(strict_types=1);

namespace Laraplate\Core\Http\Requests;

use Laraplate\Core\Casts\DetailRequestData;
use Override;

class DetailRequest extends SelectRequest
{
    #[Override]
    public function rules(): array
    {
        $rules = parent::rules();

        foreach (is_array($this->primaryKey) ? $this->primaryKey : [$this->primaryKey] as $key) {
            $rules[$key] = ['required'];
        }

        return $rules;
    }

    #[Override]
    public function parsed(): DetailRequestData
    {
        /** @phpstan-ignore method.notFound */
        return new DetailRequestData($this, $this->resolveMainEntity(), $this->validated(), $this->primaryKey, $this->input('module'));
    }

    #[Override]
    protected function prepareForValidation(): void
    {
        parent::prepareForValidation();

        $to_merge = [
            'filters' => [],
        ];

        foreach (is_array($this->primaryKey) ? $this->primaryKey : [$this->primaryKey] as $key) {
            $to_merge['filters'][] = ['property' => $key, 'value' => $this->{$key}];
        }

        /** @phpstan-ignore method.notFound */
        $this->merge($to_merge);
    }
}
