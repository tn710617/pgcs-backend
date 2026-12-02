<?php

namespace App\Http\Controllers\Auth;

use App\Auth\PasskeyService;
use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Models\AccountLink;
use App\Models\Passkey;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * 受邀者點邀請連結註冊、點重新綁定連結重綁 passkey(決策 2vsz-2d、2vsz-2e)、或在新裝置開加裝置連結(決策 9vsz-3a)。
 * 三種連結走同一套流程:先查狀態 → 取 passkey 建立選項 → 送回 passkey 完成。
 */
class AccountLinkController extends Controller
{
    private const PENDING_KEY = 'account_link.pending';

    public function __construct(private readonly PasskeyService $passkeys) {}

    public function show(string $token)
    {
        $link = $this->findOrFail($token);

        if (! $link->isUsable()) {
            return $this->unusable($link);
        }

        return response()->json(['data' => [
            'type' => $link->type,
            'display_name' => $link->user?->display_name,
            'expires_at' => $link->expires_at->toIso8601String(),
        ]]);
    }

    public function options(Request $request, string $token)
    {
        $link = $this->findOrFail($token);

        if (! $link->isUsable()) {
            return $this->unusable($link);
        }

        if ($link->type === AccountLink::TYPE_INVITE) {
            $displayName = trim((string) $request->validate([
                'display_name' => ['required', 'string', 'max:50'],
            ])['display_name']);

            if ($displayName === '') {
                return response()->json(['message' => '請填顯示名稱。', 'errors' => ['display_name' => ['請填顯示名稱。']]], 422);
            }

            $userId = (string) Str::ulid();
            $exclude = [];
        } else {
            $displayName = $link->user->display_name;
            $userId = $link->user->id;
            // 加裝置擋該帳號既有的 passkey;重新綁定不擋,讓同一個存放處裡舊的那把被新的蓋掉 ——
            // 舊的在完成時本來就全部作廢(決策 14vsz-2c、3vsz-2e)
            $exclude = $link->type === AccountLink::TYPE_DEVICE
                ? $link->user->passkeys()->pluck('credential_id')->all()
                : [];
        }

        $request->session()->put(self::PENDING_KEY, [
            'link_id' => $link->id,
            'user_id' => $userId,
            'display_name' => $displayName,
        ]);

        return response()->json($this->passkeys->creationOptions($userId, $displayName, $displayName, $exclude));
    }

    public function complete(Request $request, string $token)
    {
        $data = $request->validate([
            'device_name' => ['required', 'string', 'max:100'],
            'credential' => ['required', 'array'],
        ]);

        $link = $this->findOrFail($token);
        $pending = $request->session()->pull(self::PENDING_KEY);

        if (! $link->isUsable()) {
            return $this->unusable($link);
        }

        if (! is_array($pending) || $pending['link_id'] !== $link->id) {
            return response()->json(['message' => '請從連結重新開始。'], 422);
        }

        $verified = $this->passkeys->verifyCreation($data['credential']);

        $user = DB::transaction(function () use ($link, $pending, $verified, $data) {
            // 鎖住這一列再查一次:兩個請求同時用同一條連結時,只有先拿到鎖的那一個成功。
            // 這一道擋的是真正同時到達的兩個請求;單一程序的測試排不出那個時序,所以沒有測試會因它被拿掉而變紅
            // (選項與完成之間被作廢的情形由上面那一道 isUsable() 擋,InvitationTest 有測)。
            $locked = AccountLink::whereKey($link->id)->lockForUpdate()->first();

            if ($locked === null || ! $locked->isUsable()) {
                return null;
            }

            $user = $locked->type === AccountLink::TYPE_INVITE
                ? User::create([
                    'id' => $pending['user_id'],
                    'role' => User::ROLE_INVITEE,
                    'display_name' => $pending['display_name'],
                    'note' => $locked->note,
                ])
                : $locked->user;

            // 加裝置(device)只多綁一把,舊的 passkey、登入、推送訂閱都不動(決策 9vsz-3a)
            if ($locked->type === AccountLink::TYPE_REBIND) {
                // 重綁是為手機遺失或被偷而設:舊的 passkey 全部作廢,舊裝置上的登入也一併登出(決策 3vsz-2e)
                $user->passkeys()->delete();
                $user->endAllSessions();
                // 舊裝置也不再收通知,要在新裝置重開(決策 6vsz-2k)
                $user->pushSubscriptions()->delete();
            }

            $user->passkeys()->create([
                'name' => $data['device_name'],
                'credential_id' => $verified['credential_id'],
                'credential_hash' => Passkey::hashCredentialId($verified['credential_id']),
                'public_key' => $verified['public_key'],
                'sign_count' => $verified['sign_count'],
            ]);

            $locked->update(['used_at' => now()]);

            return $user;
        });

        if ($user === null) {
            return $this->unusable($link->fresh());
        }

        Auth::login($user);
        $request->session()->regenerate();

        return UserResource::make($user)->response()->setStatusCode(201);
    }

    private function findOrFail(string $token): AccountLink
    {
        $link = AccountLink::findByToken($token);

        abort_if($link === null, 404, '找不到這條連結。');

        return $link;
    }

    private function unusable(AccountLink $link): JsonResponse
    {
        $status = $link->status();

        $message = match ($status) {
            AccountLink::STATUS_USED => '這條連結已經用過了。',
            AccountLink::STATUS_EXPIRED => '這條連結已經過期。',
            default => '這條連結已經被作廢。',
        };

        $next = $link->type === AccountLink::TYPE_DEVICE
            ? '請回已登入的那台,在帳號設定重按「加一台裝置」。'
            : '請找擁有者再要一條新的。';

        return response()->json([
            'message' => $message.$next,
            'status' => $status,
            'type' => $link->type,
        ], 410);
    }
}
