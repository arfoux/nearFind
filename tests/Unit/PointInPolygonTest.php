<?php

namespace Tests\Unit;

use App\Support\Regions\PointInPolygon;
use Tests\TestCase;

class PointInPolygonTest extends TestCase
{
    public function test_a_point_inside_a_polygon_is_contained(): void
    {
        $this->assertTrue($this->polygon()->contains($this->square(), -6.89, 107.59));
    }

    public function test_a_point_outside_a_polygon_is_not_contained(): void
    {
        $this->assertFalse($this->polygon()->contains($this->square(), -6.20, 106.84));
    }

    public function test_a_point_on_the_boundary_is_contained(): void
    {
        $this->assertTrue($this->polygon()->contains($this->square(), -6.80, 107.50));
    }

    public function test_a_point_inside_a_hole_is_not_contained(): void
    {
        $geometry = [
            'type' => 'Polygon',
            'coordinates' => [
                [[107.0, -7.0], [108.0, -7.0], [108.0, -6.0], [107.0, -6.0], [107.0, -7.0]],
                [[107.4, -6.6], [107.6, -6.6], [107.6, -6.4], [107.4, -6.4], [107.4, -6.6]],
            ],
        ];

        $this->assertFalse($this->polygon()->contains($geometry, -6.5, 107.5));
        $this->assertTrue($this->polygon()->contains($geometry, -6.8, 107.2));
    }

    public function test_a_multipolygon_contains_points_from_any_part(): void
    {
        $geometry = [
            'type' => 'MultiPolygon',
            'coordinates' => [
                [[[107.0, -7.0], [107.2, -7.0], [107.2, -6.8], [107.0, -6.8], [107.0, -7.0]]],
                [[[110.0, -7.2], [110.4, -7.2], [110.4, -6.9], [110.0, -6.9], [110.0, -7.2]]],
            ],
        ];

        $this->assertTrue($this->polygon()->contains($geometry, -7.0, 110.2));
        $this->assertFalse($this->polygon()->contains($geometry, -6.5, 109.0));
    }

    public function test_an_invalid_or_unsupported_geometry_is_not_contained(): void
    {
        $this->assertFalse($this->polygon()->contains(['type' => 'Point', 'coordinates' => [107.5, -6.9]], -6.9, 107.5));
        $this->assertFalse($this->polygon()->contains(['type' => 'Polygon', 'coordinates' => []], -6.9, 107.5));
        $this->assertFalse($this->polygon()->contains([], -6.9, 107.5));
    }

    private function polygon(): PointInPolygon
    {
        return new PointInPolygon;
    }

    /**
     * @return array<string, mixed>
     */
    private function square(): array
    {
        return [
            'type' => 'Polygon',
            'coordinates' => [[
                [107.0, -7.0],
                [108.0, -7.0],
                [108.0, -6.0],
                [107.0, -6.0],
                [107.0, -7.0],
            ]],
        ];
    }
}
