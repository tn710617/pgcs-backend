<?php

namespace App\Http\Controllers;

use App\Http\Resources\UserResource;
use Illuminate\Http\Request;

class UserAuthController extends Controller
{
    public function getSelf(Request $request)
    {
        return UserResource::make($request->user());
    }
}
