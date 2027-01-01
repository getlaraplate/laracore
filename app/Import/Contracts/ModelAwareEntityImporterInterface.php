<?php

declare(strict_types=1);

namespace Laraplate\Core\Import\Contracts;

use Illuminate\Database\Eloquent\Model;
use Laraplate\Core\Import\Support\ImportTargetResolver;

/**
 * An importer that names the model it writes. An import asks `insert` and `update` on the table of that model.
 *
 * An importer that does not implement it is matched by its name ({@see ImportTargetResolver}); when the name matches no
 * model, only a superadmin may use it.
 */
interface ModelAwareEntityImporterInterface extends EntityImporterInterface
{
    /**
     * The model a row creates or updates.
     *
     * @return class-string<Model>
     */
    public function targetModel(): string;
}
