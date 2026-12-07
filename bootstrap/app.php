<?php

use App\Http\Middleware\LogReqRes;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )->withMiddleware(function (Middleware $middleware) {
        $middleware->append(LogReqRes::class);

        // 登入狀態放在 session cookie:api 群組也起 session 與 CSRF 檢查(前端帶 X-XSRF-TOKEN;放行條件照框架的 PreventRequestForgery)
        $middleware->api(prepend: [
            EncryptCookies::class,
            AddQueuedCookiesToResponse::class,
            StartSession::class,
            ValidateCsrfToken::class,
        ]);

        // 未登入打 API 就是 401,沒有登入頁可以轉
        $middleware->redirectGuestsTo(fn () => null);
    })->withExceptions(function (Exceptions $exceptions) {
        // API 與即時頻道授權一律回 JSON:未登入就是 401,不轉址到登入頁
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*', 'broadcasting/*') || $request->expectsJson()
        );
    })->withSchedule(function (Schedule $schedule) {
        //
    })->create();
