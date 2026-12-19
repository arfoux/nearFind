<?php

namespace App\Http\Controllers;

use App\Http\Requests\Region\StoreRegionRequest;
use App\Models\Profile;
use App\Models\ProfileVisit;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;

/**
 * Records the signed-in visitor's current region from browser coordinates.
 * The client calls this whenever geolocation succeeds on the map. The first
 * detected region becomes the profile's home region; every detected region is
 * also kept as a visit so a warga can support needs while physically there.
 */
class RegionController extends Controller
{
    public function store(StoreRegionRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $profile = $this->profileFor((string) $request->user()->email, (string) $request->user()->name);

        $region = $this->resolveRegion(
            (float) $validated['latitude'],
            (float) $validated['longitude'],
        );

        if ($region === null) {
            return response()->json([
                'region' => null,
                'message' => 'Lokasimu berada di luar wilayah layanan nearFind.',
            ]);
        }

        if ($profile->region === null || $profile->region === '') {
            $profile->region = $region['id'];
            $profile->save();
        }

        $visit = ProfileVisit::where('profile_id', $profile->id)
            ->where('region', $region['id'])
            ->first();

        if ($visit === null) {
            ProfileVisit::create([
                'profile_id' => $profile->id,
                'region' => $region['id'],
            ]);
        }

        return response()->json([
            'region' => $region,
            'message' => 'Wilayahmu terdeteksi: '.$region['label'].'.',
        ]);
    }

    /**
     * @return array{id: string, label: string}|null
     */
    private function resolveRegion(float $latitude, float $longitude): ?array
    {
        foreach (config('needs.regions') as $region) {
            $bounds = $region['bounds'] ?? null;

            if (! is_array($bounds)) {
                continue;
            }

            if ($latitude < (float) $bounds['south'] || $latitude > (float) $bounds['north']) {
                continue;
            }

            if ($longitude < (float) $bounds['west'] || $longitude > (float) $bounds['east']) {
                continue;
            }

            return [
                'id' => (string) $region['id'],
                'label' => (string) $region['label'],
            ];
        }

        return null;
    }

    private function profileFor(string $email, string $name): Profile
    {
        $profile = Profile::where('email', $email)->first();

        if ($profile !== null) {
            return $profile;
        }

        $local = strtolower(Str::before($email, '@'));
        $base = '';

        for ($index = 0; $index < strlen($local); $index++) {
            if (strlen($base) >= 24) {
                break;
            }

            $char = substr($local, $index, 1);

            if (($char >= 'a' && $char <= 'z') || ($char >= '0' && $char <= '9') || $char === '.' || $char === '_' || $char === '-') {
                $base .= $char;
            }
        }

        $base = trim($base, '._-');

        if ($base === '') {
            $base = 'warga';
        }

        return Profile::create([
            'email' => $email,
            'name' => $name,
            'username' => $base,
        ]);
    }
}
