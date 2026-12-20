<?php

namespace Tests;

use App\Models\Region;
use App\Support\Regions\PointInPolygon;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Http;

abstract class TestCase extends BaseTestCase
{
    protected bool $nominatimUnavailable = false;

    /**
     * A rectangular GeoJSON boundary containing the test points of a region.
     *
     * @return array<string, mixed>
     */
    protected function polygonBoundary(float $west, float $south, float $east, float $north): array
    {
        return [
            'type' => 'Polygon',
            'coordinates' => [[
                [$west, $south],
                [$east, $south],
                [$east, $north],
                [$west, $north],
                [$west, $south],
            ]],
        ];
    }

    /**
     * The administrative regions used across the location tests. The bounding
     * boxes are intentionally simple polygons that cover each city's fixture
     * points and stay apart from the others.
     *
     * @return array<string, array{label: string, place: array<string, mixed>, boundary: array<string, mixed>}>
     */
    protected function fixtureRegions(): array
    {
        return [
            'kota-bandung' => [
                'label' => 'Kota Bandung',
                'place' => $this->nominatimPlace('13290062', 'Kota Bandung', 'city'),
                'boundary' => $this->polygonBoundary(107.56, -6.99, 107.75, -6.82),
            ],
            'kota-cimahi' => [
                'label' => 'Kota Cimahi',
                'place' => $this->nominatimPlace('14935961', 'Cimahi', 'city'),
                'boundary' => $this->polygonBoundary(107.48, -6.95, 107.56, -6.80),
            ],
            'kota-semarang' => [
                'label' => 'Kota Semarang',
                'place' => $this->nominatimPlace('8409116', 'Kota Semarang', 'city'),
                'boundary' => $this->polygonBoundary(110.25, -7.20, 110.65, -6.85),
            ],
            'kota-tegal' => [
                'label' => 'Kota Tegal',
                'place' => $this->nominatimPlace('9686828', 'Tegal', 'city'),
                'boundary' => $this->polygonBoundary(109.05, -6.98, 109.25, -6.80),
            ],
            'jakarta-selatan' => [
                'label' => 'Jakarta Selatan',
                'place' => $this->nominatimPlace('5802438', 'Jakarta Selatan', 'city_district'),
                'boundary' => $this->polygonBoundary(106.70, -6.40, 106.95, -6.15),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function nominatimPlace(string $osmId, string $name, string $addressType = 'city'): array
    {
        return [
            'osm_type' => 'relation',
            'osm_id' => $osmId,
            'category' => 'boundary',
            'type' => 'administrative',
            'place_rank' => 12,
            'addresstype' => $addressType,
            'name' => $name,
            'address' => ['country_code' => 'id'],
        ];
    }

    /**
     * Fake Nominatim reverse geocoding and boundary lookup for the fixture
     * coordinates. Unknown coordinates resolve to an empty (non-admin) answer.
     */
    protected function fakeNominatim(): void
    {
        $regions = $this->fixtureRegions();
        $lookup = [];

        foreach ($regions as $region) {
            $lookup['R'.$region['place']['osm_id']] = [
                array_merge($region['place'], ['geojson' => $region['boundary']]),
            ];
        }

        Http::fake(function (ClientRequest $request) use ($regions, $lookup) {
            if ($this->nominatimUnavailable) {
                return Http::response([], 503);
            }

            $parts = parse_url($request->url());
            $path = $parts['path'] ?? '';
            parse_str($parts['query'] ?? '', $query);

            if (str_ends_with($path, '/reverse')) {
                $latitude = (float) ($query['lat'] ?? 0);
                $longitude = (float) ($query['lon'] ?? 0);
                $polygon = new PointInPolygon;

                foreach ($regions as $region) {
                    if ($polygon->contains($region['boundary'], $latitude, $longitude)) {
                        return Http::response($region['place'], 200);
                    }
                }

                return Http::response([], 200);
            }

            if (str_ends_with($path, '/lookup')) {
                $osmIds = (string) ($query['osm_ids'] ?? '');

                return Http::response($lookup[$osmIds] ?? [], 200);
            }

            return Http::response([], 404);
        });
    }

    /**
     * Seed cached fixture regions (including their boundaries) so submission
     * and support tests do not depend on a live boundary lookup.
     */
    protected function seedTestRegions(): void
    {
        foreach ($this->fixtureRegions() as $id => $region) {
            Region::updateOrCreate(
                ['id' => $id],
                [
                    'label' => $region['label'],
                    'osm_type' => 'relation',
                    'osm_id' => $region['place']['osm_id'],
                    'boundary' => json_encode($region['boundary'], JSON_UNESCAPED_SLASHES),
                ],
            );
        }
    }
}
