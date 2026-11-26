<?php

namespace App\Http\Controllers;

use App\Auth\PasskeyService;
use App\Http\Resources\PasskeyResource;
use App\Models\Passkey;
use Illuminate\Http\Request;

/**
 * 自己的 passkey:列出、新增、刪除(決策 2vsz-2e)。
 */
class PasskeyController extends Controller
{
    public function __construct(private readonly PasskeyService $passkeys) {}

    public function index(Request $request)
    {
        return PasskeyResource::collection($request->user()->passkeys()->orderBy('created_at')->get());
    }

    public function options(Request $request)
    {
        $user = $request->user();

        return response()->json($this->passkeys->creationOptions(
            $user->id,
            $user->email ?? $user->display_name,
            $user->display_name,
            $user->passkeys()->pluck('credential_id')->all(),
        ));
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'credential' => ['required', 'array'],
        ]);

        $verified = $this->passkeys->verifyCreation($data['credential']);

        $passkey = $request->user()->passkeys()->create([
            'name' => $data['name'],
            'credential_id' => $verified['credential_id'],
            'credential_hash' => Passkey::hashCredentialId($verified['credential_id']),
            'public_key' => $verified['public_key'],
            'sign_count' => $verified['sign_count'],
        ]);

        return PasskeyResource::make($passkey)->response()->setStatusCode(201);
    }

    public function destroy(Request $request, string $passkey)
    {
        $request->user()->passkeys()->whereKey($passkey)->firstOrFail()->delete();

        return response()->noContent();
    }
}
