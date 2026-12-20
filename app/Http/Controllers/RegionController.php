<?php

namespace App\Http\Controllers;

use App\Http\Requests\Region\StoreRegionRequest;
use App\Models\Profile;
use App\Models\ProfileVisit;
use App\Support\Regions\RegionDirectory;
use App\Support\Regions\RegionLookupException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;

/**
 * Records the signed-in visitor's current administrative region from browser
 * GPS coordinates via reverse geocoding. The active city/regency is updated
 * on every successful lookup (so moving Semarang → Tegal switches the area)
 * and the boundary travels back to the client for immediate pin validation;
 * the server re-checks the same boundary before accepting a need.
 */
class RegionController extends Controller
{
    public function store(StoreRegionRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $user = $request->user();
        $profile = $this->profileFor((string) $user->email, (string) $user->name);
        $directory = app(RegionDirectory::class);

        try {
            $region = $directory->resolve(
                (float) $validated['latitude'],
                (float) $validated['longitude'],
            );
        } catch (RegionLookupException) {
            return response()->json([
                'region' => null,
                'message' => 'Layanan wilayah sedang tidak tersedia. Coba lagi sebentar.',
            ], 503);
        }

        if ($region === null) {
            // The geocoder answered but placed the visitor outside any
            // administrative city/regency: there is no current region to
            // contribute from, so do not keep a stale one active.
            $profile->region = null;
            $profile->save();

            return response()->json([
                'region' => null,
                'message' => 'Lokasimu tidak berada di wilayah administratif kota/kabupaten yang dikenali.',
            ]);
        }

        $profile->region = $region['id'];
        $profile->save();

        // Kept as history only; access to voting/submitting uses the current
        // active region above, not the visit list.
        $visit = ProfileVisit::where('profile_id', $profile->id)
            ->where('region', $region['id'])
            ->first();

        if ($visit === null) {
            ProfileVisit::create([
                'profile_id' => $profile->id,
                'region' => $region['id'],
            ]);
        }

        $boundary = null;

        try {
            $boundary = $directory->geometry($region['id']);
        } catch (RegionLookupException) {
            // The area is still active; the server will retry the boundary on
            // submission and fail closed if it is still unavailable.
        }

        return response()->json([
            'region' => [
                'id' => $region['id'],
                'label' => $region['label'],
                'boundary' => $boundary,
            ],
            'message' => 'Wilayahmu terdeteksi: '.$region['label'].'.',
        ]);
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
