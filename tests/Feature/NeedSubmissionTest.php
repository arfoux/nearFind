<?php

namespace Tests\Feature;

use App\Models\Need;
use App\Models\Profile;
use App\Models\ProfileVisit;
use App\Models\Region;
use App\Support\Seal\Sealer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class NeedSubmissionTest extends TestCase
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

    public function test_authenticated_home_renders_the_submission_form_without_the_login_gate(): void
    {
        $this->asWarga()
            ->get(route('home'))
            ->assertOk()
            ->assertViewHas('authenticated', true)
            ->assertSee('id="submit-sheet"', false)
            ->assertSee('Ajukan kebutuhan')
            ->assertDontSee('id="login-gate"', false)
            ->assertDontSee('Masuk untuk melanjutkan');
    }

    public function test_guests_are_redirected_to_the_auth_page_before_submitting_a_need(): void
    {
        $this->post(route('needs.store'), [
            'title' => 'Jasa servis kipas angin',
            'category' => 'repair',
        ])->assertRedirect(route('login'));

        $this->assertDatabaseCount('needs', 0);
    }

    public function test_a_warga_can_submit_a_need_and_it_lands_in_the_database(): void
    {
        $this->asWarga()
            ->postJson(route('region.store'), [
                'latitude' => '-6.895',
                'longitude' => '107.595',
            ])
            ->assertOk()
            ->assertJsonPath('region.id', 'kota-bandung');

        $response = $this->asWarga()->post(route('needs.store'), [
            'title' => 'Jasa servis kipas angin',
            'category' => 'repair',
            'latitude' => '-6.8912',
            'longitude' => '107.5931',
            'area' => 'Sukajadi, Bandung',
            'location' => 'Jl. Sukajadi 5',
            'description' => 'Kipas angin warga rusak, butuh teknisi dekat.',
        ]);

        // Lands back on the map with the new pin, not on the profile page.
        $created = Need::where('title', 'Jasa servis kipas angin')->first();
        $response->assertRedirect(route('home', ['need' => $created->id]));

        $profile = Profile::where('email', self::EMAIL)->first();

        $this->assertNotNull($profile);
        $this->assertDatabaseHas('needs', [
            'profile_id' => $profile->id,
            'title' => 'Jasa servis kipas angin',
            'marker_label' => 'Jasa servis kipas angin',
            'category' => 'repair',
            'location' => 'Jl. Sukajadi 5',
            'description' => 'Kipas angin warga rusak, butuh teknisi dekat.',
            'area' => 'Sukajadi, Bandung',
            'latitude' => -6.8912,
            'longitude' => 107.5931,
            'region' => 'kota-bandung',
            'status' => 'aktif',
        ]);

        // The new row is what the public pages read, not the config.
        $this->asWarga()
            ->get(route('profile'))
            ->assertOk()
            ->assertSee('Jasa servis kipas angin');
        $this->get(route('needs.index'))->assertOk()->assertSee('Jasa servis kipas angin');
    }

    public function test_a_submitted_need_reuses_the_existing_profile(): void
    {
        $profile = Profile::create([
            'email' => self::EMAIL,
            'name' => self::NAME,
            'username' => 'warga_uji',
            'region' => 'kota-bandung',
        ]);

        $this->asWarga()
            ->post(route('needs.store'), [
                'title' => 'Warung kopi keliling',
                'category' => 'culinary',
                'latitude' => '-6.89',
                'longitude' => '107.59',
            ])
            ->assertRedirect(route('home', ['need' => Need::where('title', 'Warung kopi keliling')->first()->id]));

        $need = Need::where('title', 'Warung kopi keliling')->first();

        $this->assertNotNull($need);
        $this->assertSame($profile->id, $need->profile_id);
        $this->assertSame('kota-bandung', $need->region);
        $this->assertDatabaseCount('profiles', 1);
    }

    public function test_a_warga_cannot_submit_a_need_outside_their_region(): void
    {
        Profile::create([
            'email' => self::EMAIL,
            'name' => self::NAME,
            'username' => 'warga_uji',
            'region' => 'kota-bandung',
        ]);

        $this->asWarga()
            ->from(route('home'))
            ->post(route('needs.store'), [
                'title' => 'Kebutuhan di kota lain',
                'category' => 'repair',
                'latitude' => '-6.8722',
                'longitude' => '107.5425',
            ])
            ->assertRedirect(route('home'))
            ->assertSessionHasErrors('region');

        $this->assertDatabaseCount('needs', 0);
    }

    public function test_a_recorded_visit_does_not_grant_submission_access_to_that_region(): void
    {
        $profile = Profile::create([
            'email' => self::EMAIL,
            'name' => self::NAME,
            'username' => 'warga_uji',
            'region' => 'kota-bandung',
        ]);

        ProfileVisit::create([
            'profile_id' => $profile->id,
            'region' => 'kota-cimahi',
        ]);

        $this->asWarga()
            ->from(route('home'))
            ->post(route('needs.store'), [
                'title' => 'Kebutuhan selama berkunjung',
                'category' => 'repair',
                'latitude' => '-6.8722',
                'longitude' => '107.5425',
            ])
            ->assertRedirect(route('home'))
            ->assertSessionHasErrors('region');

        $this->assertStringContainsString('Kota Bandung', (string) session('errors')->getBag('default')->first('region'));
        $this->assertDatabaseCount('needs', 0);
        $this->assertSame('kota-bandung', $profile->fresh()->region);
    }

    public function test_a_warga_can_submit_anywhere_inside_their_kota_boundary(): void
    {
        $profile = Profile::create([
            'email' => self::EMAIL,
            'name' => self::NAME,
            'username' => 'warga_uji',
            'region' => 'kota-bandung',
        ]);

        $this->asWarga()
            ->post(route('needs.store'), [
                'title' => 'Kebutuhan di ujung kota',
                'category' => 'repair',
                'latitude' => '-6.95',
                'longitude' => '107.70',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('needs', [
            'profile_id' => $profile->id,
            'title' => 'Kebutuhan di ujung kota',
            'region' => 'kota-bandung',
        ]);
    }

    public function test_a_warga_in_semarang_can_submit_a_need_in_kota_semarang(): void
    {
        $this->asWarga()
            ->postJson(route('region.store'), [
                'latitude' => '-6.9904',
                'longitude' => '110.4229',
            ])
            ->assertOk()
            ->assertJsonPath('region.id', 'kota-semarang');

        $this->asWarga()
            ->post(route('needs.store'), [
                'title' => 'Kebutuhan di Semarang',
                'category' => 'repair',
                'latitude' => '-7.005',
                'longitude' => '110.438',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('needs', [
            'title' => 'Kebutuhan di Semarang',
            'region' => 'kota-semarang',
        ]);
        $this->assertSame('kota-semarang', Profile::where('email', self::EMAIL)->firstOrFail()->region);
    }

    public function test_a_warga_who_moved_from_semarang_to_tegal_can_only_submit_in_tegal(): void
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
            ->assertJsonPath('region.id', 'kota-tegal');

        $tegal = $this->asWarga()
            ->post(route('needs.store'), [
                'title' => 'Kebutuhan di Tegal',
                'category' => 'repair',
                'latitude' => '-6.8694',
                'longitude' => '109.1402',
            ]);

        $tegalNeed = Need::where('title', 'Kebutuhan di Tegal')->firstOrFail();
        $tegal->assertRedirect(route('home', ['need' => $tegalNeed->id]));
        $this->assertSame('kota-tegal', $tegalNeed->region);

        $this->asWarga()
            ->from(route('home'))
            ->post(route('needs.store'), [
                'title' => 'Kebutuhan lama di Semarang',
                'category' => 'repair',
                'latitude' => '-6.9904',
                'longitude' => '110.4229',
            ])
            ->assertRedirect(route('home'))
            ->assertSessionHasErrors('region');

        $this->assertStringContainsString('Kota Tegal', (string) session('errors')->getBag('default')->first('region'));
        $this->assertDatabaseMissing('needs', ['title' => 'Kebutuhan lama di Semarang']);
        $this->assertSame(1, Need::count());
        $this->assertSame('kota-tegal', Profile::where('email', self::EMAIL)->firstOrFail()->region);
    }

    public function test_a_warga_in_cimahi_can_submit_in_kota_cimahi_and_not_in_bandung(): void
    {
        $this->asWarga()
            ->postJson(route('region.store'), [
                'latitude' => '-6.8722',
                'longitude' => '107.5425',
            ])
            ->assertOk()
            ->assertJsonPath('region.id', 'kota-cimahi');

        $this->asWarga()
            ->post(route('needs.store'), [
                'title' => 'Kebutuhan di Cimahi',
                'category' => 'repair',
                'latitude' => '-6.8722',
                'longitude' => '107.5425',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('needs', [
            'title' => 'Kebutuhan di Cimahi',
            'region' => 'kota-cimahi',
        ]);

        $this->asWarga()
            ->from(route('home'))
            ->post(route('needs.store'), [
                'title' => 'Kebutuhan di Bandung',
                'category' => 'repair',
                'latitude' => '-6.8905',
                'longitude' => '107.5944',
            ])
            ->assertRedirect(route('home'))
            ->assertSessionHasErrors('region');

        $this->assertDatabaseMissing('needs', ['title' => 'Kebutuhan di Bandung']);
        $this->assertSame(1, Need::count());
    }

    public function test_a_warga_in_jakarta_can_submit_a_need_in_jakarta_selatan(): void
    {
        $this->asWarga()
            ->postJson(route('region.store'), [
                'latitude' => '-6.2088',
                'longitude' => '106.8456',
            ])
            ->assertOk()
            ->assertJsonPath('region.id', 'jakarta-selatan')
            ->assertJsonPath('region.label', 'Jakarta Selatan');

        $this->asWarga()
            ->post(route('needs.store'), [
                'title' => 'Kebutuhan di Jakarta Selatan',
                'category' => 'repair',
                'latitude' => '-6.2088',
                'longitude' => '106.8456',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('needs', [
            'title' => 'Kebutuhan di Jakarta Selatan',
            'region' => 'jakarta-selatan',
        ]);
        $this->assertSame('jakarta-selatan', Profile::where('email', self::EMAIL)->firstOrFail()->region);
    }

    public function test_a_lookup_failure_during_submission_returns_a_safe_region_error(): void
    {
        $profile = Profile::create([
            'email' => self::EMAIL,
            'name' => self::NAME,
            'username' => 'warga_uji',
            'region' => 'kota-bandung',
        ]);

        Region::where('id', 'kota-bandung')->update(['boundary' => null]);

        $this->nominatimUnavailable = true;

        $this->asWarga()
            ->from(route('home'))
            ->post(route('needs.store'), [
                'title' => 'Kebutuhan saat layanan wilayah padam',
                'category' => 'repair',
                'latitude' => '-6.89',
                'longitude' => '107.59',
            ])
            ->assertRedirect(route('home'))
            ->assertSessionHasErrors('region');

        $this->assertSame(
            'Layanan wilayah sedang tidak tersedia. Coba lagi sebentar.',
            session('errors')->getBag('default')->first('region'),
        );
        $this->assertDatabaseCount('needs', 0);
        $this->assertSame('kota-bandung', $profile->fresh()->region);
    }

    public function test_a_warga_without_a_detected_region_cannot_submit_a_need(): void
    {
        Profile::create([
            'email' => self::EMAIL,
            'name' => self::NAME,
            'username' => 'warga_uji',
        ]);

        $this->asWarga()
            ->from(route('home'))
            ->post(route('needs.store'), [
                'title' => 'Kebutuhan tanpa wilayah',
                'category' => 'repair',
                'latitude' => '-6.89',
                'longitude' => '107.59',
            ])
            ->assertRedirect(route('home'))
            ->assertSessionHasErrors('region');

        $this->assertDatabaseCount('needs', 0);
    }

    public function test_a_need_outside_the_service_area_is_rejected_even_for_a_local_warga(): void
    {
        Profile::create([
            'email' => self::EMAIL,
            'name' => self::NAME,
            'username' => 'warga_uji',
            'region' => 'kota-bandung',
        ]);

        $this->asWarga()
            ->from(route('home'))
            ->post(route('needs.store'), [
                'title' => 'Kebutuhan luar jangkauan layanan',
                'category' => 'repair',
                'latitude' => '-6.2088',
                'longitude' => '106.8456',
            ])
            ->assertRedirect(route('home'))
            ->assertSessionHasErrors('region');

        $this->assertDatabaseCount('needs', 0);
    }

    public function test_the_category_must_be_one_of_the_configured_ones(): void
    {
        $this->asWarga()
            ->from(route('home'))
            ->post(route('needs.store'), [
                'title' => 'Kebutuhan tanpa kategori',
                'category' => 'tidak-ada',
                'latitude' => '-6.89',
                'longitude' => '107.59',
            ])
            ->assertRedirect(route('home'))
            ->assertSessionHasErrors('category');

        $this->assertDatabaseCount('needs', 0);
    }

    public function test_the_title_is_too_short(): void
    {
        $this->asWarga()
            ->from(route('home'))
            ->post(route('needs.store'), [
                'title' => 'ab',
                'category' => 'repair',
                'latitude' => '-6.89',
                'longitude' => '107.59',
            ])
            ->assertRedirect(route('home'))
            ->assertSessionHasErrors('title');

        $this->assertDatabaseCount('needs', 0);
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

    public function test_a_submission_without_a_pin_is_rejected(): void
    {
        $this->asWarga()
            ->from(route('home'))
            ->post(route('needs.store'), [
                'title' => 'Kebutuhan tanpa titik lokasi',
                'category' => 'repair',
            ])
            ->assertRedirect(route('home'))
            ->assertSessionHasErrors(['latitude', 'longitude']);

        // A row without coordinates can never be plotted, so it must not exist.
        $this->assertDatabaseCount('needs', 0);
    }

    public function test_a_pin_outside_the_map_is_rejected(): void
    {
        $this->asWarga()
            ->from(route('home'))
            ->post(route('needs.store'), [
                'title' => 'Kebutuhan di luar jangkauan',
                'category' => 'repair',
                'latitude' => '91',
                'longitude' => '107.59',
            ])
            ->assertRedirect(route('home'))
            ->assertSessionHasErrors('latitude');

        $this->assertDatabaseCount('needs', 0);
    }

    public function test_a_warga_can_withdraw_their_own_submission(): void
    {
        $profile = Profile::create([
            'email' => self::EMAIL,
            'name' => self::NAME,
            'username' => 'warga_uji',
        ]);

        $need = Need::create([
            'profile_id' => $profile->id,
            'title' => 'Kebutuhan untuk dihapus',
            'marker_label' => 'Kebutuhan untuk dihapus',
            'category' => 'repair',
            'latitude' => -6.89,
            'longitude' => 107.59,
            'status' => 'aktif',
        ]);

        $this->asWarga()
            ->delete(route('needs.destroy', $need->id))
            ->assertRedirect(route('profile'))
            ->assertSessionHas('status', 'Pengajuan dihapus.');

        $this->assertDatabaseMissing('needs', ['id' => $need->id]);
    }

    public function test_a_warga_cannot_withdraw_someone_elses_submission(): void
    {
        Profile::create([
            'email' => self::EMAIL,
            'name' => self::NAME,
            'username' => 'warga_uji',
        ]);

        $other = Profile::create([
            'email' => 'lain@nearfind.test',
            'name' => 'Warga Lain',
            'username' => 'warga_lain',
        ]);

        $need = Need::create([
            'profile_id' => $other->id,
            'title' => 'Milik orang lain',
            'marker_label' => 'Milik orang lain',
            'category' => 'repair',
            'latitude' => -6.89,
            'longitude' => 107.59,
            'status' => 'aktif',
        ]);

        $this->asWarga()->delete(route('needs.destroy', $need->id))->assertNotFound();

        $this->assertDatabaseHas('needs', ['id' => $need->id]);
    }

    public function test_a_guest_cannot_withdraw_a_submission(): void
    {
        $owner = Profile::create([
            'email' => 'pemilik@nearfind.test',
            'name' => 'Pemilik',
            'username' => 'pemilik',
        ]);

        $need = Need::create([
            'profile_id' => $owner->id,
            'title' => 'Tidak boleh dihapus tamu',
            'marker_label' => 'Tidak boleh dihapus tamu',
            'category' => 'repair',
            'latitude' => -6.89,
            'longitude' => 107.59,
            'status' => 'aktif',
        ]);

        $this->delete(route('needs.destroy', $need->id))->assertRedirect(route('login'));

        $this->assertDatabaseHas('needs', ['id' => $need->id]);
    }
}
