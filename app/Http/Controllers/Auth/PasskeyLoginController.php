<?php

namespace App\Http\Controllers\Auth;

use App\Auth\PasskeyService;
use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class PasskeyLoginController extends Controller
{
    public function __construct(private readonly PasskeyService $passkeys) {}

    public function options()
    {
        return response()->json($this->passkeys->requestOptions());
    }

    public function store(Request $request)
    {
        $request->validate(['credential' => ['required', 'array']]);

        $passkey = $this->passkeys->verifyAssertion($request->input('credential'));

        Auth::login($passkey->user);
        $request->session()->regenerate();

        return UserResource::make($passkey->user);
    }
}
