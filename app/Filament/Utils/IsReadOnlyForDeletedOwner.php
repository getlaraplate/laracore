<?php

declare(strict_types=1);

namespace Laraplate\Core\Filament\Utils;

use Livewire\Attributes\On;
use Override;

/**
 * Makes a relation manager read-only while its owner is deleted, on the page of a deleted record.
 *
 * Filament's own actions follow {@see isReadOnly()}. An action built with `Action::make()` does not: it must be
 * visible only when the manager is not read-only. Without this trait the page of a deleted record leaves the manager
 * out, see {@see KeepsDeletedRecordsReadOnly}.
 *
 * @phpstan-require-extends \Filament\Resources\RelationManagers\RelationManager
 */
trait IsReadOnlyForDeletedOwner
{
    #[Override]
    public function isReadOnly(): bool
    {
        $owner = $this->getOwnerRecord();

        return (method_exists($owner, 'trashed') && $owner->trashed()) || parent::isReadOnly();
    }

    /**
     * Nothing to do but draw the manager again: the request loads the owner anew.
     */
    #[On('deleted-record-restored')]
    public function drawAgainAfterRestore(): void {}
}
