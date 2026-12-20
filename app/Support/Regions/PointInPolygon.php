<?php

namespace App\Support\Regions;

/**
 * Ray-casting point-in-polygon over OSM GeoJSON geometries. Coordinates in
 * GeoJSON are [longitude, latitude]; the caller passes latitude first to match
 * the rest of the application's location API.
 */
class PointInPolygon
{
    /**
     * @param  array<string, mixed>  $geometry
     */
    public function contains(array $geometry, float $latitude, float $longitude): bool
    {
        $type = $geometry['type'] ?? '';
        $coordinates = $geometry['coordinates'] ?? null;

        if (! is_array($coordinates)) {
            return false;
        }

        if ($type === 'Polygon') {
            return $this->polygonContains($coordinates, $latitude, $longitude);
        }

        if ($type === 'MultiPolygon') {
            foreach ($coordinates as $polygon) {
                if (is_array($polygon) && $this->polygonContains($polygon, $latitude, $longitude)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  array<int, mixed>  $polygon
     */
    private function polygonContains(array $polygon, float $latitude, float $longitude): bool
    {
        if (count($polygon) === 0 || ! is_array($polygon[0])) {
            return false;
        }

        // A GeoJSON Polygon is [outerRing, ...holes].
        if (! $this->ringContains($polygon[0], $latitude, $longitude)) {
            return false;
        }

        $holes = array_slice($polygon, 1);

        foreach ($holes as $hole) {
            if (is_array($hole) && $this->ringContains($hole, $latitude, $longitude)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<int, mixed>  $ring
     */
    private function ringContains(array $ring, float $latitude, float $longitude): bool
    {
        $count = count($ring);

        if ($count < 3) {
            return false;
        }

        $inside = false;

        for ($index = 0; $index < $count; $index++) {
            $current = $ring[$index];
            $next = $ring[($index + 1) % $count];

            if (! is_array($current) || count($current) < 2 || ! is_array($next) || count($next) < 2) {
                continue;
            }

            $x1 = (float) $current[0];
            $y1 = (float) $current[1];
            $x2 = (float) $next[0];
            $y2 = (float) $next[1];

            if ($this->onSegment($x1, $y1, $x2, $y2, $longitude, $latitude)) {
                return true;
            }

            $crosses = (($y1 > $latitude) !== ($y2 > $latitude))
                && ($longitude < ($x2 - $x1) * ($latitude - $y1) / ($y2 - $y1) + $x1);

            if ($crosses) {
                $inside = ! $inside;
            }
        }

        return $inside;
    }

    private function onSegment(float $x1, float $y1, float $x2, float $y2, float $longitude, float $latitude): bool
    {
        $cross = ($longitude - $x1) * ($y2 - $y1) - ($latitude - $y1) * ($x2 - $x1);

        if (abs($cross) > 1e-12) {
            return false;
        }

        return $longitude >= min($x1, $x2) - 1e-9
            && $longitude <= max($x1, $x2) + 1e-9
            && $latitude >= min($y1, $y2) - 1e-9
            && $latitude <= max($y1, $y2) + 1e-9;
    }
}
