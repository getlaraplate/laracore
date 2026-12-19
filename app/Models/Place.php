<?php

declare(strict_types=1);

namespace Laraplate\Core\Models;

use Illuminate\Support\Facades\DB;
use Laraplate\Core\Enums\CoreTables;
use Laraplate\Core\Overrides\Model;
use MatanYadaev\EloquentSpatial\Objects\Point;
use MatanYadaev\EloquentSpatial\Traits\HasSpatial;
use Override;

/**
 * Canonical postal / geographic payload shared across modules (e.g. Cms Location, Business Site).
 *
 * @property int $id
 * @property string|null $address
 * @property string|null $city
 * @property string|null $province
 * @property string|null $country
 * @property string|null $postcode
 * @property string|null $zone
 * @property float|null $latitude
 * @property float|null $longitude
 * @property \MatanYadaev\EloquentSpatial\Objects\Geometry|null $geolocation The geolocation of the location
 * @property \Carbon\CarbonImmutable $created_at
 * @property \Carbon\CarbonImmutable $updated_at
 * @property \Carbon\CarbonImmutable|null $deleted_at
 * @property bool|null $is_deleted Whether the entity is deleted
 */
class Place extends Model
{
    use HasSpatial;

    private const float COORDINATE_EPSILON = 1e-7;

    /**
     * @var string
     */
    #[Override]
    protected $table = CoreTables::Places->value;

    /**
     * Exclude {@see geolocation} from version snapshots: the DB returns binary WKB which breaks JSON
     * encoding on {@see Version}. {@see latitude} / {@see longitude} retain the point.
     *
     * @var list<string>
     */
    #[Override]
    protected array $dontVersionable = [
        'created_at',
        'updated_at',
        'last_login_at',
        'geolocation',
    ];

    /**
     * The attributes that are mass assignable.
     */
    #[Override]
    protected $fillable = [
        'address',
        'city',
        'province',
        'country',
        'postcode',
        'zone',
        'latitude',
        'longitude',
        'geolocation',
    ];

    /**
     * Geography fields for search documents (shape aligned with former Location-only payloads).
     *
     * @return array{
     *     address: string|null,
     *     city: string|null,
     *     province: string|null,
     *     country: string|null,
     *     postcode: string|null,
     *     zone: string|null,
     *     geocode: array{0: float, 1: float}
     * }
     */
    public function searchDocumentGeographyFields(): array
    {
        return [
            'address' => $this->address,
            'city' => $this->city,
            'province' => $this->province,
            'country' => $this->country,
            'postcode' => $this->postcode,
            'zone' => $this->zone,
            'geocode' => [
                (float) ($this->latitude ?? 0.0),
                (float) ($this->longitude ?? 0.0),
            ],
        ];
    }

    /**
     * Version snapshots store {@see latitude} / {@see longitude} (JSON-safe) but omit binary {@see geolocation}.
     * On save, rebuild the {@see Point} so rollbacks and plain decimal edits stay consistent with the geometry column.
     */
    protected static function booted(): void
    {
        static::saving(function (Place $place): void {
            if ($place->usesOracle()) {
                $place->moveGeolocationIntoDecimals();

                return;
            }

            $place->alignGeolocationAndDecimals();
        });
    }

    #[Override]
    protected function casts(): array
    {
        return [
            'latitude' => 'float',
            'longitude' => 'float',
            'geolocation' => Point::class,
        ];
    }

    /**
     * Keep decimals and geometry aligned before persistence. A {@see geolocation} changed without touching the decimals
     * (e.g. a geocoded point written through {@see Concerns\HasPlace}) wins: a new point rewrites {@see latitude} /
     * {@see longitude}, a cleared point clears them. Otherwise the decimals win: when they differ from the cast geometry
     * (e.g. after {@see Version::revertWithoutSaving} merged snapshot lat/lng with stale WKB, or a plain decimal edit),
     * {@see geolocation} is rebuilt from them.
     */
    private function alignGeolocationAndDecimals(): void
    {
        if (! $this->geometryColumnSupportsSpatialBinding()) {
            return;
        }

        $current = $this->geolocation;

        if ($this->isDirty('geolocation') && ! $this->isDirty(['latitude', 'longitude'])) {
            $this->setAttribute('latitude', $current instanceof Point ? $current->latitude : null);
            $this->setAttribute('longitude', $current instanceof Point ? $current->longitude : null);

            return;
        }

        $lat = $this->getAttribute('latitude');
        $lng = $this->getAttribute('longitude');

        if ($lat === null || $lng === null) {
            return;
        }

        $lat_float = (float) $lat;
        $lng_float = (float) $lng;

        if ($current instanceof Point && (abs($current->latitude - $lat_float) < self::COORDINATE_EPSILON && abs($current->longitude - $lng_float) < self::COORDINATE_EPSILON)) {
            return;
        }

        $this->setAttribute('geolocation', new Point($lat_float, $lng_float));
    }

    /**
     * Oracle has no `geolocation` column: the places migration indexes a point built from the decimals by a
     * function, because OCI8 cannot fetch an SDO_GEOMETRY. A point set without touching the decimals (a geocoded
     * point written through {@see Concerns\HasPlace}) rewrites them, as on the other drivers, and a cleared point
     * clears them; the point itself never reaches the row, and reads rebuild it from the decimals.
     */
    private function moveGeolocationIntoDecimals(): void
    {
        if (! array_key_exists('geolocation', $this->attributes)) {
            return;
        }

        if (! $this->isDirty(['latitude', 'longitude'])) {
            $current = $this->geolocation;
            $this->setAttribute('latitude', $current instanceof Point ? $current->latitude : null);
            $this->setAttribute('longitude', $current instanceof Point ? $current->longitude : null);
        }

        unset($this->attributes['geolocation'], $this->classCastCache['geolocation']);
    }

    private function usesOracle(): bool
    {
        return DB::connection($this->getConnectionName())->getDriverName() === 'oracle';
    }

    /**
     * Match {@see Concerns\HasPlace::shouldPersistPlaceGeolocationGeometry}: avoid spatial bindings on SQLite tests.
     * Oracle keeps no geometry on the row, see {@see moveGeolocationIntoDecimals()}; Db2 has no geolocation column.
     */
    private function geometryColumnSupportsSpatialBinding(): bool
    {
        return in_array(DB::connection($this->getConnectionName())->getDriverName(), ['mysql', 'mariadb', 'pgsql'], true);
    }
}
