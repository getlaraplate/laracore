<?php

declare(strict_types=1);

namespace Laraplate\Core\Models\Concerns;

/**
 * Denies the generic CRUD write operations, except "withdraw": taking back a pending request writes nothing on the
 * record, and a model that must refuse it too adds it to the list. Use on models that may only be mutated
 * through their owning service. Implement {@see \Laraplate\Core\Contracts\RestrictsCrudWrites}.
 */
trait DeniesGenericCrudWrites
{
    /**
     * @return list<string>
     */
    public function deniedCrudWrites(): array
    {
        return ['insert', 'update', 'delete', 'forceDelete', 'restore', 'approve', 'disapprove', 'lock', 'unlock'];
    }
}
