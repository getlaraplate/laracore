<?php

declare(strict_types=1);

namespace Laraplate\Core\Models\Pivot;

use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\MorphPivot;
use Laraplate\Core\Enums\CoreTables;
use Laraplate\Core\Observers\ModelHasRoleObserver;
use Override;

/**
 * @property int $role_id
 * @property string $model_type The model type of the role
 * @property int $model_id The model id of the role
 * @property \Carbon\CarbonImmutable $created_at
 * @property \Carbon\CarbonImmutable $updated_at
 */
#[ObservedBy([ModelHasRoleObserver::class])]
final class ModelHasRole extends MorphPivot
{
    use HasFactory;

    /**
     * @var string
     */
    #[Override]
    protected $table = CoreTables::ModelHasRoles->value;

    public function __construct(array $attributes = [])
    {
        parent::__construct($attributes);

        if (config('permission.teams') && ! isset($this->attributes['team_id'])) {
            $this->attributes['team_id'] = 1;
        }
    }

    /**
     * Some drivers return integers as strings, and the key of a role is an integer.
     *
     * @return array<string, string>
     */
    #[Override]
    protected function casts(): array
    {
        return [
            'role_id' => 'integer',
        ];
    }
}
