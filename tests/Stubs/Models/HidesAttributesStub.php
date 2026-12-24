<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Models;

use Illuminate\Database\Eloquent\Model;
use Laraplate\Core\Contracts\IHidesAttributesFromAnonymous;
use Laraplate\Core\Models\Concerns\HidesAttributesFromAnonymous;
use Override;

/**
 * A model that declares one personal attribute, `user_id`, never returned to the anonymous user.
 */
final class HidesAttributesStub extends Model implements IHidesAttributesFromAnonymous
{
    use HidesAttributesFromAnonymous;

    protected $guarded = [];

    #[Override]
    public function anonymousHiddenAttributes(): array
    {
        return ['user_id'];
    }
}
