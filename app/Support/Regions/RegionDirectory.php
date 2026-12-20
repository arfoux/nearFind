<?php

namespace App\Support\Regions;

use App\Models\Region;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

/**
 * Resolves the kota/kabupaten administrative region for coordinates through
 * OSM/Nominatim and validates points against the cached administrative
 * boundary (GeoJSON) with point-in-polygon.
 */
class RegionDirectory
{
    public function __construct(private readonly PointInPolygon $polygon) {}

    /**
     * Reverse geocode a coordinate to its city/regency (place_rank 12).
     *
     * @return array{id: string, label: string}|null
     */
    public function resolve(float $latitude, float $longitude): ?array
    {
        $config = $this->config();

        $data = $this->getJson((string) $config['reverse_endpoint'], [
            'format' => 'jsonv2',
            'lat' => $latitude,
            'lon' => $longitude,
            'zoom' => (int) $config['zoom'],
            'addressdetails' => 1,
        ]);

        $region = $this->parseRegion($data);

        if ($region === null) {
            return null;
        }

        Region::updateOrCreate(
            ['id' => $region['id']],
            [
                'label' => $region['label'],
                'osm_type' => $region['osm_type'],
                'osm_id' => $region['osm_id'],
            ],
        );

        return [
            'id' => $region['id'],
            'label' => $region['label'],
        ];
    }

    /**
     * @return array{id: string, label: string}|null
     */
    public function find(string $id): ?array
    {
        $region = Region::where('id', $id)->first();

        if ($region === null) {
            return null;
        }

        return [
            'id' => (string) $region->id,
            'label' => (string) $region->label,
        ];
    }

    /**
     * The admin boundary as GeoJSON, fetched lazily and cached on the region
     * row so validation does not depend on the geocoder at submit time.
     *
     * @return array<string, mixed>
     *
     * @throws RegionLookupException
     */
    public function geometry(string $regionId): array
    {
        $region = Region::where('id', $regionId)->first();

        if ($region === null) {
            throw new RegionLookupException('Wilayah tidak ditemukan.');
        }

        return $this->boundary($region);
    }

    /**
     * @throws RegionLookupException
     */
    public function contains(string $regionId, float $latitude, float $longitude): bool
    {
        $geometry = $this->geometry($regionId);

        return $this->polygon->contains($geometry, $latitude, $longitude);
    }

    /**
     * @return array<string, mixed>
     *
     * @throws RegionLookupException
     */
    private function boundary(Region $region): array
    {
        if (is_string($region->boundary) && $region->boundary !== '') {
            $decoded = json_decode($region->boundary, true);

            if (is_array($decoded)) {
                return $decoded;
            }
        }

        $osmType = (string) ($region->osm_type ?? '');
        $osmId = (string) ($region->osm_id ?? '');

        if ($osmType === '' || $osmId === '') {
            throw new RegionLookupException('Batas wilayah tidak tersedia.');
        }

        $prefix = match ($osmType) {
            'relation' => 'R',
            'way' => 'W',
            default => 'N',
        };

        $config = $this->config();

        $data = $this->getJson((string) $config['lookup_endpoint'], [
            'format' => 'jsonv2',
            'osm_ids' => $prefix.$osmId,
            'polygon_geojson' => 1,
        ]);

        $geometry = null;

        if (is_array($data)) {
            foreach ($data as $place) {
                if (is_array($place) && is_array($place['geojson'] ?? null)) {
                    $geometry = $place['geojson'];
                    break;
                }
            }
        }

        if (! is_array($geometry)) {
            throw new RegionLookupException('Batas wilayah tidak dapat diambil.');
        }

        $region->boundary = json_encode($geometry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $region->save();

        return $geometry;
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<int|string, mixed>|null
     *
     * @throws RegionLookupException
     */
    private function getJson(string $endpoint, array $query): ?array
    {
        $config = $this->config();
        $timeout = max(1, (int) ceil(((int) $config['timeout_ms']) / 1000));

        try {
            $response = Http::withHeaders([
                'User-Agent' => (string) $config['user_agent'],
                'Accept' => 'application/json',
                'Accept-Language' => 'id',
            ])
                ->timeout($timeout)
                ->get($endpoint, $query);
        } catch (Throwable $exception) {
            throw new RegionLookupException('Layanan wilayah tidak dapat dihubungi.', 0, $exception);
        }

        if (! $response->successful()) {
            throw new RegionLookupException('Layanan wilayah mengembalikan status '.$response->status().'.');
        }

        $data = $response->json();

        return is_array($data) ? $data : null;
    }

    /**
     * @param  array<int|string, mixed>|null  $data
     * @return array{id: string, label: string, osm_type: string, osm_id: string}|null
     */
    private function parseRegion(?array $data): ?array
    {
        if ($data === null) {
            return null;
        }

        $osmType = (string) ($data['osm_type'] ?? '');
        $osmId = (string) ($data['osm_id'] ?? '');
        $category = (string) ($data['category'] ?? '');
        $placeType = (string) ($data['type'] ?? '');
        $rank = (int) ($data['place_rank'] ?? 0);

        if ($osmType === '' || $osmId === '' || $category !== 'boundary' || $placeType !== 'administrative') {
            return null;
        }

        if ($rank < 10 || $rank > 14) {
            return null;
        }

        $label = $this->labelFromPlace($data);

        if ($label === '') {
            return null;
        }

        $id = Str::slug($label);

        if ($id === '') {
            $id = 'osm-'.$osmType.'-'.$osmId;
        }

        return [
            'id' => $id,
            'label' => $label,
            'osm_type' => $osmType,
            'osm_id' => $osmId,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function labelFromPlace(array $data): string
    {
        $name = trim((string) ($data['name'] ?? ''));

        if ($name === '') {
            $address = is_array($data['address'] ?? null) ? $data['address'] : [];
            $name = trim((string) ($address['city'] ?? $address['county'] ?? $address['municipality'] ?? ''));
        }

        if ($name === '') {
            return '';
        }

        if (preg_match('/^(Kota|Kabupaten)\s+/u', $name) === 1) {
            return $name;
        }

        if (preg_match('/^(.*)\s+City$/iu', $name, $matches) === 1) {
            return 'Kota '.trim($matches[1]);
        }

        if (preg_match('/^(.*)\s+Regency$/iu', $name, $matches) === 1) {
            return 'Kabupaten '.trim($matches[1]);
        }

        $address = is_array($data['address'] ?? null) ? $data['address'] : [];
        $countryCode = strtolower(trim((string) ($address['country_code'] ?? '')));

        if ($countryCode === 'id') {
            $addresstype = (string) ($data['addresstype'] ?? '');

            if ($addresstype === 'city') {
                return 'Kota '.$name;
            }

            if ($addresstype === 'county') {
                return 'Kabupaten '.$name;
            }
        }

        return $name;
    }

    /**
     * @return array{reverse_endpoint: string, lookup_endpoint: string, timeout_ms: int, user_agent: string, zoom: int}
     */
    private function config(): array
    {
        $config = config('needs.region_geocoder', []);

        return [
            'reverse_endpoint' => (string) ($config['reverse_endpoint'] ?? 'https://nominatim.openstreetmap.org/reverse'),
            'lookup_endpoint' => (string) ($config['lookup_endpoint'] ?? 'https://nominatim.openstreetmap.org/lookup'),
            'timeout_ms' => (int) ($config['timeout_ms'] ?? 8000),
            'user_agent' => (string) ($config['user_agent'] ?? 'nearFind/1.0'),
            'zoom' => (int) ($config['zoom'] ?? 8),
        ];
    }
}
