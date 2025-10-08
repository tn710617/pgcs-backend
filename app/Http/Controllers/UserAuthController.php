<?php

namespace App\Http\Controllers;

use App\Http\Requests\UserAuthRegisterRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Faker\Factory;
use Illuminate\Support\Str;

class UserAuthController extends Controller
{

    public function register(UserAuthRegisterRequest $request)
    {
        // Get fake factory
        $faker = Factory::create();

        $secret = $request->input('secret');

        abort_if($secret !== config('custom.secret'), 403);

        $uuid = Str::uuid()->toString();
        $randomUserName = $faker->userName().'_'.$uuid;

        $user = User::create([
            'user_name' => $randomUserName,
            'current_room_id' => null
        ]);

        return UserResource::make($user);
    }

    public function getSelf()
    {
        $user = Auth::guard('simple')->user();

        return UserResource::make($user);
    }
}
