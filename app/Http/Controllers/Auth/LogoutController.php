<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\PushSubscription;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class LogoutController extends Controller
{
    public function store(Request $request)
    {
        // 在這台登出 ⇒ 這台停收(決策 6vsz-2k);在這個 session 裡登記的就是這台
        $request->user()->pushSubscriptions()
            ->where('session_hash', PushSubscription::hashSession($request->session()->getId()))
            ->delete();

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->noContent();
    }
}
