<?php

declare(strict_types=1);

namespace Laraplate\Core\Casts;

interface IParsableRequest
{
    public function parsed(): CrudRequestData;
}
