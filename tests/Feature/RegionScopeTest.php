<?php

namespace Tests\Feature;

use App\Models\Profile;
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
            ->assertJsonPath('region.label', 'Kota Bandung');

        $profile = Profile::where('email', self::EMAIL)->firstOrFail();

        $this->assertSame('kota-bandung', $profile->region);
        $this->assertDatabaseHas('profile_visits', [
            'profile_id' => $profile->id,
            'region' => 'kota-bandung',
        ]);
    }

    public function test_first_region_stays_home_and_a_later_region_is_recorded_as_a_visit(): void
    {
        $this->asWarga()
            ->postJson(route('region.store'), [
                'latitude' => '-6.8905',
                'longitude' => '107.5944',
            ])
            ->assertOk();

        $this->asWarga()
            ->postJson(route('region.store'), [
                'latitude' => '-6.8722',
                'longitude' => '107.5425',
            ])
            ->assertOk()
            ->assertJsonPath('region.id', 'kota-cimahi');

        $profile = Profile::where('email', self::EMAIL)->firstOrFail();

        $this->assertSame('kota-bandung', $profile->region);
        $this->assertDatabaseHas('profile_visits', [
            'profile_id' => $profile->id,
            'region' => 'kota-cimahi',
        ]);
        $this->assertDatabaseCount('profile_visits', 2);
    }

    public function test_coordinates_outside_the_service_area_do_not_set_a_region(): void
    {
        $this->asWarga()
            ->postJson(route('region.store'), [
                'latitude' => '-6.2088',
                'longitude' => '106.8456',
            ])
            ->assertOk()
            ->assertJsonPath('region', null);

        $profile = Profile::where('email', self::EMAIL)->firstOrFail();

        $this->assertNull($profile->region);
        $this->assertDatabaseCount('profile_visits', 0);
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
            ->assertJsonPath('region.id', 'kota-bandung');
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
