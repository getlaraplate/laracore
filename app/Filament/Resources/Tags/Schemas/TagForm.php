<?php

declare(strict_types=1);

namespace Laraplate\Core\Filament\Resources\Tags\Schemas;

use Closure;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;
use Laraplate\Core\Filament\Utils\HasForm;
use Laraplate\Core\Helpers\LocaleContext;
use Laraplate\Core\Models\Tag;

final class TagForm
{
    use HasForm;

    public static function configure(Schema $schema): Schema
    {
        self::configureForm($schema);

        return $schema
            ->components([
                TextInput::make('name')
                    ->required(),
                TextInput::make('slug')
                    ->required()
                    // One live tag per locale and slug: a taken slug is a message here, not a database error.
                    ->rules([
                        static fn (?Tag $record): Closure => static function (string $attribute, mixed $value, Closure $fail) use ($record): void {
                            if (is_string($value) && Tag::slugTakenInLocale($value, LocaleContext::get(), $record?->id)) {
                                $fail(__('validation.unique', ['attribute' => 'slug']));
                            }
                        },
                    ]),
                // Offers the registered types and the types already in use, so an editor reuses one instead of spelling a near duplicate; what is
                // typed is offered too, as the slug it is stored as, so a new type is still one pick away.
                Select::make('type')
                    ->searchable()
                    ->options(static fn (): array => TagTypeOptions::all())
                    ->noOptionsMessage(static fn (): string => __('app.help.tagTypeFirst'))
                    ->getSearchResultsUsing(static fn (string $search): array => TagTypeOptions::search($search))
                    ->getOptionLabelUsing(static fn (?string $value): ?string => Tag::normalizeType($value)),
                // A new tag goes last whatever is typed (`sort_when_creating`), so the position is edited only
                // once the tag exists.
                TextInput::make('order_column')
                    ->required()
                    ->numeric()
                    ->default(0)
                    ->hiddenOn('create')
                    ->helperText(__('app.help.tagPosition')),
            ]);
    }
}
