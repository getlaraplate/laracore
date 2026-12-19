<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Crud;

use Illuminate\Database\Eloquent\Model;
use Laraplate\Core\Contracts\IDynamicEntityTypable;
use Laraplate\Core\Models\Concerns\HasDynamicContents;
use Laraplate\Core\Models\Entity;
use Laraplate\Core\Tests\Stubs\DynamicEntities\StubEntityType;

/**
 * A model with dynamic contents and no translations: its dynamic fields live in the single `components`
 * column of its own table.
 */
class DynamicOnlyStubModel extends Model
{
    use HasDynamicContents;

    public $timestamps = false;

    protected $table = 'dynamic_only_stub';

    protected $fillable = ['name'];

    public static function getEntityType(): IDynamicEntityTypable
    {
        return StubEntityType::Pages;
    }

    /**
     * @return class-string<Entity>
     */
    public static function getEntityModelClass(): string
    {
        return Entity::class;
    }
}
