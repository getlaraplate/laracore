<?php

declare(strict_types=1);

namespace Laraplate\Core\Install;

/**
 * What `UserModelPatcher` made of the application's `User` model.
 *
 * `patched` is the new source, or null when the model already extends Core's `User` or cannot be patched safely.
 * `overlaps` names the members of the model, its own or brought by a trait Core's `User` does not use, that Core's
 * `User` also defines and the patch cannot merge: the model's version replaces Core's, so the change needs a yes.
 * For a model that already extends Core's `User` it names every such member, since nothing is merged there.
 * `merged` names those the patch merges with Core's: `casts`, `fillable`, `hidden`. `safe` is false when the model
 * cannot be patched safely, and `refusal` then says why.
 */
final readonly class UserModelPatch
{
    /**
     * @param  list<string>  $overlaps
     * @param  list<string>  $merged
     */
    public function __construct(
        public ?string $patched,
        public array $overlaps,
        public bool $safe,
        public ?string $refusal = null,
        public array $merged = [],
    ) {}
}
