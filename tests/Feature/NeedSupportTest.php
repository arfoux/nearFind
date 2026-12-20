<?php

namespace Tests\Feature;

use App\Models\Need;
use App\Models\NeedSupport;
use App\Models\Profile;
use App\Models\ProfileVisit;
use App\Support\Seal\Sealer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class NeedSupportTest extends TestCase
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
        $this->seedTestRegions();
    }

    public function test_local_warga_can_support_a_need_in_their_region(): void
    {
        $profile = $this->profile(['region' => 'kota-bandung']);
        $need = $this->need(['region' => 'kota-bandung', 'supporters' => 2]);

        $this->asWarga()
            ->postJson(route('needs.support', $need->id))
            ->assertOk()
            ->assertJson([
                'supported' => true,
                'already_supported' => false,
                'supporters' => 3,
            ]);

        $this->assertDatabaseHas('need_supports', [
            'need_id' => $need->id,
            'profile_id' => $profile->id,
        ]);
        $this->assertSame(3, (int) $need->fresh()->supporters);
    }

    public function test_supporting_the_same_need_twice_is_idempotent(): void
    {
        $profile = $this->profile(['region' => 'kota-bandung']);
        $need = $this->need(['region' => 'kota-bandung', 'supporters' => 0]);

        $this->asWarga()->postJson(route('needs.support', $need->id))->assertOk();
        $this->asWarga()
            ->postJson(route('needs.support', $need->id))
            ->assertOk()
            ->assertJson([
                'supported' => true,
                'already_supported' => true,
                'supporters' => 1,
            ]);

        $this->assertSame(1, NeedSupport::where('need_id', $need->id)->where('profile_id', $profile->id)->count());
        $this->assertSame(1, (int) $need->fresh()->supporters);
    }

    public function test_warga_from_another_region_cannot_support_a_need(): void
    {
        $profile = $this->profile(['region' => 'kota-cimahi']);
        $need = $this->need(['region' => 'kota-bandung', 'supporters' => 2]);

        $response = $this->asWarga()->postJson(route('needs.support', $need->id));

        $response->assertStatus(422);
        $this->assertStringContainsString('di luar wilayah Kota Bandung', (string) $response->json('message'));
        $this->assertDatabaseMissing('need_supports', [
            'need_id' => $need->id,
            'profile_id' => $profile->id,
        ]);
        $this->assertSame(2, (int) $need->fresh()->supporters);
    }

    public function test_home_region_does_not_grant_access_to_another_city_without_a_visit(): void
    {
        $this->profile(['region' => 'kota-bandung']);
        $need = $this->need(['region' => 'kota-cimahi']);

        $this->asWarga()
            ->postJson(route('needs.support', $need->id))
            ->assertStatus(422);
    }

    public function test_warga_without_a_detected_region_cannot_support(): void
    {
        $this->profile();
        $need = $this->need(['region' => 'kota-bandung']);

        $response = $this->asWarga()->postJson(route('needs.support', $need->id));

        $response->assertStatus(422);
        $this->assertStringContainsString('belum terdeteksi', (string) $response->json('message'));
        $this->assertDatabaseCount('need_supports', 0);
    }

    public function test_a_recorded_visit_does_not_allow_supporting_a_need_in_that_region(): void
    {
        $profile = $this->profile(['region' => 'kota-bandung']);
        ProfileVisit::create([
            'profile_id' => $profile->id,
            'region' => 'kota-cimahi',
        ]);

        $need = $this->need([
            'region' => 'kota-cimahi',
            'latitude' => -6.8722,
            'longitude' => 107.5425,
        ]);

        $response = $this->asWarga()->postJson(route('needs.support', $need->id));

        $response->assertStatus(422);
        $this->assertStringContainsString('di luar wilayah Kota Cimahi', (string) $response->json('message'));
        $this->assertDatabaseMissing('need_supports', [
            'need_id' => $need->id,
            'profile_id' => $profile->id,
        ]);
        $this->assertSame(0, (int) $need->fresh()->supporters);
    }

    public function test_switching_active_region_changes_which_needs_can_be_supported(): void
    {
        $profile = $this->profile(['region' => 'kota-semarang']);
        $semarangNeed = $this->need([
            'title' => 'Kebutuhan Semarang',
            'region' => 'kota-semarang',
            'latitude' => -6.9904,
            'longitude' => 110.4229,
        ]);

        $this->asWarga()
            ->postJson(route('needs.support', $semarangNeed->id))
            ->assertOk()
            ->assertJsonPath('supported', true);

        $this->asWarga()
            ->postJson(route('region.store'), [
                'latitude' => '-6.8694',
                'longitude' => '109.1402',
            ])
            ->assertOk()
            ->assertJsonPath('region.id', 'kota-tegal');

        $this->assertSame('kota-tegal', $profile->fresh()->region);

        $tegalNeed = $this->need([
            'title' => 'Kebutuhan Tegal',
            'region' => 'kota-tegal',
            'latitude' => -6.8694,
            'longitude' => 109.1402,
        ]);

        $this->asWarga()
            ->postJson(route('needs.support', $tegalNeed->id))
            ->assertOk()
            ->assertJsonPath('supported', true);

        $otherSemarang = $this->need([
            'title' => 'Kebutuhan Semarang Lain',
            'region' => 'kota-semarang',
            'latitude' => -6.9904,
            'longitude' => 110.4229,
        ]);

        $response = $this->asWarga()->postJson(route('needs.support', $otherSemarang->id));

        $response->assertStatus(422);
        $this->assertStringContainsString('di luar wilayah Kota Semarang', (string) $response->json('message'));
        $this->assertDatabaseMissing('need_supports', [
            'need_id' => $otherSemarang->id,
            'profile_id' => $profile->id,
        ]);
    }

    public function test_a_jakarta_warga_can_support_in_jakarta_selatan_only(): void
    {
        $profile = $this->profile(['region' => 'jakarta-selatan']);
        $jakartaNeed = $this->need([
            'title' => 'Kebutuhan Jakarta',
            'region' => 'jakarta-selatan',
            'latitude' => -6.2088,
            'longitude' => 106.8456,
        ]);
        $bandungNeed = $this->need([
            'title' => 'Kebutuhan Bandung',
            'region' => 'kota-bandung',
            'latitude' => -6.8905,
            'longitude' => 107.5944,
        ]);

        $this->asWarga()
            ->postJson(route('needs.support', $jakartaNeed->id))
            ->assertOk()
            ->assertJsonPath('supported', true);

        $response = $this->asWarga()->postJson(route('needs.support', $bandungNeed->id));

        $response->assertStatus(422);
        $this->assertStringContainsString('di luar wilayah Kota Bandung', (string) $response->json('message'));
        $this->assertDatabaseMissing('need_supports', [
            'need_id' => $bandungNeed->id,
            'profile_id' => $profile->id,
        ]);
    }

    public function test_a_failed_lookup_for_a_legacy_need_returns_503_without_a_support(): void
    {
        $this->profile(['region' => 'kota-bandung']);
        $need = $this->need([
            'region' => null,
            'latitude' => -6.8905,
            'longitude' => 107.5944,
        ]);

        $this->nominatimUnavailable = true;

        $this->asWarga()
            ->postJson(route('needs.support', $need->id))
            ->assertStatus(503)
            ->assertJsonPath('message', 'Layanan wilayah sedang tidak tersedia. Coba lagi sebentar.');

        $this->assertDatabaseCount('need_supports', 0);
        $this->assertNull($need->fresh()->region);
    }

    public function test_need_without_a_stored_region_uses_its_coordinates(): void
    {
        $this->profile(['region' => 'kota-bandung']);
        $need = $this->need([
            'region' => null,
            'latitude' => -6.8905,
            'longitude' => 107.5944,
        ]);

        $this->asWarga()
            ->postJson(route('needs.support', $need->id))
            ->assertOk()
            ->assertJsonPath('supporters', 1);

        $this->assertSame('kota-bandung', $need->fresh()->region);
    }

    public function test_legacy_semarang_need_resolves_from_its_coordinates_for_support(): void
    {
        $this->profile(['region' => 'kota-semarang']);
        $need = $this->need([
            'region' => null,
            'latitude' => -6.9904,
            'longitude' => 110.4229,
        ]);

        $this->asWarga()
            ->postJson(route('needs.support', $need->id))
            ->assertOk()
            ->assertJsonPath('supported', true);

        $this->assertSame('kota-semarang', $need->fresh()->region);
    }

    public function test_guest_cannot_support_a_need(): void
    {
        $this->profile(['region' => 'kota-bandung']);
        $need = $this->need(['region' => 'kota-bandung']);

        $this->postJson(route('needs.support', $need->id))->assertUnauthorized();
        $this->assertDatabaseCount('need_supports', 0);
    }

    public function test_supporting_an_unknown_need_returns_404(): void
    {
        $this->profile(['region' => 'kota-bandung']);

        $this->asWarga()
            ->postJson(route('needs.support', '99999'))
            ->assertNotFound();
    }

    public function test_edge_support_route_has_the_same_region_check(): void
    {
        $this->profile(['region' => 'kota-bandung']);
        $need = $this->need(['region' => 'kota-bandung']);

        $this->asWarga()
            ->postJson(route('edge.needs.support', $need->id))
            ->assertOk()
            ->assertJsonPath('supporters', 1);
    }

    public function test_home_page_marks_supported_needs_for_the_signed_in_warga(): void
    {
        $profile = $this->profile(['region' => 'kota-bandung']);
        $need = $this->need(['region' => 'kota-bandung']);

        $this->asWarga()->postJson(route('needs.support', $need->id))->assertOk();

        $this->asWarga()
            ->get(route('home'))
            ->assertOk()
            ->assertViewHas('needs', function (array $needs) use ($need): bool {
                foreach ($needs as $row) {
                    if ((string) $row['id'] === (string) $need->id) {
                        return $row['supported'] === true;
                    }
                }

                return false;
            });

        $this->assertDatabaseHas('need_supports', [
            'need_id' => $need->id,
            'profile_id' => $profile->id,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function profile(array $overrides = []): Profile
    {
        return Profile::create(array_merge([
            'email' => self::EMAIL,
            'name' => self::NAME,
            'username' => 'warga_uji',
        ], $overrides));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function need(array $overrides = []): Need
    {
        $owner = Profile::where('username', 'pemilik_kebutuhan')->first()
            ?? Profile::create([
                'email' => 'pemilik@nearfind.test',
                'name' => 'Pemilik Kebutuhan',
                'username' => 'pemilik_kebutuhan',
                'region' => 'kota-bandung',
            ]);

        return Need::create(array_merge([
            'profile_id' => $owner->id,
            'title' => 'Kebutuhan untuk didukung',
            'marker_label' => 'Kebutuhan untuk didukung',
            'category' => 'repair',
            'latitude' => -6.8905,
            'longitude' => 107.5944,
            'region' => 'kota-bandung',
            'supporters' => 0,
            'status' => 'aktif',
        ], $overrides));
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
