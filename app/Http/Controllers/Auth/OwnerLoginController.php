<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * 擁有者用環境設定裡的 email 與密碼雜湊登入(決策 2vsz-2c)。
 * 這是站上唯一的密碼登入入口,只認設定檔裡那一個 email。
 */
class OwnerLoginController extends Controller
{
    /**
     * 鎖定只看「擁有者帳號被猜了幾次」,不看來源 IP:
     * 換 IP 繼續猜一樣會被鎖;代價是別人能把擁有者的密碼登入鎖住,這時擁有者仍可用 passkey 登入。
     */
    private const THROTTLE_KEY = 'owner-password-login';

    public function store(Request $request)
    {
        $credentials = $request->validate([
            'email' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string', 'max:1024'],
        ]);

        if (RateLimiter::tooManyAttempts(self::THROTTLE_KEY, config('accounts.owner_login.max_attempts'))) {
            $seconds = RateLimiter::availableIn(self::THROTTLE_KEY);

            return response()->json([
                'message' => '密碼錯太多次,暫時鎖住。請稍後再試,或改用 passkey 登入。',
                'retry_after' => $seconds,
            ], 429)->header('Retry-After', (string) $seconds);
        }

        if (! $this->matchesOwner($credentials['email'], $credentials['password'])) {
            RateLimiter::hit(self::THROTTLE_KEY, config('accounts.owner_login.lockout_seconds'));

            throw ValidationException::withMessages(['email' => 'email 或密碼不對。']);
        }

        RateLimiter::clear(self::THROTTLE_KEY);

        $owner = $this->ownerAccount($credentials['email']);

        Auth::login($owner);
        $request->session()->regenerate();

        // 第一次登入時才建帳號,資源會自動回 201;登入一律回 200
        return UserResource::make($owner)->response()->setStatusCode(200);
    }

    private function matchesOwner(string $email, string $password): bool
    {
        $ownerEmail = config('accounts.owner.email');
        $hash = config('accounts.owner.password_hash');

        if (blank($ownerEmail) || blank($hash)) {
            return false;
        }

        $passwordOk = Hash::check($password, $hash);

        return $passwordOk && strcasecmp(trim($email), trim($ownerEmail)) === 0;
    }

    private function ownerAccount(string $email): User
    {
        $owner = User::where('role', User::ROLE_OWNER)->first();

        if ($owner === null) {
            return User::create([
                'role' => User::ROLE_OWNER,
                'display_name' => mb_substr(strstr($email, '@', true) ?: $email, 0, 50),
                'email' => config('accounts.owner.email'),
            ]);
        }

        if ($owner->email !== config('accounts.owner.email')) {
            $owner->update(['email' => config('accounts.owner.email')]);
        }

        return $owner;
    }
}
