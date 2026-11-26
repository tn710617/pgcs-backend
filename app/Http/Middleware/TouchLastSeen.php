<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/** 記錄「最後上線時間」給管理頁看;一分鐘內只寫一次 */
class TouchLastSeen
{
    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();

        if ($user !== null && ($user->last_seen_at === null || $user->last_seen_at->lt(now()->subMinute()))) {
            $user->forceFill(['last_seen_at' => now()])->saveQuietly();
        }

        return $next($request);
    }
}
