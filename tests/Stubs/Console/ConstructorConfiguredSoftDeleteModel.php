<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Console;

use Illuminate\Database\Eloquent\Model;

final class ConstructorConfiguredSoftDeleteModel extends Model
{
    public function __construct(array $attributes = [])
    {
        parent::__construct($attributes);

        $this->setConnection('soft_delete_constructor_connection');
        $this->setTable('soft_delete_constructor_table');
    }
}
