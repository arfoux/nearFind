<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\RegisterRequest;
use App\Models\Profile;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class RegisterController extends Controller
{
    public function store(RegisterRequest $request): RedirectResponse
    {
        $email = Str::lower(trim((string) $request->input('email')));
        $name = trim((string) $request->input('name'));
        $password = (string) $request->input('password');

        if (Profile::where('email', $email)->first() !== null) {
            throw ValidationException::withMessages([
                'email' => 'Email ini sudah terdaftar. Coba masuk atau pakai email lain.',
            ]);
        }

        // `Profile::create([...])` rather than `new Profile` + writes: the
        // compiled rung has the query builder, not the Eloquent instance, so a
        // bare `new Profile()` raises LW002 and takes the whole POST route with
        // it (the GET keeps answering, which is how it stays quiet).
        $profile = Profile::create([
            'email' => $email,
            'name' => $name,
            'username' => $this->uniqueUsername($email),
            'password_hash' => Hash::make($password),
            'notification_preferences' => [
                'need_updates' => true,
                'support_activity' => true,
                'weekly_digest' => false,
            ],
        ]);

        // Registration is active immediately: there is no verification mail to
        // wait for, so the account is usable the moment it is created. Written
        // as a formatted string: `now()` is a Carbon stub at the edge, and the
        // column stores a plain datetime.
        $profile->email_verified_at = now()->format('Y-m-d H:i:s');
        $profile->save();

        $target = (string) $request->input('redirect', '');
        $parameters = $target !== '' && str_starts_with($target, '/') && ! str_starts_with($target, '//')
            ? ['redirect' => $target]
            : [];

        return redirect()
            ->route('login', $parameters)
            ->with('status', 'Akun berhasil dibuat. Silakan masuk.');
    }

    /**
     * A unique handle: the local part filtered to `[a-z0-9._-]`, then a numeric
     * suffix while the base is taken. Written with the compiled surface (no
     * fluent `Str::of()`), and it never trips the unique index on
     * `profiles.username` — two people called john@ may register in a row.
     */
    private function uniqueUsername(string $email): string
    {
        $raw = strtolower(Str::before($email, '@'));
        $base = '';

        for ($i = 0; $i < strlen($raw); $i++) {
            $ch = substr($raw, $i, 1);

            if (($ch >= 'a' && $ch <= 'z') || ($ch >= '0' && $ch <= '9') || $ch === '.' || $ch === '_' || $ch === '-') {
                $base .= $ch;
            }
        }

        $base = trim($base, '._-');

        if ($base === '') {
            $base = 'pengguna';
        }

        $base = substr($base, 0, 24);

        $username = $base;
        $suffix = 1;

        while (Profile::where('username', $username)->first() !== null) {
            $suffix++;
            $username = $base.$suffix;
        }

        return $username;
    }
}
