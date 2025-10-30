<?php

namespace App\Http\Controllers;

use App\Http\Requests\MessageRoomCreateOrEnterRequest;
use App\Models\MessageRoom;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class MessageRoomController extends Controller
{

    public function createOrEnter(MessageRoomCreateOrEnterRequest $request)
    {
        $user = Auth::guard('simple')->user();

        $currentRoom = $user->currentMessageRoom;

        $toBeEnteredRoom = MessageRoom::query()->firstOrCreate([
            'room_name' => $request->input('room_name'),
        ], [
            'password' => $request->has('password') ? bcrypt($request->input('password')) : null,
        ]);

        if ($toBeEnteredRoom->is($user->currentMessageRoom)) {
            return response()->noContent();
        }

        if (!is_null($toBeEnteredRoom->password)) {
            $isValid = Hash::check($request->input('password'), $toBeEnteredRoom->password);
            abort_unless($isValid, 403);
        }

        DB::transaction(function () use ($user, $currentRoom, $toBeEnteredRoom) {
            $user->update(['current_room_id' => $toBeEnteredRoom->id]);

            $this->updateRoomUserCount($currentRoom, $toBeEnteredRoom);
        });

        return response()->noContent();
    }

    public function leave()
    {
        $user = Auth::guard('simple')->user();

        $currentUserRoomId = $user->currentMessageRoom;

        DB::transaction(function () use ($user, $currentUserRoomId) {
            $user->update([
                'current_room_id' => null,
            ]);

            $this->updateRoomUserCount($currentUserRoomId);
        });


        return response()->noContent();
    }

    private function updateRoomUserCount(?MessageRoom $currentRoom = null, ?MessageRoom $newRoom = null)
    {
        DB::transaction(function () use ($currentRoom, $newRoom) {
            if (!is_null($currentRoom)) {
                MessageRoom::query()
                    ->whereId($currentRoom->id)
                    ->where('user_count', '>', 0)
                    ->decrement('user_count');
            }

            if (!is_null($newRoom)) {
                MessageRoom::query()
                    ->whereId($newRoom->id)
                    ->increment('user_count');
            }
        });
    }
}
