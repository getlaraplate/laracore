<?php

declare(strict_types=1);

namespace Modules\Core\Contracts;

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
     * @return HasMany<covariant Model, covariant Model>
     */
    public function translations(): HasMany;
}
