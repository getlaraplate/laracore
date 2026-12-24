<?php

declare(strict_types=1);

namespace Laraplate\Core\Tests\Stubs\Place;

use Illuminate\Database\Eloquent\Model;
use Laraplate\Core\Models\Concerns\HasPlace;

final class PlaceAffinityModel extends Model
{
    use HasPlace;

    public function persistsSpatialGeometry(): bool
    {
        return $this->shouldPersistPlaceGeolocationGeometry();
    }

    /**
     * @return array<string, mixed>
     */
    public function placeRow(): array
    {
        return $this->buildPlaceRowFromHostAttributes();
    }
}
