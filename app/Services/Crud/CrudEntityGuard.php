<?php

declare(strict_types=1);

namespace Laraplate\Core\Services\Crud;

use Illuminate\Database\Eloquent\Model;
use Laraplate\Core\Contracts\NotServedByCrud;
use Laraplate\Core\Models\Version;
use Laraplate\Core\Models\VersionEpoch;
use Laraplate\Core\Models\VersionSet;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The one check that keeps a model the generic CRUD does not serve out of every CRUD operation, before any permission
 * is read: the answer is the one of an entity that does not exist, so it says nothing about the table. It holds by
 * table too, so a dynamic entity built on one of those tables is refused as well.
 */
final class CrudEntityGuard
{
    /**
     * The models the generic CRUD does not serve: their tables are refused whatever model reaches them.
     *
     * @var list<class-string<Model&NotServedByCrud>>
     */
    private const array NOT_SERVED = [Version::class, VersionSet::class, VersionEpoch::class];

    /**
     * @throws NotFoundHttpException
     */
    public static function assertServed(Model $model): void
    {
        throw_if(
            $model instanceof NotServedByCrud || in_array($model->getTable(), self::notServedTables(), true),
            new NotFoundHttpException('Entity not found.'),
        );
    }

    /**
     * @return list<string>
     */
    private static function notServedTables(): array
    {
        return array_map(static fn (string $class): string => new $class()->getTable(), self::NOT_SERVED);
    }
}
