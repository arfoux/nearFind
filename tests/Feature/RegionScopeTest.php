<?php

namespace Tests\Feature;

use App\Models\Profile;
use App\Models\Region;
use App\Support\Seal\Sealer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class RegionScopeTest extends TestCase
{
    use RefreshDatabase;

    private const COOKIE = 'nearfind_seal';

    private const EMAIL = 'warga@nearfind.test';

    private const NAME = 'Warga Uji';

    private const KEY = 'AAECAwQFBgcICQoLDA0ODxAREhMUFRYXGBkaGxwdHh8';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'seal.issuer' => 'example-app',
            'seal.audience' => 'web',
            'seal.current_key_id' => '2026-05',
            'seal.keys' => ['2026-05' => self::KEY],
            'seal.clock_tolerance' => 0,
            'seal.max_token_size' => 16384,
            'seal.session.cookie' => self::COOKIE,
            'seal.auth.email' => self::EMAIL,
            'seal.auth.name' => self::NAME,
            'seal.auth.password_hash' => Hash::make('nearfind'),
        ]);

        $this->fakeNominatim();
    }

    public function test_authenticated_warga_gets_a_region_from_bandung_coordinates(): void
    {
        $this->asWarga()
            ->postJson(route('region.store'), [
                'latitude' => '-6.8905',
                'longitude' => '107.5944',
            ])
            ->assertOk()
            ->assertJsonPath('region.id', 'kota-bandung')
            ->assertJsonPath('region.label', 'Kota Bandung')
            ->assertJsonPath('region.boundary.type', 'Polygon');

        $profile = Profile::where('email', self::EMAIL)->firstOrFail();

        $this->assertSame('kota-bandung', $profile->region);
        $this->assertDatabaseHas('profile_visits', [
            'profile_id' => $profile->id,
            'region' => 'kota-bandung',
        ]);

        // The boundary is fetched lazily and cached on the region row.
        $region = Region::where('id', 'kota-bandung')->firstOrFail();
        $this->assertNotNull($region->boundary);
        $this->assertSame('Polygon', json_decode($region->boundary, true)['type']);
    }

    public function test_each_city_resolves_from_its_own_coordinates(): void
    {
        $cases = [
            ['-6.9904', '110.4229', 'kota-semarang', 'Kota Semarang'],
            ['-6.8694', '109.1402', 'kota-tegal', 'Kota Tegal'],
            ['-6.2088', '106.8456', 'jakarta-selatan', 'Jakarta Selatan'],
            ['-6.8722', '107.5425', 'kota-cimahi', 'Kota Cimahi'],
            ['-6.8905', '107.5944', 'kota-bandung', 'Kota Bandung'],
        ];

        foreach ($cases as [$latitude, $longitude, $id, $label]) {
            $this->asWarga()
                ->postJson(route('region.store'), [
                    'latitude' => $latitude,
                    'longitude' => $longitude,
                ])
                ->assertOk()
                ->assertJsonPath('region.id', $id)
                ->assertJsonPath('region.label', $label);

            $this->assertSame($id, Profile::where('email', self::EMAIL)->firstOrFail()->region);
        }
    }

    public function test_moving_updates_the_active_region_while_visits_stay_as_history(): void
    {
        $this->asWarga()
            ->postJson(route('region.store'), [
                'latitude' => '-6.9904',
                'longitude' => '110.4229',
            ])
            ->assertOk()
            ->assertJsonPath('region.id', 'kota-semarang');

        $this->asWarga()
            ->postJson(route('region.store'), [
                'latitude' => '-6.8694',
                'longitude' => '109.1402',
            ])
            ->assertOk()
            ->assertJsonPath('region.id', 'kota-tegal')
            ->assertJsonPath('region.label', 'Kota Tegal');

        $profile = Profile::where('email', self::EMAIL)->firstOrFail();

        $this->assertSame('kota-tegal', $profile->region);
        $this->assertDatabaseHas('profile_visits', [
            'profile_id' => $profile->id,
            'region' => 'kota-semarang',
        ]);
        $this->assertDatabaseHas('profile_visits', [
            'profile_id' => $profile->id,
            'region' => 'kota-tegal',
        ]);
        $this->assertDatabaseCount('profile_visits', 2);
    }

    public function test_bandung_to_cimahi_updates_the_active_region(): void
    {
        $this->asWarga()
            ->postJson(route('region.store'), [
                'latitude' => '-6.8905',
                'longitude' => '107.5944',
            ])
            ->assertOk()
            ->assertJsonPath('region.id', 'kota-bandung');

        $this->asWarga()
            ->postJson(route('region.store'), [
                'latitude' => '-6.8722',
                'longitude' => '107.5425',
            ])
            ->assertOk()
            ->assertJsonPath('region.id', 'kota-cimahi')
            ->assertJsonPath('region.label', 'Kota Cimahi');

        $profile = Profile::where('email', self::EMAIL)->firstOrFail();

        $this->assertSame('kota-cimahi', $profile->region);
        $this->assertDatabaseCount('profile_visits', 2);
    }

    public function test_coordinates_outside_any_administrative_city_clear_the_active_region(): void
    {
        $this->asWarga()
            ->postJson(route('region.store'), [
                'latitude' => '-6.9904',
                'longitude' => '110.4229',
            ])
            ->assertOk()
            ->assertJsonPath('region.id', 'kota-semarang');

        $this->asWarga()
            ->postJson(route('region.store'), [
                'latitude' => '-2',
                'longitude' => '110',
            ])
            ->assertOk()
            ->assertJsonPath('region', null)
            ->assertJsonPath('message', 'Lokasimu tidak berada di wilayah administratif kota/kabupaten yang dikenali.');

        $profile = Profile::where('email', self::EMAIL)->firstOrFail();

        $this->assertNull($profile->region);
        $this->assertDatabaseCount('profile_visits', 1);
    }

    public function test_geocoder_failure_returns_a_safe_error_and_keeps_the_active_region(): void
    {
        $profile = Profile::create([
            'email' => self::EMAIL,
            'name' => self::NAME,
            'username' => 'warga_uji',
            'region' => 'kota-semarang',
        ]);

        $this->nominatimUnavailable = true;

        $this->asWarga()
            ->postJson(route('region.store'), [
                'latitude' => '-6.8905',
                'longitude' => '107.5944',
            ])
            ->assertStatus(503)
            ->assertJsonPath('region', null)
            ->assertJsonPath('message', 'Layanan wilayah sedang tidak tersedia. Coba lagi sebentar.');

        $this->assertSame('kota-semarang', $profile->fresh()->region);
    }

    public function test_guest_cannot_record_a_region(): void
    {
        $this->postJson(route('region.store'), [
            'latitude' => '-6.89',
            'longitude' => '107.59',
        ])->assertUnauthorized();

        $this->assertDatabaseCount('profile_visits', 0);
    }

    public function test_region_coordinates_must_be_valid(): void
    {
        $this->asWarga()
            ->postJson(route('region.store'), [
                'latitude' => 'bukan-angka',
                'longitude' => '200',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['latitude', 'longitude']);
    }

    public function test_edge_route_records_the_same_region(): void
    {
        $this->asWarga()
            ->postJson(route('edge.region.store'), [
                'latitude' => '-6.8905',
                'longitude' => '107.5944',
            ])
            ->assertOk()
            ->assertJsonPath('region.id', 'kota-bandung')
            ->assertJsonPath('region.boundary.type', 'Polygon');
    }

    private function asWarga(): static
    {
        return $this->withCredentials()->withUnencryptedCookie(self::COOKIE, $this->validToken());
    }

    private function validToken(): string
    {
        return app(Sealer::class)->seal(Sealer::PURPOSE_SESSION, [
            'email' => self::EMAIL,
            'name' => self::NAME,
        ], '1h');
    }
}
