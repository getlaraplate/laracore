<?php

declare(strict_types=1);

namespace Laraplate\Core\Filament\Pages;

use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Auth;
use Laraplate\Core\Enums\VersionChangeType;
use Laraplate\Core\Models\User;
use Laraplate\Core\Models\Version;
use Laraplate\Core\Versioning\Exceptions\RecoveryRefusedException;
use Laraplate\Core\Versioning\HardDeleteRecovery;
use Override;
use UnitEnum;

/**
 * The records deleted for good whose snapshot has not expired yet, and the action that recovers one (D29). Open to
 * superadmins only: bringing back a record deleted for good is a rescue, not an everyday action (D63). Each row is the
 * root `deleted` row of a snapshot set.
 */
final class DeletedRecords extends Page implements HasTable
{
    use InteractsWithTable {
        getTableRecordKey as private tableRecordKeyOfTrait;
        resolveTableRecord as private resolveTableRecordOfTrait;
    }

    /**
     * The fields tried, in order, for a summary of the record.
     */
    private const array SUMMARY_FIELDS = ['title', 'name', 'code', 'slug', 'email'];

    #[Override]
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArchiveBoxXMark;

    #[Override]
    protected static string|UnitEnum|null $navigationGroup = 'app.navigation.core';

    #[Override]
    protected static ?string $slug = 'deleted-records';

    #[Override]
    protected string $view = 'core::filament.pages.deleted-records';

    #[Override]
    public static function canAccess(): bool
    {
        $user = Auth::user();

        return $user instanceof User && $user->isSuperAdmin();
    }

    #[Override]
    public static function getNavigationLabel(): string
    {
        return (string) __('app.pages.deletedRecords');
    }

    #[Override]
    public function getTitle(): string
    {
        return (string) __('app.pages.deletedRecords');
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => self::rootRows()->with('versionSet'))
            ->defaultSort('created_at', 'desc')
            ->columns([
                TextColumn::make('versionable_type')
                    ->label(__('app.deletedRecords.entity'))
                    ->formatStateUsing(static fn (string $state): string => class_basename(Relation::getMorphedModel($state) ?? $state)),
                TextColumn::make('versionable_id')
                    ->label(__('app.deletedRecords.key')),
                TextColumn::make('summary')
                    ->label(__('app.deletedRecords.summary'))
                    ->state(static fn (Version $record): string => self::summaryOf($record)),
                TextColumn::make('user_id')
                    ->label(__('app.deletedRecords.deletedBy')),
                TextColumn::make('versionSet.reason')
                    ->label(__('app.deletedRecords.reason')),
                TextColumn::make('created_at')
                    ->label(__('app.deletedRecords.deletedAt'))
                    ->dateTime()
                    ->sortable(),
                TextColumn::make('expires_at')
                    ->label(__('app.deletedRecords.expiresAt'))
                    ->state(static fn (Version $record): ?CarbonImmutable => $record->expires_at)
                    ->dateTime()
                    ->placeholder(__('app.deletedRecords.never')),
            ])
            ->filters([
                SelectFilter::make('versionable_type')
                    ->label(__('app.deletedRecords.entity'))
                    ->options(static fn (): array => self::entityOptions()),
            ])
            ->recordActions([
                Action::make('recover')
                    ->label(__('app.deletedRecords.recover'))
                    ->icon(Heroicon::OutlinedArrowUturnLeft)
                    ->requiresConfirmation()
                    ->modalDescription(__('app.deletedRecords.recoverWarning'))
                    ->action(static function (Version $record): void {
                        self::recover($record);
                    }),
            ]);
    }

    /**
     * A row is keyed by the record it stands for, not by its own id: when the purge removes the snapshot while the
     * page is open, the action still finds a row to act on, and the recovery answers that nothing is left.
     */
    public function getTableRecordKey(Model|array $record): string
    {
        if ($record instanceof Version) {
            return $record->getAttribute('versionable_type') . '|' . $record->getAttribute('versionable_id');
        }

        return $this->tableRecordKeyOfTrait($record);
    }

    protected function resolveTableRecord(?string $key): Model|array|null
    {
        if ($key === null || ! str_contains($key, '|')) {
            return $this->resolveTableRecordOfTrait($key);
        }

        [$type, $id] = explode('|', $key, 2);

        return self::rootRows()->where('versionable_type', $type)->where('versionable_id', $id)->latest('id')->first()
            ?? new Version()->forceFill(['versionable_type' => $type, 'versionable_id' => $id]);
    }

    /**
     * The root `deleted` row of every snapshot set, without loading the deleted record it points at.
     *
     * @return Builder<Version>
     */
    private static function rootRows(): Builder
    {
        return Version::query()
            ->without('versionable')
            ->where('change_type', VersionChangeType::Deleted->value)
            ->whereNull('relation_path');
    }

    /**
     * Recovers the record and tells the superadmin how it went: a refusal names its reason and writes nothing.
     */
    private static function recover(Version $record): void
    {
        $type = (string) $record->getAttribute('versionable_type');

        /** @var class-string<Model> $class */
        $class = Relation::getMorphedModel($type) ?? $type;
        $key = $record->getAttribute('versionable_id');

        try {
            $report = resolve(HardDeleteRecovery::class)->recover($class, is_int($key) || is_string($key) ? $key : (string) $key);
        } catch (RecoveryRefusedException $exception) {
            Notification::make()
                ->danger()
                ->title(__('app.deletedRecords.refused'))
                ->body(__('app.deletedRecords.refusals.' . $exception->reason, ['columns' => implode(', ', $exception->columns)]))
                ->send();

            return;
        }

        $notification = Notification::make()->success()->title(__('app.deletedRecords.recovered'));

        if ($report->isPartial()) {
            $left_out = [...array_keys($report->skippedSubjects), ...$report->skippedColumns];

            if ($report->skippedOrigins !== []) {
                $left_out[] = 'origin';
            }

            $notification->warning()->body(__('app.deletedRecords.partial', ['relations' => implode(', ', $left_out)]));
        }

        $notification->send();
    }

    private static function summaryOf(Version $record): string
    {
        $image = is_array($record->original_contents) ? $record->original_contents : [];
        $encrypted = self::encryptedAttributesOf($record);

        foreach (self::SUMMARY_FIELDS as $field) {
            if (in_array($field, $encrypted, true)) {
                continue;
            }

            if (is_scalar($image[$field] ?? null) && (string) $image[$field] !== '') {
                return (string) $image[$field];
            }
        }

        return '#' . (string) $record->getAttribute('versionable_id');
    }

    /**
     * The attributes the history keeps encrypted: their stored values are ciphertext, not a summary.
     *
     * @return list<string>
     */
    private static function encryptedAttributesOf(Version $record): array
    {
        $type = (string) $record->getAttribute('versionable_type');

        /** @var class-string<Model> $class */
        $class = Relation::getMorphedModel($type) ?? $type;
        $model = new $class;

        return method_exists($model, 'encryptedVersionableAttributes') ? $model->encryptedVersionableAttributes() : [];
    }

    /**
     * @return array<string, string>
     */
    private static function entityOptions(): array
    {
        $options = [];

        foreach (self::rootRows()->distinct()->pluck('versionable_type') as $type) {
            if (is_string($type)) {
                $options[$type] = class_basename(Relation::getMorphedModel($type) ?? $type);
            }
        }

        return $options;
    }
}
