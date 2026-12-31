<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\ModuleTags;

use Laraplate\Core\Overrides\Model;
use Override;

/**
 * The Tag of a module that has its own: `{module}/tags` answers with this one, not with the one of Core.
 */
final class Tag extends Model
{
    /**
     * @var string
     */
    #[Override]
    protected $table = 'blog_tags';
}
