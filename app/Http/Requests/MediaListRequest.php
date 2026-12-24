<?php

declare(strict_types=1);

namespace Laraplate\Core\Http\Requests;

use Laraplate\Core\Casts\ActionEnum;
use Override;

/**
 * Lists the owner record's media. Gated by the owner entity's `select` permission.
 */
final class MediaListRequest extends MediaRequest
{
    #[Override]
    public function mediaOperation(): string
    {
        return ActionEnum::Select->value;
    }
}
