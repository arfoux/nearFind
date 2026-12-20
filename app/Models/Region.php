<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * A kota/kabupaten administrative region resolved from OSM/Nominatim. `id`
 * is a stable slug of the Indonesian administrative label (for example
 * `kota-bandung` or `kota-semarang`) so profile/need region values stay
 * readable. `boundary` holds the cached GeoJSON geometry for server-side
 * point-in-polygon checks.
 */
#[Fillable(['id', 'label', 'osm_type', 'osm_id', 'boundary'])]
class Region extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';
}
