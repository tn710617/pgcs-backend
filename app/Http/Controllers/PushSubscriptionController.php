<?php

namespace App\Http\Controllers;

use App\Models\PushSubscription;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

/**
 * 這台裝置登記 / 取消網頁推送(決策 6vsz-2c)。登記時記下目前的登入 session,在這台登出就刪這一列(6vsz-2k)。
 */
class PushSubscriptionController extends Controller
{
    /** 前端訂閱時要的公鑰;沒設就是 null,前端當作這台不支援 */
    public function key()
    {
        return response()->json(['data' => ['public_key' => config('webpush.vapid.public_key')]]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'endpoint' => ['required', 'string', 'max:2000', $this->knownPushService(...)],
            'keys.p256dh' => ['required', 'string', 'max:255'],
            'keys.auth' => ['required', 'string', 'max:255'],
        ]);

        // 同一台(同一個 endpoint)只留一列;換了帳號登入就改記在新帳號底下
        PushSubscription::updateOrCreate(
            ['endpoint_hash' => PushSubscription::hashEndpoint($data['endpoint'])],
            [
                'user_id' => Auth::id(),
                'endpoint' => $data['endpoint'],
                'p256dh' => $data['keys']['p256dh'],
                'auth' => $data['keys']['auth'],
                'session_hash' => PushSubscription::hashSession($request->session()->getId()),
            ]
        );

        return response()->noContent();
    }

    public function destroy(Request $request)
    {
        $data = $request->validate(['endpoint' => ['required', 'string']]);

        Auth::user()->pushSubscriptions()
            ->where('endpoint_hash', PushSubscription::hashEndpoint($data['endpoint']))
            ->delete();

        return response()->noContent();
    }

    private function knownPushService(string $attribute, mixed $value, Closure $fail): void
    {
        $parts = parse_url((string) $value);
        $host = strtolower($parts['host'] ?? '');
        $known = collect(config('webpush.endpoint_hosts'))
            ->contains(fn (string $allowed) => $host === $allowed || Str::endsWith($host, '.'.$allowed));

        if (($parts['scheme'] ?? '') !== 'https' || ! $known) {
            $fail('這不是瀏覽器推送服務的網址。');
        }
    }
}
