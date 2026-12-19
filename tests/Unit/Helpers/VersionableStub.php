<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Unit\Helpers;

use Illuminate\Database\Eloquent\Model;
use Laraplate\Core\Contracts\IVersionedModel;
use Laraplate\Core\Enums\VersionStrategy;
use Laraplate\Core\Models\Concerns\HasVersions;

final class VersionableStub extends Model implements IVersionedModel
{
    use HasVersions;

    protected $table = 'versionables';

    protected VersionStrategy $versionStrategy = VersionStrategy::DIFF;

    public function shouldBeVersioning(): bool
    {
        return true;
    }
}
