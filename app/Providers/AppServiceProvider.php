<?php

namespace App\Providers;

use App\Push\PushGateway;
use App\Push\WebPushGateway;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(PushGateway::class, fn () => new WebPushGateway(config('webpush.vapid')));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // 每次登入(密碼、passkey、連結註冊)都算一次上線,給管理頁的「最後上線時間」
        Event::listen(Login::class, function (Login $event) {
            $event->user->forceFill(['last_seen_at' => now()])->saveQuietly();
        });
    }
}
