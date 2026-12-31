<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\ModuleTags;

use Laraplate\Core\Contracts\Taggable;
use Laraplate\Core\Helpers\HasTags;
use Laraplate\Core\Overrides\Model;
use Override;

/**
 * A record that carries tags, of a module other than the application. It has no table: only its links are read.
 */
final class TaggedRecord extends Model implements Taggable
{
    use HasTags;

    /**
     * @var string
     */
    #[Override]
    protected $table = 'blog_records';
}
