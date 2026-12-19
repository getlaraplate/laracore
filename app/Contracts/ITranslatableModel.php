<?php

declare(strict_types=1);

namespace Laraplate\Core\Contracts;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Contract for Eloquent models that use the HasTranslations trait.
 */
interface ITranslatableModel
{
    /**
     * @return list<string>
     */
    public static function getTranslatableFields(): array;

    public function getOriginalTranslation(): ?Model;

    public function getTranslation(?string $locale = null, ?bool $with_fallback = null): ?Model;

    /**
     * @param  array<string, mixed>  $data
     */
    public function setTranslation(string $locale, array $data): static;

    public function hasTranslation(?string $locale = null): bool;

    public function autoTranslateEnabledBySettings(): bool;

    /**
     * Narrows a query on the translation table to the text the model shows: the locale of the request, the default
     * one where the model falls back, the preferred row first.
     *
     * @param  Builder<covariant Model>|HasOne<covariant Model, covariant Model>  $query
     */
    public function constrainTranslationToLocale(Builder|HasOne $query): void;

    /**
     * Stages the translations of a write, `[{locale, field: value}]` or `{locale: {field: value}}`, for the save.
     *
     * @param  array<array-key, mixed>  $translations
     */
    public function fillTranslations(array $translations): void;

    /**
     * @return array<string, array<string, mixed>>
     */
    public function pendingTranslations(): array;

    public function clearPendingTranslations(): void;

    /**
     * The stored text of the locales and fields a staged change names, in the shape of the change.
     *
     * @param  array<string, array<string, mixed>>  $pending
     * @return array<string, array<string, mixed>>
     */
    public function storedTranslationsFor(array $pending): array;

    /**
     * @return HasMany<covariant Model, covariant Model>
     */
    public function translations(): HasMany;
}
