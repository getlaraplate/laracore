<?php

declare(strict_types=1);

namespace Modules\Core\Services\Crud;

use Illuminate\Database\Eloquent\Model;
use Modules\Core\Contracts\NotServedByCrud;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The one check that keeps a model the generic CRUD does not serve out of every CRUD operation, before any permission
 * is read: the answer is the one of an entity that does not exist, so it says nothing about the table.
 */
final class CrudEntityGuard
{
    /**
     * @throws NotFoundHttpException
     */
    public static function assertServed(Model $model): void
    {
        throw_if($model instanceof NotServedByCrud, new NotFoundHttpException('Entity not found.'));
    }
}
