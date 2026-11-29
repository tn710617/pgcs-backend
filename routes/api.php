<?php

use App\Http\Controllers\Admin\AccountLinkAdminController;
use App\Http\Controllers\Admin\InviteeAdminController;
use App\Http\Controllers\Auth\AccountLinkController;
use App\Http\Controllers\Auth\LogoutController;
use App\Http\Controllers\Auth\OwnerLoginController;
use App\Http\Controllers\Auth\PasskeyLoginController;
use App\Http\Controllers\DeviceLinkController;
use App\Http\Controllers\MessageController;
use App\Http\Controllers\MessageRoomController;
use App\Http\Controllers\PasskeyController;
use App\Http\Controllers\PushSubscriptionController;
use App\Http\Controllers\RoomViewController;
use App\Http\Controllers\UserAuthController;
use App\Http\Middleware\EnsureOwner;
use App\Http\Middleware\TouchLastSeen;
use Illuminate\Support\Facades\Route;

/*
| 登入狀態放在 session cookie(見 bootstrap/app.php 給 api 群組加的 session 中介層):
| 瀏覽器自己帶 cookie,所以一般連結(網址列直接開、<a download>、<img src>)也取得到受保護的資源。
*/

// 未登入也能用的:擁有者密碼登入、passkey 登入、邀請 / 重新綁定 / 加裝置連結
Route::post('auth/owner/login', [OwnerLoginController::class, 'store'])->name('auth.owner.login');
Route::post('auth/passkey/options', [PasskeyLoginController::class, 'options'])->name('auth.passkey.options');
Route::post('auth/passkey/login', [PasskeyLoginController::class, 'store'])->name('auth.passkey.login');
Route::get('account-links/{token}', [AccountLinkController::class, 'show'])->name('account-links.show');
Route::post('account-links/{token}/options', [AccountLinkController::class, 'options'])->name('account-links.options');
Route::post('account-links/{token}/complete', [AccountLinkController::class, 'complete'])->name('account-links.complete');

Route::middleware(['auth', TouchLastSeen::class])->group(function () {
    Route::post('auth/logout', [LogoutController::class, 'store'])->name('auth.logout');
    Route::get('users/self', [UserAuthController::class, 'getSelf'])->name('users.auth.get-self');

    Route::get('passkeys', [PasskeyController::class, 'index'])->name('passkeys.index');
    Route::post('passkeys/options', [PasskeyController::class, 'options'])->name('passkeys.options');
    Route::post('passkeys', [PasskeyController::class, 'store'])->name('passkeys.store');
    Route::delete('passkeys/{passkey}', [PasskeyController::class, 'destroy'])->name('passkeys.destroy');

    Route::post('device-links/options', [DeviceLinkController::class, 'options'])->name('device-links.options');
    Route::post('device-links', [DeviceLinkController::class, 'store'])->name('device-links.store');
    Route::delete('device-links/{link}', [DeviceLinkController::class, 'destroy'])->name('device-links.destroy');

    Route::post('message-rooms/create-or-enter',
        [MessageRoomController::class, 'createOrEnter'])->name('message-rooms.create-or-enter');
    Route::post('message-rooms/passkey-options',
        [MessageRoomController::class, 'passkeyOptions'])->name('message-rooms.passkey-options');
    Route::post('message-rooms/leave', [MessageRoomController::class, 'leave'])->name('message-rooms.leave');
    Route::apiResource('messages', MessageController::class)->only(['store', 'index', 'destroy']);
    Route::get('messages/{message}/file', [MessageController::class, 'file'])->name('messages.file');

    Route::get('push-subscriptions/key', [PushSubscriptionController::class, 'key'])->name('push-subscriptions.key');
    Route::post('push-subscriptions', [PushSubscriptionController::class, 'store'])->name('push-subscriptions.store');
    Route::delete('push-subscriptions', [PushSubscriptionController::class, 'destroy'])->name('push-subscriptions.destroy');

    Route::post('room-views', [RoomViewController::class, 'store'])->name('room-views.store');
    Route::post('room-views/leave', [RoomViewController::class, 'leave'])->name('room-views.leave');

    Route::middleware(EnsureOwner::class)->prefix('admin')->name('admin.')->group(function () {
        Route::get('invitees', [InviteeAdminController::class, 'index'])->name('invitees.index');
        Route::patch('invitees/{user}', [InviteeAdminController::class, 'update'])->name('invitees.update');
        Route::delete('invitees/{user}', [InviteeAdminController::class, 'destroy'])->name('invitees.destroy');
        Route::post('invitees/{user}/rebind-links', [AccountLinkAdminController::class, 'storeRebind'])->name('invitees.rebind-links');

        Route::get('links', [AccountLinkAdminController::class, 'index'])->name('links.index');
        Route::post('invitations', [AccountLinkAdminController::class, 'storeInvitation'])->name('invitations.store');
        Route::patch('links/{link}', [AccountLinkAdminController::class, 'update'])->name('links.update');
        Route::delete('links/{link}', [AccountLinkAdminController::class, 'destroy'])->name('links.destroy');
    });
});
