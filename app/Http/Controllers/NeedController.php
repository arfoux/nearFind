<?php

namespace App\Http\Controllers;

use App\Http\Requests\Need\StoreNeedRequest;
use App\Models\Need;
use App\Models\NeedSupport;
use App\Models\Profile;
use App\Models\ProfileVisit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Everything the three public tabs read: the list (`/explore`), the recap
 * (`/reports`), and the submission that adds a row (`POST /needs`). All of it
 * comes from the `needs` table in D1 — the compiled `needs` config only holds
 * the categories now.
 */
class NeedController extends Controller
{
    /**
     * Browse every need around Sukajadi: the same rows the map plots, rendered
     * as text with a free-text search and the category chips.
     */
    public function index(): View
    {
        return view('explore.index', [
            'categories' => config('needs.categories'),
            'needs' => $this->present(Need::all()),
        ]);
    }

    /**
     * Recap of what has been reported so far: totals, a per-category breakdown,
     * and the needs ranked by support.
     */
    public function report(): View
    {
        $needs = $this->present(Need::all());
        $categories = config('needs.categories');

        $perCategory = [];
        $supporters = 0;
        $opportunities = 0;
        $peak = 1;

        foreach ($needs as $need) {
            $category = (string) $need['category'];
            $perCategory[$category] = ($perCategory[$category] ?? 0) + 1;

            if ($perCategory[$category] > $peak) {
                $peak = $perCategory[$category];
            }

            $supporters += (int) $need['supporters'];

            if ($need['opportunity']) {
                $opportunities = $opportunities + 1;
            }
        }

        // Most supported first. Plain insertion sort: `usort` and the spaceship
        // operator are not part of the compiled surface.
        $ranked = [];

        foreach ($needs as $need) {
            $placed = false;
            $next = [];

            foreach ($ranked as $existing) {
                if (! $placed && (int) $need['supporters'] > (int) $existing['supporters']) {
                    $next[] = $need;
                    $placed = true;
                }

                $next[] = $existing;
            }

            if (! $placed) {
                $next[] = $need;
            }

            $ranked = $next;
        }

        return view('explore.report', [
            'categories' => $categories,
            'needs' => $ranked,
            'perCategory' => $perCategory,
            'peak' => $peak,
            'supporters' => $supporters,
            'opportunities' => $opportunities,
        ]);
    }

    /**
     * Store a need submitted from the map. The category is checked against the
     * compiled `needs` config (the FormRequest only proves it is a string).
     */
    public function store(StoreNeedRequest $request): RedirectResponse
    {
        $validated = $request->validated();

        $categoryIds = [];

        foreach (config('needs.categories') as $category) {
            if ((string) $category['id'] !== 'all') {
                $categoryIds[] = (string) $category['id'];
            }
        }

        if (! in_array($validated['category'], $categoryIds, true)) {
            throw ValidationException::withMessages([
                'category' => 'Pilih kategori yang tersedia.',
            ]);
        }

        $user = $request->user();
        $profile = $this->profileFor((string) $user->email, (string) $user->name);

        $region = $this->resolveRegion((float) $validated['latitude'], (float) $validated['longitude']);

        if ($region === null) {
            throw ValidationException::withMessages([
                'region' => 'Titik lokasi berada di luar wilayah layanan nearFind. Pilih titik di wilayah yang terdaftar.',
            ]);
        }

        $accessibleRegionIds = $this->accessibleRegionIds($profile);

        if (count($accessibleRegionIds) === 0) {
            throw ValidationException::withMessages([
                'region' => 'Wilayahmu belum terdeteksi. Izinkan akses lokasi di browser, lalu coba lagi.',
            ]);
        }

        if (! in_array($region['id'], $accessibleRegionIds, true)) {
            throw ValidationException::withMessages([
                'region' => 'Titik kebutuhan berada di '.$region['label'].', di luar wilayahmu. Kamu hanya bisa mengajukan kebutuhan di wilayahmu sendiri.',
            ]);
        }

        $title = trim((string) $validated['title']);
        $location = trim((string) ($validated['location'] ?? ''));

        $need = Need::create([
            'profile_id' => $profile->id,
            'title' => $title,
            'marker_label' => $title,
            'category' => $validated['category'],
            'location' => $location !== '' ? $location : null,
            'description' => trim((string) ($validated['description'] ?? '')) ?: null,
            'area' => trim((string) ($validated['area'] ?? '')) ?: null,
            // The pin the form required: without it the need never reaches the map.
            'latitude' => (float) $validated['latitude'],
            'longitude' => (float) $validated['longitude'],
            'region' => $region['id'],
            'status' => 'aktif',
        ]);

        // Back to the map, not the profile: the visitor just placed a pin and
        // wants to see it land there, with the card open on the new need.
        return redirect()
            ->route('home', ['need' => $need->id])
            ->with('status', 'Kebutuhan “'.$title.'” berhasil diajukan dan sudah tampil di peta.');
    }

    /**
     * Add a "Saya juga butuh" support for a need. Only warga whose home region
     * or visit history includes the need's region may support it; repeated
     * presses are idempotent so a double-tap never inflates the count.
     */
    public function support(Request $request, string $id): JsonResponse|RedirectResponse
    {
        $user = $request->user();
        $profile = $this->profileFor((string) $user->email, (string) $user->name);
        $need = Need::where('id', $id)->first();

        if ($need === null) {
            return $this->supportError($request, 404, 'Kebutuhan tidak ditemukan.');
        }

        $targetRegion = $this->needRegion($need);

        if ($targetRegion === null) {
            return $this->supportError($request, 422, 'Lokasi kebutuhan ini belum jelas sehingga belum bisa didukung.');
        }

        $accessibleRegionIds = $this->accessibleRegionIds($profile);

        if (count($accessibleRegionIds) === 0) {
            return $this->supportError($request, 422, 'Wilayahmu belum terdeteksi. Izinkan akses lokasi di browser agar nearFind bisa memastikan kamu berada di wilayah yang sama.');
        }

        if (! in_array($targetRegion['id'], $accessibleRegionIds, true)) {
            return $this->supportError($request, 422, 'Kamu berada di luar wilayah '.$targetRegion['label'].'. Dukungan hanya bisa diberikan oleh warga atau pengunjung di wilayah tersebut.');
        }

        $existing = NeedSupport::where('need_id', $need->id)
            ->where('profile_id', $profile->id)
            ->first();

        if ($existing !== null) {
            return response()->json([
                'supported' => true,
                'already_supported' => true,
                'supporters' => (int) $need->supporters,
                'message' => 'Kamu sudah mendukung kebutuhan ini.',
            ]);
        }

        NeedSupport::create([
            'need_id' => $need->id,
            'profile_id' => $profile->id,
        ]);

        $need->supporters = ((int) $need->supporters) + 1;
        $need->save();

        return response()->json([
            'supported' => true,
            'already_supported' => false,
            'supporters' => (int) $need->supporters,
            'message' => 'Dukunganmu untuk “'.$need->title.'” tercatat.',
        ]);
    }

    /**
     * Withdraw one of your own submissions. Ownership is checked against the
     * signed-in profile, so a guessed id from someone else is a 404 rather than
     * a silent delete.
     */
    public function destroy(string $id): RedirectResponse
    {
        $user = request()->user();
        $profile = Profile::where('email', $user->email)->first();

        if ($profile === null) {
            abort(404);
        }

        $need = Need::where('id', $id)->first();

        if ($need === null || (int) $need->profile_id !== (int) $profile->id) {
            abort(404);
        }

        $need->delete();

        return redirect()
            ->route('profile')
            ->with('status', 'Pengajuan dihapus.');
    }

    /**
     * Row → plain array, inline: the compiled rung has no surface for an app
     * service class, so the controller produces the shape its views read. The
     * field names are the ones resources/js/app.js consumes for the map.
     *
     * @param  iterable<int, Need>  $needs
     * @return array<int, array<string, mixed>>
     */
    private function present(iterable $needs): array
    {
        $rows = [];

        foreach ($needs as $need) {

            $rows[] = [
                'id' => (string) $need->id,
                'title' => (string) $need->title,
                'marker_label' => (string) ($need->marker_label ?: $need->title),
                'category' => (string) $need->category,
                'location' => (string) ($need->location ?? ''),
                'area' => (string) ($need->area ?? ''),
                'distance_km' => (float) ($need->distance_km ?? 0),
                'supporters' => (int) $need->supporters,
                'created_at' => (string) ($need->created_at ?? ''),
                'description' => (string) ($need->description ?? ''),
                'latitude' => $need->latitude !== null ? (float) $need->latitude : null,
                'longitude' => $need->longitude !== null ? (float) $need->longitude : null,
                'region' => (string) ($need->region ?? ''),
                'opportunity' => (bool) $need->opportunity,
            ];
        }

        return $rows;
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

    /**
     * @return array{id: string, label: string}|null
     */
    private function regionById(string $id): ?array
    {
        foreach (config('needs.regions') as $region) {
            if ((string) $region['id'] === $id) {
                return [
                    'id' => (string) $region['id'],
                    'label' => (string) $region['label'],
                ];
            }
        }

        return null;
    }

    /**
     * @return array{id: string, label: string}|null
     */
    private function needRegion(Need $need): ?array
    {
        if ($need->region !== null && $need->region !== '') {
            $resolved = $this->regionById((string) $need->region);

            if ($resolved !== null) {
                return $resolved;
            }
        }

        if ($need->latitude !== null && $need->longitude !== null) {
            return $this->resolveRegion((float) $need->latitude, (float) $need->longitude);
        }

        return null;
    }

    /**
     * Region ids the profile may contribute in: the home region plus every
     * region recorded in the in-app visit history.
     *
     * @return array<int, string>
     */
    private function accessibleRegionIds(Profile $profile): array
    {
        $ids = [];

        if ($profile->region !== null && $profile->region !== '') {
            $ids[] = (string) $profile->region;
        }

        foreach (ProfileVisit::where('profile_id', $profile->id)->limit(50)->get() as $visit) {
            $regionId = (string) $visit->region;

            if (! in_array($regionId, $ids, true)) {
                $ids[] = $regionId;
            }
        }

        return $ids;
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

    private function supportError(Request $request, int $status, string $message): JsonResponse|RedirectResponse
    {
        if ($request->expectsJson()) {
            return response()->json(['message' => $message], $status);
        }

        return redirect()->route('home')->withErrors(['support' => $message]);
    }
}
