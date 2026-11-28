<?php

namespace App\Http\Controllers;

use App\Auth\PasskeyService;
use App\Http\Resources\AccountLinkResource;
use App\Models\AccountLink;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * 自己加裝置(決策 9vsz-3):已登入的人(受邀者與擁有者都可以,9vsz-3e)在這台用 passkey 驗本人,
 * 通過才拿到一條 10 分鐘、一次性的加裝置連結;可提早取消。新裝置開連結之後走 AccountLinkController。
 */
class DeviceLinkController extends Controller
{
    public function __construct(private readonly PasskeyService $passkeys) {}

    /** 驗本人用的選項:只列這個帳號自己的 passkey,而且要求裝置必須驗本人(9vsz-3d) */
    public function options(Request $request)
    {
        $ids = $request->user()->passkeys()->pluck('credential_id')->all();

        // 用密碼登入、還沒綁 passkey 的擁有者沒東西可驗,先請他在這台新增一把
        if ($ids === []) {
            return response()->json([
                'message' => '這個帳號還沒有 passkey,請先在「我的 passkey」新增一把。',
                'status' => 'no_passkey',
            ], 409);
        }

        return response()->json($this->passkeys->requestOptions($ids, requireUserVerification: true));
    }

    public function store(Request $request)
    {
        $request->validate(['credential' => ['required', 'array']]);
        $user = $request->user();

        $passkey = $this->passkeys->verifyAssertion($request->input('credential'), requireUserVerification: true);

        if ($passkey->user_id !== $user->id) {
            throw ValidationException::withMessages(['credential' => '這把 passkey 不是這個帳號的。']);
        }

        [$link, $token] = AccountLink::issue(AccountLink::TYPE_DEVICE, ['user_id' => $user->id]);

        return AccountLinkResource::make($link->load('user'))->withToken($token)->response()->setStatusCode(201);
    }

    /** 本人提早作廢;只找得到自己的、還沒用掉的那幾條 */
    public function destroy(Request $request, string $link)
    {
        $link = AccountLink::where('type', AccountLink::TYPE_DEVICE)
            ->where('user_id', $request->user()->id)
            ->findOrFail($link);

        if ($link->revoked_at === null && $link->used_at === null) {
            $link->update(['revoked_at' => now()]);
        }

        return response()->noContent();
    }
}
