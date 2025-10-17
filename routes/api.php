<?php

use App\Http\Controllers\MessageController;
use App\Http\Controllers\MessageRoomController;
use App\Http\Controllers\UserAuthController;
use Illuminate\Support\Facades\Route;

Route::post('users/register', [UserAuthController::class, 'register'])->name('users.auth.register');

Route::group(['middleware' => 'auth:simple'], function () {
    Route::post('message-rooms/create-or-enter',
        [MessageRoomController::class, 'createOrEnter'])->name('message-rooms.create-or-enter');
    Route::post('message-rooms/leave', [MessageRoomController::class, 'leave'])->name('message-rooms.leave');
    Route::apiResource('messages', MessageController::class)->only(['store', 'index', 'destroy']);
    Route::get('users/self', [UserAuthController::class, 'getSelf'])->name('users.auth.get-self');
});
