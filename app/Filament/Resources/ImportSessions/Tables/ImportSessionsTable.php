<?php

declare(strict_types=1);

namespace Laraplate\Core\Filament\Resources\ImportSessions\Tables;

use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Laraplate\Core\Filament\Utils\HasTable;
use Laraplate\Core\Import\Exceptions\ImportNotAllowedException;
use Laraplate\Core\Import\Support\ImportAuthorization;
use Laraplate\Core\Import\Support\ImportLauncher;
use Laraplate\Core\Models\ImportSession;
use Laraplate\Core\Models\User;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class ImportSessionsTable
{
    use HasTable;

    public static function configure(Table $table): Table
    {
        return self::configureTable(
            table: $table,
            columns: static function (Collection $default_columns): void {
                $default_columns->unshift(
                    TextColumn::make('entity_key')
                        ->badge()
                        ->searchable()
                        ->sortable(),
                    TextColumn::make('original_filename')
                        ->limit(32)
                        ->searchable(),
                    TextColumn::make('source_format')
                        ->badge(),
                    TextColumn::make('status')
                        ->badge()
                        ->sortable(),
                    TextColumn::make('processed_rows')
                        ->numeric()
                        ->sortable(),
                    TextColumn::make('failed_rows')
                        ->numeric()
                        ->color('danger')
                        ->sortable(),
                    TextColumn::make('created_at')
                        ->dateTime()
                        ->sortable(),
                );
            },
            actions: static function (Collection $default_actions): void {
                $default_actions->unshift(
                    Action::make('run')
                        ->label(__('app.actions.run'))
                        ->icon(Heroicon::OutlinedPlay)
                        ->requiresConfirmation()
                        ->visible(static fn (ImportSession $record): bool => app(ImportLauncher::class)->isLaunchable($record) && self::mayLaunch($record))
                        ->action(static function (ImportSession $record): void {
                            try {
                                app(ImportAuthorization::class)->ensureMayLaunch(self::person(), $record);
                            } catch (AuthorizationException $exception) {
                                Notification::make()
                                    ->title(__('app.messages.importNotAllowed'))
                                    ->body($exception instanceof ImportNotAllowedException ? $exception->getMessage() : null)
                                    ->danger()
                                    ->send();

                                return;
                            }

                            $launcher = app(ImportLauncher::class);
                            $missing = $launcher->missingRequiredFields($record);

                            if ($missing !== []) {
                                Notification::make()
                                    ->title(__('app.messages.mappingIncomplete'))
                                    ->body(__('app.messages.mapRequiredFieldsFirst', ['fields' => implode(', ', $missing)]))
                                    ->danger()
                                    ->send();

                                return;
                            }

                            $launcher->queue($record);

                            Notification::make()
                                ->title(__('app.messages.importQueued'))
                                ->body(__('app.messages.importingInBackground', ['file' => $record->original_filename]))
                                ->success()
                                ->send();
                        }),
                    Action::make('downloadErrors')
                        ->label(__('app.actions.errorsCsv'))
                        ->icon(Heroicon::OutlinedArrowDownTray)
                        ->visible(static fn (ImportSession $record): bool => $record->failed_rows > 0 && self::maySee($record))
                        ->action(static fn (ImportSession $record): StreamedResponse => self::errorReport($record)),
                );
            },
        );
    }

    /**
     * The person signed in to the panel, on its guard.
     *
     * @throws AuthorizationException
     */
    private static function person(): User
    {
        $person = Auth::user();

        throw_unless($person instanceof User, AuthorizationException::class);

        return $person;
    }

    private static function maySee(ImportSession $record): bool
    {
        return app(ImportAuthorization::class)->maySee(self::person(), $record);
    }

    private static function mayLaunch(ImportSession $record): bool
    {
        return app(ImportAuthorization::class)->mayLaunch(self::person(), $record);
    }

    private static function errorReport(ImportSession $record): StreamedResponse
    {
        return response()->streamDownload(function () use ($record): void {
            $handle = fopen('php://output', 'wb');
            fputcsv($handle, ['row_number', 'field', 'messages', 'raw']);

            $record->rowErrors()->orderBy('row_number')->chunk(500, static function (Collection $errors) use ($handle): void {
                foreach ($errors as $error) {
                    foreach ($error->errors as $field => $messages) {
                        fputcsv($handle, [
                            $error->row_number,
                            $field,
                            implode('; ', (array) $messages),
                            (string) json_encode($error->raw),
                        ]);
                    }
                }
            });

            fclose($handle);
        }, 'import-' . $record->getKey() . '-errors.csv', ['Content-Type' => 'text/csv']);
    }
}
