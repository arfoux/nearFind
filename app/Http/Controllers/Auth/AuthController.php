<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\View\View;

class AuthController extends Controller
{
    /**
     * One screen, two ways in: the sign-in and register forms share the page
     * and switch client-side, so the visitor can move between them without a
     * reload. Registration was removed once; the page opens on the sign-in tab
     * unless a `?mode=daftar` / `?mode=register` request asks for the register
     * form (which is also what a failed registration redirects back to).
     */
    public function create(Request $request): View
    {
        $initialMode = in_array($request->query('mode'), ['daftar', 'register'], true)
            ? 'register'
            : 'login';

        return view('auth.index', ['initialMode' => $initialMode]);
    }
}
