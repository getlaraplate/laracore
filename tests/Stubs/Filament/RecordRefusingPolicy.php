<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Filament;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;

/**
 * A policy that answers about the record: what the permission of the table grants, it may still refuse.
 */
final class RecordRefusingPolicy
{
    public const string FOR_GOOD_ONLY = 'deleted_for_good_only';

    public function viewAny(Authenticatable $user): bool
    {
        return true;
    }

    public function view(Authenticatable $user, Model $record): bool
    {
        return false;
    }

    public function update(Authenticatable $user, Model $record): bool
    {
        return false;
    }

    public function restoreAny(Authenticatable $user): bool
    {
        return true;
    }

    public function restore(Authenticatable $user, Model $record): bool
    {
        return false;
    }

    public function forceDeleteAny(Authenticatable $user): bool
    {
        return true;
    }

    public function forceDelete(Authenticatable $user, Model $record): bool
    {
        return $record->getAttribute('name') === self::FOR_GOOD_ONLY;
    }
}
