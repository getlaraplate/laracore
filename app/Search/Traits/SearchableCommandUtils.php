<?php

declare(strict_types=1);

namespace Laraplate\Core\Search\Traits;

use Laraplate\Core\Console\Concerns\HasCommandModelResolution;

trait SearchableCommandUtils
{
    use HasCommandModelResolution {
        getModelClass as getModelClassFromTrait;
    }

    private function getModelClass(): string|false
    {
        $model = $this->getModelClassFromTrait('model', filter: static fn ($model) => class_uses_trait($model, Searchable::class));

        if (! $model) {
            return false;
        }

        if (! class_uses_trait($model, Searchable::class)) {
            $this->error('Model does not use Searchable trait');

            return false;
        }

        $this->input->setArgument('model', $model);

        return $model;
    }
}
