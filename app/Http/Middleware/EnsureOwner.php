<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/** 管理功能只有擁有者能用;其他已登入的人得 403(決策 2vsz-2f) */
class EnsureOwner
{
    public function handle(Request $request, Closure $next)
    {
        abort_unless($request->user()?->isOwner(), 403);

        return $next($request);
    }
}
