<?php

declare(strict_types=1);

namespace Laraplate\Core\Filament\Utils;

use Filament\Resources\Pages\EditRecord;
use Filament\Resources\RelationManagers\RelationGroup;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Resources\RelationManagers\RelationManagerConfiguration;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\Locked;
use Override;

/**
 * Makes the page of a deleted record one to look at: its header actions restore it or delete it for good, nothing
 * else is written from it.
 *
 * The answer comes from the record as the server has just loaded it, never from a property the browser can set. A
 * save is refused before the form is read. Once the record is restored the same page goes on as the page of a live one.
 *
 * It comes with {@see HasCloseOrCancelFormAction}, so every create and edit page has it. It closes what Filament writes: an
 * action a page or its form adds by itself must ask for the record.
 *
 * @phpstan-require-extends \Filament\Resources\Pages\Page
 */
trait KeepsDeletedRecordsReadOnly
{
    use ReportsLockRefusal;
    use ShowsModelValidation;

    /**
     * Told to the relation managers of the page once its record is restored, see {@see IsReadOnlyForDeletedOwner}.
     */
    private const string DELETED_RECORD_RESTORED = 'deleted-record-restored';

    /**
     * What the page last showed, kept from one request to the next to notice that the record is no longer deleted. It
     * opens nothing: whether the record is deleted is always asked to the record.
     */
    #[Locked]
    public bool $page_showed_deleted_record = false;

    #[Override]
    public function defaultForm(Schema $schema): Schema
    {
        return parent::defaultForm($schema)->disabled(fn (): bool => $this->showsDeletedRecord());
    }

    /**
     * A relation manager that does not say it is read-only for a deleted owner is left out until the restore.
     */
    public function bootedKeepsDeletedRecordsReadOnly(): void
    {
        $this->goOnAsLiveAfterRestore();

        if ($this->page_showed_deleted_record && $this instanceof EditRecord) {
            $this->cachedRelationManagers = array_filter($this->getRelationManagers(), self::isReadOnlyForDeletedOwner(...));
        }
    }

    public function renderingKeepsDeletedRecordsReadOnly(): void
    {
        $this->goOnAsLiveAfterRestore();
    }

    protected function showsDeletedRecord(): bool
    {
        $record = $this->record ?? null;

        return $record instanceof Model && method_exists($record, 'trashed') && $record->trashed();
    }

    /**
     * `beforeValidate` is the first thing a save does, whatever part of the form it saves.
     */
    #[Override]
    protected function callHook(string $hook): void
    {
        abort_if($hook === 'beforeValidate' && $this->showsDeletedRecord(), 403);

        parent::callHook($hook);
    }

    /**
     * @param  class-string<RelationManager>|RelationGroup|RelationManagerConfiguration  $manager
     */
    private static function isReadOnlyForDeletedOwner(string|RelationGroup|RelationManagerConfiguration $manager): bool
    {
        if ($manager instanceof RelationGroup) {
            return array_all($manager->getManagers(), self::isReadOnlyForDeletedOwner(...));
        }

        $class = $manager instanceof RelationManagerConfiguration ? $manager->relationManager : $manager;

        return in_array(IsReadOnlyForDeletedOwner::class, class_uses_recursive($class), true);
    }

    /**
     * Restored from the page, or by somebody else since the last request: the form still holds the values of the deleted
     * record. Filled again it carries the current ones with their lock version, and takes the lease of a page opened for
     * editing. It runs before the changes and the calls of the request, so a save starts from the current values.
     */
    private function goOnAsLiveAfterRestore(): void
    {
        $showed_deleted_record = $this->page_showed_deleted_record;
        $this->page_showed_deleted_record = $this->showsDeletedRecord();

        if (! $this instanceof EditRecord || ! $showed_deleted_record || $this->page_showed_deleted_record || ! $this->getRecord()->exists) {
            return;
        }

        // Both were built for the deleted record: without some relation managers, and without a save button.
        $this->cachedRelationManagers = null;
        unset($this->cachedSchemas['content']);
        $this->fillForm();
        $this->rememberData();
        $this->dispatch(self::DELETED_RECORD_RESTORED);
    }
}
