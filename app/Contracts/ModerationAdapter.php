<?php

declare(strict_types=1);

namespace Laraplate\Core\Contracts;

use Illuminate\Database\Eloquent\Model;
use Laraplate\Core\Data\ModerationRequest;
use Laraplate\Core\Models\Modification;

interface ModerationAdapter
{
    /**
     * The model whose pending modifications this adapter can turn into a moderation request.
     *
     * @return class-string<Model>
     */
    public function modelClass(): string;

    public function supports(Modification $modification): bool;

    public function build(Modification $modification): ModerationRequest;
}
