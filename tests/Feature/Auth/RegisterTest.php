<?php

namespace Tests\Feature\Auth;

use App\Models\Profile;
use App\Support\Seal\Sealer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class RegisterTest extends TestCase
{
    use RefreshDatabase;

    private const COOKIE = 'nearfind_seal';

    private const BOOTSTRAP_EMAIL = 'pengurus@nearfind.test';

    private const KEY = 'AAECAwQFBgcICQoLDA0ODxAREhMUFRYXGBkaGxwdHh8';

    private const PASSWORD = 'rahasia123';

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
            'seal.session.ttl' => '12h',
            'seal.session.remember_ttl' => '30d',
            'seal.auth.email' => self::BOOTSTRAP_EMAIL,
            'seal.auth.name' => 'nearFind',
            'seal.auth.password_hash' => Hash::make('kata-sandi-pengurus'),
        ]);
    }

    public function test_the_auth_page_opens_the_register_tab_for_guests(): void
    {
        $this->get(route('login', ['mode' => 'daftar']))
            ->assertOk()
            ->assertSee('data-auth-initial="register"', false)
            ->assertSee('Ulangi kata sandi');
    }

    public function test_guests_are_redirected_away_from_the_auth_page_when_signed_in(): void
    {
        $this->withUnencryptedCookie(self::COOKIE, $this->bootstrapToken())
            ->get(route('login', ['mode' => 'daftar']))
            ->assertRedirect(route('home'));
    }

    public function test_registration_creates_an_active_account(): void
    {
        $this->post(route('auth.register'), [
            'name' => ' Siti Rahma ',
            'email' => ' Siti.Rahma@Example.ID ',
            'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
        ])
            ->assertRedirect(route('login'))
            ->assertSessionHas('status', 'Akun berhasil dibuat. Silakan masuk.');

        $profile = Profile::where('email', 'siti.rahma@example.id')->first();
        $this->assertNotNull($profile);
        $this->assertSame('Siti Rahma', $profile->name);
        $this->assertSame('siti.rahma', $profile->username);
        $this->assertTrue($profile->hasVerifiedEmail());
        $this->assertNull($profile->email_verification_token);
        $this->assertTrue(Hash::check(self::PASSWORD, (string) $profile->password_hash));
    }

    public function test_a_new_account_can_sign_in_immediately(): void
    {
        $this->post(route('auth.register'), [
            'name' => 'Siti Rahma',
            'email' => 'siti@example.id',
            'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
        ])->assertRedirect(route('login'));

        $response = $this->post(route('auth.login'), [
            'email' => 'siti@example.id',
            'password' => self::PASSWORD,
        ]);

        $response->assertRedirect(route('home'));
        $response->assertCookie(self::COOKIE);

        $cookie = $response->getCookie(self::COOKIE, false);
        $this->assertNotNull($cookie);

        $this->withUnencryptedCookie(self::COOKIE, (string) $cookie->getValue())
            ->get(route('profile'))
            ->assertOk()
            ->assertSee('Siti Rahma')
            ->assertSee('siti@example.id');
    }

    public function test_a_duplicate_email_is_refused_case_insensitively(): void
    {
        $payload = [
            'name' => 'Siti Rahma',
            'email' => 'siti@example.id',
            'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
        ];

        $this->post(route('auth.register'), $payload)->assertRedirect(route('login'));

        $this->from(route('login'))->post(route('auth.register'), [
            'name' => 'Siti Lain',
            'email' => 'SITI@example.id',
            'password' => 'lain-sekali',
            'password_confirmation' => 'lain-sekali',
        ])->assertSessionHasErrors('email');

        $this->assertSame(1, Profile::where('email', 'siti@example.id')->count());

        $profile = Profile::where('email', 'siti@example.id')->first();
        $this->assertNotNull($profile);
        $this->assertTrue(Hash::check(self::PASSWORD, (string) $profile->password_hash));
    }

    public function test_registration_validates_the_input(): void
    {
        $this->from(route('login'))->post(route('auth.register'), [
            'name' => '',
            'email' => 'bukan-email',
            'password' => 'pendek',
            'password_confirmation' => 'beda-sekali',
        ])->assertSessionHasErrors(['name', 'email', 'password']);

        $this->assertSame(0, Profile::count());
    }

    public function test_usernames_are_unique_when_local_parts_collide(): void
    {
        $this->post(route('auth.register'), [
            'name' => 'Siti Satu',
            'email' => 'siti@one.id',
            'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
        ])->assertRedirect(route('login'));

        $this->post(route('auth.register'), [
            'name' => 'Siti Dua',
            'email' => 'siti@two.id',
            'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
        ])->assertRedirect(route('login'));

        $this->assertSame('siti', Profile::where('email', 'siti@one.id')->first()?->username);
        $this->assertSame('siti2', Profile::where('email', 'siti@two.id')->first()?->username);
    }

    public function test_registration_keeps_a_safe_redirect_target(): void
    {
        $this->post(route('auth.register'), [
            'name' => 'Siti Rahma',
            'email' => 'siti@example.id',
            'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
            'redirect' => '/profile',
        ])->assertRedirect(route('login', ['redirect' => '/profile']));

        $this->post(route('auth.register'), [
            'name' => 'Budi Santoso',
            'email' => 'budi@example.id',
            'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
            'redirect' => '//evil.test/profile',
        ])->assertRedirect(route('login'));

        $this->assertSame(2, Profile::count());
    }

    public function test_registration_is_available_on_the_edge_route(): void
    {
        $this->post(route('edge.register'), [
            'name' => 'Siti Rahma',
            'email' => 'siti@example.id',
            'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
        ])->assertRedirect(route('login'));

        $this->assertSame(1, Profile::where('email', 'siti@example.id')->count());
    }

    public function test_the_bootstrap_credential_still_signs_in(): void
    {
        $this->post(route('auth.login'), [
            'email' => self::BOOTSTRAP_EMAIL,
            'password' => 'kata-sandi-pengurus',
        ])->assertRedirect(route('home'))->assertCookie(self::COOKIE);
    }

    public function test_a_row_that_squats_the_bootstrap_address_cannot_take_it_over(): void
    {
        // Registering that address is allowed on purpose: the compiled register
        // path cannot read the `seal` group to refuse it. The row is inert —
        // login answers the deployment binding first for its own address.
        $this->post(route('auth.register'), [
            'name' => 'Penyusup',
            'email' => self::BOOTSTRAP_EMAIL,
            'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
        ])->assertRedirect(route('login'));

        $this->assertSame(1, Profile::where('email', self::BOOTSTRAP_EMAIL)->count());

        $this->post(route('auth.login'), [
            'email' => self::BOOTSTRAP_EMAIL,
            'password' => self::PASSWORD,
        ])->assertSessionHasErrors('email');

        $this->post(route('auth.login'), [
            'email' => self::BOOTSTRAP_EMAIL,
            'password' => 'kata-sandi-pengurus',
        ])->assertRedirect(route('home'))->assertCookie(self::COOKIE);
    }

    private function bootstrapToken(): string
    {
        return app(Sealer::class)->seal(Sealer::PURPOSE_SESSION, [
            'email' => self::BOOTSTRAP_EMAIL,
            'name' => 'nearFind',
        ], Sealer::durationToMilliseconds('12h'));
    }
}
