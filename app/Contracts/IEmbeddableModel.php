<?php

declare(strict_types=1);

namespace Laraplate\Core\Contracts;

use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * Contract for Eloquent models that use the Searchable trait for embeddings.
 */
interface IEmbeddableModel
{
    public function prepareDataToEmbed(): ?string;

    /**
     * @return MorphMany<\Laraplate\Core\Models\ModelEmbedding, covariant \Illuminate\Database\Eloquent\Model>
     */
    public function embeddings(): MorphMany;
}
